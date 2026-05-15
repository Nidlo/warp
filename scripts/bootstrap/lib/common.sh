#!/usr/bin/env bash
# Shared helpers for bootstrap-warp.sh and bootstrap-fitscan.sh.
# All functions are idempotent — safe to call repeatedly. None of them
# return non-zero on "already done" cases (that's the whole point — re-runs
# should sail through completed steps).
#
# Source this from the calling script:
#     source "$(dirname "${BASH_SOURCE[0]}")/lib/common.sh"

# ============================================================================
# Logging
# ============================================================================

if [ -t 1 ] && [ -z "${NO_COLOR:-}" ]; then
    _C_RED=$'\033[0;31m'
    _C_GREEN=$'\033[0;32m'
    _C_YELLOW=$'\033[0;33m'
    _C_BLUE=$'\033[0;34m'
    _C_BOLD=$'\033[1m'
    _C_RESET=$'\033[0m'
else
    _C_RED= _C_GREEN= _C_YELLOW= _C_BLUE= _C_BOLD= _C_RESET=
fi

log_step() { printf "\n${_C_BOLD}${_C_BLUE}▶ %s${_C_RESET}\n" "$*"; }
log_info() { printf "  ${_C_BLUE}ℹ${_C_RESET} %s\n" "$*"; }
log_ok()   { printf "  ${_C_GREEN}✓${_C_RESET} %s\n" "$*"; }
log_skip() { printf "  ${_C_YELLOW}↷${_C_RESET} %s ${_C_YELLOW}(already done — skipping)${_C_RESET}\n" "$*"; }
log_warn() { printf "  ${_C_YELLOW}⚠${_C_RESET} %s\n" "$*" >&2; }
log_error(){ printf "  ${_C_RED}✗${_C_RESET} %s\n" "$*" >&2; }

die() { log_error "$@"; exit 1; }

# ============================================================================
# Sanity checks
# ============================================================================

require_root() {
    [ "$(id -u)" -eq 0 ] || die "This script must run as root (try: sudo bash $0)"
}

require_ubuntu_24_04() {
    [ -f /etc/os-release ] || die "/etc/os-release missing — not Ubuntu?"
    local id ver
    id=$(awk -F= '$1=="ID"{print $2}' /etc/os-release | tr -d '"')
    ver=$(awk -F= '$1=="VERSION_ID"{print $2}' /etc/os-release | tr -d '"')
    if [ "$id" != "ubuntu" ] || [ "$ver" != "24.04" ]; then
        log_warn "Expected Ubuntu 24.04, found $id $ver. Continuing anyway."
        log_warn "  apt package names + PPAs assume noble; tweak if you hit installer errors."
    fi
}

# ============================================================================
# APT
# ============================================================================

# Idempotently install one or more packages. Skips packages already present.
# Re-runnable in milliseconds.
apt_install_if_missing() {
    local missing=()
    for pkg in "$@"; do
        # dpkg -l outputs "ii  pkg ..." for installed; grep is exact-match-safe.
        if dpkg -l "$pkg" 2>/dev/null | grep -q "^ii  $pkg "; then
            continue
        fi
        missing+=("$pkg")
    done

    if [ "${#missing[@]}" -eq 0 ]; then
        log_skip "apt: $* already installed"
        return 0
    fi

    log_info "apt: installing ${missing[*]}"
    DEBIAN_FRONTEND=noninteractive apt-get install -y "${missing[@]}"
}

# Add a PPA only if not already present in /etc/apt/sources.list.d.
add_apt_repository_if_missing() {
    local ppa="$1"
    # ppa:ondrej/php → ondrej-ubuntu-php-noble.sources or .list
    local key
    key=$(echo "$ppa" | sed 's|^ppa:||' | tr / -)
    if ls /etc/apt/sources.list.d/ 2>/dev/null | grep -qi "$key"; then
        log_skip "ppa: $ppa already added"
        return 0
    fi
    log_info "ppa: adding $ppa"
    add-apt-repository -y "$ppa"
}

# ============================================================================
# UFW
# ============================================================================

ufw_allow_if_missing() {
    local rule="$1"
    if ufw status 2>/dev/null | grep -qE "^${rule}\s+ALLOW"; then
        log_skip "ufw: $rule already allowed"
        return 0
    fi
    log_info "ufw: allowing $rule"
    ufw allow "$rule"
}

# ============================================================================
# Users + SSH
# ============================================================================

ensure_user() {
    local user="$1"
    if id "$user" >/dev/null 2>&1; then
        log_skip "user: $user already exists"
        return 0
    fi
    log_info "user: creating $user"
    adduser --disabled-password --gecos "" "$user" >/dev/null
}

# Append a public key to a user's authorized_keys, deduplicated by the key
# fingerprint. If the same key (any comment) is already present, skips.
add_authorized_key() {
    local user="$1" pubkey="$2"
    local home_dir auth_keys
    home_dir=$(getent passwd "$user" | cut -d: -f6)
    [ -d "$home_dir" ] || die "Home dir for $user not found"
    auth_keys="$home_dir/.ssh/authorized_keys"

    mkdir -p "$home_dir/.ssh"
    chmod 700 "$home_dir/.ssh"
    touch "$auth_keys"
    chmod 600 "$auth_keys"

    # Compare by the key body (column 2 of the pubkey line) — same key with
    # different comments still counts as duplicate.
    local key_body
    key_body=$(echo "$pubkey" | awk '{print $2}')
    if [ -n "$key_body" ] && grep -q -- "$key_body" "$auth_keys" 2>/dev/null; then
        log_skip "ssh: $user already has this key authorized"
    else
        log_info "ssh: adding key to $user's authorized_keys"
        echo "$pubkey" >> "$auth_keys"
    fi

    chown -R "$user:$user" "$home_dir/.ssh"
}

# ============================================================================
# Postgres
# ============================================================================

ensure_postgres_role() {
    local role="$1" password="$2"
    if sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='$role'" | grep -q 1; then
        log_skip "postgres: role $role already exists (password unchanged)"
        return 0
    fi
    log_info "postgres: creating role $role"
    sudo -u postgres psql -c "CREATE ROLE $role WITH LOGIN PASSWORD '$password' CREATEDB" >/dev/null
}

ensure_postgres_database() {
    local db="$1" owner="$2"
    if sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='$db'" | grep -q 1; then
        log_skip "postgres: database $db already exists"
        return 0
    fi
    log_info "postgres: creating database $db owned by $owner"
    sudo -u postgres psql -c "CREATE DATABASE $db OWNER $owner" >/dev/null
}

# ============================================================================
# .env file editing
# ============================================================================

# Set or append a KEY=VALUE line in a .env file. Idempotent — replaces the
# existing line if present, appends if not.
# Uses | as sed delimiter; values containing | will need a different delim
# but URLs/keys/passwords from openssl don't include it.
setdefault_env() {
    local file="$1" key="$2" value="$3"
    if [ ! -f "$file" ]; then
        die "setdefault_env: file not found: $file"
    fi
    if grep -q "^${key}=" "$file"; then
        sed -i "s|^${key}=.*|${key}=${value}|" "$file"
    else
        echo "${key}=${value}" >> "$file"
    fi
}

# ============================================================================
# Random key generation
# ============================================================================

random_hex() {
    local bytes="${1:-16}"
    openssl rand -hex "$bytes"
}

random_app_id() {
    od -An -N4 -tu4 < /dev/urandom | tr -d ' ' | cut -c1-8
}

# ============================================================================
# Files / directories
# ============================================================================

ensure_dir() {
    local path="$1" owner="${2:-}" mode="${3:-755}"
    if [ ! -d "$path" ]; then
        log_info "dir: creating $path"
        mkdir -p "$path"
    fi
    chmod "$mode" "$path"
    [ -n "$owner" ] && chown "$owner" "$path"
}

# ============================================================================
# Service management
# ============================================================================

systemctl_enable_now() {
    local unit="$1"
    if systemctl is-active --quiet "$unit"; then
        log_skip "systemd: $unit already active"
        return 0
    fi
    log_info "systemd: enabling + starting $unit"
    systemctl enable --now "$unit"
}
