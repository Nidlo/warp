#!/usr/bin/env bash
# Bootstrap a fresh Ubuntu 24.04 server (or co-tenant) to run fitscan
# (Nidlo's Python ML measurement service). Idempotent - safe to re-run
# after any failure; already-done steps skip in milliseconds.
#
# What it does:
#   1.  Sanity (root + Ubuntu 24.04)
#   2.  Gather inputs (env, DOMAIN if public-facing, deploy pubkey, ...)
#   3.  apt: Python 3.11 + Postgres 16 + Redis + system libs needed by
#       cv2 / MediaPipe / PyTorch / rembg + Nginx (optional) + git
#   4.  UFW: 22 (and 80/443 if public-facing)
#   5.  fitscan user + authorized_keys
#   6.  Per-repo GitHub deploy key + paused for human to register
#   7.  Clone Nidlo/fitscan at the chosen branch
#   8.  Create venv + install deps (the chumpy --no-build-isolation dance)
#   9.  Postgres role + database + pgvector extension
#   10. Write fresh .env (DB + Redis + FITSCAN_ADMIN_API_KEY generated)
#   11. Alembic upgrade head - only on freshly-created DB; if the schema
#       already has alembic_version, we don't touch it (caller's call).
#   12. systemd units: fitscan-{ENV} (API) + fitscan-{ENV}-worker (Celery)
#   13. Optional Nginx vhost (HTTP only - TLS deferred to certbot)
#   14. /etc/sudoers.d/fitscan with the narrow NOPASSWD set
#   15. Healthcheck poll (up to 60s)
#   16. Netdata Agent (server X-ray; skipped if warp's bootstrap already installed it)
#   17. cloudflared (Cloudflare Tunnel; skipped if already installed)
#   18. Vector (Better Stack Logs agent; apt install only)
#   19. Write /root/handoff-fitscan.txt with the still-manual checklist
#
# What it does NOT do (intentionally - see handoff.txt):
#   - DNS A record (you configure at your registrar)
#   - Let's Encrypt cert issuance (DNS must propagate first)
#   - SMPL-X / HMR2 model file downloads (license-gated; see
#     fitscan/docs/server-setup.md for the manual walkthrough)
#   - ANTHROPIC_API_KEY procurement
#   - Wiring per-env API keys into warp (the admin key lives here;
#     warp's bootstrap handoff documents how to mint warp's own key)
#   - Cloudflare Tunnel login + route (per-account; first-run human step)
#   - Better Stack Logs token paste (per-account; handoff documents the steps)
#
# Run:
#     sudo bash scripts/bootstrap/bootstrap-fitscan.sh
#
# Unattended (CI / re-provisioning) - pre-set these env vars:
#     APP_ENV=production            # or 'staging'
#     PUBLIC_FACING=yes             # 'yes' to install nginx vhost, 'no' otherwise
#     DOMAIN=fitscan.nidlo.app      # only consulted if PUBLIC_FACING=yes
#     LE_EMAIL=ops@nidlo.app
#     DEPLOY_PUBKEY="ssh-ed25519 AAAA..."
#     INSTALL_NETDATA=yes           # default yes for production, no for staging
#     INSTALL_CLOUDFLARED=yes       # default yes for production, no for staging
#     INSTALL_LOG_AGENT=yes         # default yes for production, no for staging
#     UNATTENDED=1

set -e

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "${HERE}/lib/common.sh"
source "${HERE}/lib/prompts.sh"

# ============================================================================
# 0. Sanity
# ============================================================================

require_root
require_ubuntu_24_04

# ============================================================================
# 1. Gather inputs
# ============================================================================

cat <<'BANNER'

  ╔══════════════════════════════════════════════════════════════╗
  ║    bootstrap-fitscan.sh - Nidlo Python ML installer          ║
  ║    Provisions a fresh Ubuntu 24.04 server end-to-end.        ║
  ║    Idempotent - safe to re-run after any failure.            ║
  ╚══════════════════════════════════════════════════════════════╝

BANNER

log_step "Gathering inputs"

prompt_default APP_ENV "Environment [production|staging]" "production"
[[ "$APP_ENV" =~ ^(production|staging)$ ]] || die "APP_ENV must be 'production' or 'staging'"

prompt_default PUBLIC_FACING \
    "Install nginx vhost so this is reachable from the internet? [yes|no]" \
    "yes"
[[ "$PUBLIC_FACING" =~ ^(yes|no)$ ]] || die "PUBLIC_FACING must be 'yes' or 'no'"

if [ "$PUBLIC_FACING" = "yes" ]; then
    if [ "$APP_ENV" = "production" ]; then
        DEFAULT_DOMAIN="fitscan.nidlo.app"
    else
        DEFAULT_DOMAIN="fitscan.staging.nidlo.app"
    fi
    prompt_default DOMAIN   "Public hostname (DNS A record will point here)" "$DEFAULT_DOMAIN"
    prompt_default LE_EMAIL "Email for Let's Encrypt registration"           "ops@nidlo.app"
fi

prompt_multiline DEPLOY_PUBKEY \
    "Paste the contents of your local ~/.ssh/nidlo_deploy.pub (the pub key, one line)"
[ -n "$DEPLOY_PUBKEY" ] || die "DEPLOY_PUBKEY is empty - can't proceed without an admin key"

# Monitoring stack - defaults differ by APP_ENV. The Netdata + cloudflared
# steps below grep-guard, so on a co-tenant box where warp's bootstrap already
# installed them they're idempotent no-ops. See docs/observability.md.
if [ "$APP_ENV" = "production" ]; then
    DEFAULT_MON_FLAG="yes"
else
    DEFAULT_MON_FLAG="no"
fi
prompt_default INSTALL_NETDATA     "Install Netdata Agent (server X-ray)? [yes|no]"          "$DEFAULT_MON_FLAG"
prompt_default INSTALL_CLOUDFLARED "Install cloudflared (Cloudflare Tunnel)? [yes|no]"       "$DEFAULT_MON_FLAG"
prompt_default INSTALL_LOG_AGENT   "Install Vector (Better Stack Logs agent)? [yes|no]"     "$DEFAULT_MON_FLAG"

CHECKOUT_DIR="/home/fitscan/app-${APP_ENV}"
SERVICE_API="fitscan-${APP_ENV}"
SERVICE_WORKER="fitscan-${APP_ENV}-worker"
case "$APP_ENV" in
    production) UVICORN_PORT=8000; SITE_NAME="fitscan-production" ;;
    staging)    UVICORN_PORT=8001; SITE_NAME="fitscan-staging" ;;
esac

echo
log_info "Will install fitscan ($APP_ENV) at: $CHECKOUT_DIR"
log_info "Internal API bind:                  127.0.0.1:$UVICORN_PORT"
log_info "Systemd units:                      $SERVICE_API + $SERVICE_WORKER"
log_info "Public vhost:                       $([ "$PUBLIC_FACING" = "yes" ] && echo "yes ($DOMAIN)" || echo "no - internal only")"
log_info "Netdata Agent:                      $INSTALL_NETDATA"
log_info "Cloudflare Tunnel (cloudflared):    $INSTALL_CLOUDFLARED"
log_info "Vector (BetterStack Logs):          $INSTALL_LOG_AGENT"
echo

if [ -z "${UNATTENDED:-}" ]; then
    prompt_yes_no "Proceed?" "y" || die "Aborted."
fi

# ============================================================================
# 2. apt - system packages
# ============================================================================

log_step "[2/19] System packages"

apt-get update >/dev/null
apt_install_if_missing software-properties-common ca-certificates curl gnupg lsb-release jq

# Python 3.11 + dev headers (needed for compiled extensions)
apt_install_if_missing \
    python3.11 python3.11-venv python3.11-dev python3-pip \
    build-essential pkg-config git \
    postgresql-16 postgresql-client-16 \
    postgresql-16-pgvector \
    redis-server \
    libpq-dev \
    libgl1 libglib2.0-0 libsm6 libxext6 libxrender1 \
    ffmpeg

if [ "$PUBLIC_FACING" = "yes" ]; then
    apt_install_if_missing nginx
fi

# ============================================================================
# 3. UFW
# ============================================================================

log_step "[3/19] UFW firewall"

if ! command -v ufw >/dev/null; then
    apt_install_if_missing ufw
fi
ufw_allow_if_missing 22/tcp
if [ "$PUBLIC_FACING" = "yes" ]; then
    ufw_allow_if_missing 80/tcp
    ufw_allow_if_missing 443/tcp
fi
ufw --force enable >/dev/null

# ============================================================================
# 4. fitscan user
# ============================================================================

log_step "[4/19] fitscan user"

ensure_user fitscan
add_authorized_key fitscan "$DEPLOY_PUBKEY"

# ============================================================================
# 5. Per-repo GitHub deploy key
# ============================================================================

log_step "[5/19] GitHub deploy key for fitscan"

FITSCAN_HOME=$(getent passwd fitscan | cut -d: -f6)
FITSCAN_KEY="${FITSCAN_HOME}/.ssh/fitscan_deploy"

if [ ! -f "$FITSCAN_KEY" ]; then
    log_info "Generating $FITSCAN_KEY"
    sudo -u fitscan ssh-keygen -t ed25519 -f "$FITSCAN_KEY" -N "" \
        -C "fitscan@$(hostname)->Nidlo/fitscan" >/dev/null
else
    log_skip "$FITSCAN_KEY already exists"
fi

SSH_CONFIG="${FITSCAN_HOME}/.ssh/config"
if ! grep -q "^Host github-fitscan$" "$SSH_CONFIG" 2>/dev/null; then
    log_info "Adding github-fitscan alias to $SSH_CONFIG"
    sudo -u fitscan tee -a "$SSH_CONFIG" > /dev/null <<EOF

Host github-fitscan
    HostName github.com
    User git
    IdentityFile $FITSCAN_KEY
    IdentitiesOnly yes
EOF
    chmod 600 "$SSH_CONFIG"
else
    log_skip "github-fitscan SSH alias already configured"
fi

sudo -u fitscan bash -c "ssh-keyscan -t ed25519 github.com >> ${FITSCAN_HOME}/.ssh/known_hosts 2>/dev/null"
sudo -u fitscan bash -c "sort -u ${FITSCAN_HOME}/.ssh/known_hosts -o ${FITSCAN_HOME}/.ssh/known_hosts" || true

echo
echo "  ${_C_BOLD}${_C_YELLOW}HUMAN STEP${_C_RESET}: register the deploy key on GitHub"
echo "  --------------------------------------------"
echo "  Public key for Nidlo/fitscan:"
echo
cat "${FITSCAN_KEY}.pub" | sed 's/^/    /'
echo
echo "  → https://github.com/Nidlo/fitscan/settings/keys/new"
echo "    Title: $(hostname) ($APP_ENV)   |   Read-only"
echo

if [ -z "${UNATTENDED:-}" ]; then
    pause_for_human "Add the key above as a deploy key on Nidlo/fitscan"
fi

# ============================================================================
# 6. Clone fitscan
# ============================================================================

log_step "[6/19] Clone fitscan"

if [ ! -d "$CHECKOUT_DIR/.git" ]; then
    log_info "Cloning Nidlo/fitscan into $CHECKOUT_DIR"
    sudo -u fitscan git clone git@github-fitscan:Nidlo/fitscan.git "$CHECKOUT_DIR"
    sudo -u fitscan git -C "$CHECKOUT_DIR" checkout "$APP_ENV"
else
    log_skip "$CHECKOUT_DIR already cloned"
    log_info "Refreshing to origin/$APP_ENV"
    sudo -u fitscan git -C "$CHECKOUT_DIR" fetch origin
    sudo -u fitscan git -C "$CHECKOUT_DIR" reset --hard "origin/$APP_ENV"
fi

# ============================================================================
# 7. Python venv + dependencies
# ============================================================================

log_step "[7/19] Python venv + dependencies"

VENV_DIR="$CHECKOUT_DIR/venv"
if [ ! -d "$VENV_DIR" ]; then
    log_info "Creating venv at $VENV_DIR"
    sudo -u fitscan python3.11 -m venv "$VENV_DIR"
else
    log_skip "$VENV_DIR already exists"
fi

# chumpy's setup.py does `import pip` which fails under PEP 517 isolation.
# Order matters: install numpy + setuptools/wheel into site-packages first,
# then chumpy with --no-build-isolation, then the editable package.
log_info "Installing dependencies (chumpy --no-build-isolation dance)"
sudo -u fitscan "$VENV_DIR/bin/pip" install --upgrade pip setuptools wheel --quiet
sudo -u fitscan "$VENV_DIR/bin/pip" install 'numpy>=1.26,<2' --quiet
sudo -u fitscan "$VENV_DIR/bin/pip" install --no-build-isolation 'chumpy>=0.70' --quiet
sudo -u fitscan bash -c "cd $CHECKOUT_DIR && $VENV_DIR/bin/pip install -e . --quiet"

# ============================================================================
# 8. Postgres role + database + pgvector
# ============================================================================

log_step "[8/19] Postgres role + database + pgvector"

systemctl_enable_now postgresql
systemctl_enable_now redis-server

CREDS_FILE=/root/.fitscan-db-creds
if [ ! -f "$CREDS_FILE" ]; then
    log_info "Generating database password (saving to $CREDS_FILE)"
    FITSCAN_DB_PASS=$(openssl rand -base64 32 | tr -d '=' | tr '/' '_')
    umask 077
    cat > "$CREDS_FILE" <<EOF
# Generated $(date -u +%Y-%m-%dT%H:%M:%SZ) by bootstrap-fitscan.sh
FITSCAN_DB_USER=fitscan
FITSCAN_DB_PASS=$FITSCAN_DB_PASS
EOF
else
    log_skip "$CREDS_FILE exists, reusing"
    set -a; source "$CREDS_FILE"; set +a
fi

ensure_postgres_role "fitscan" "$FITSCAN_DB_PASS"

if [ "$APP_ENV" = "production" ]; then
    DB_NAME="fitscan"
else
    DB_NAME="fitscan_staging"
fi

DB_WAS_FRESH=0
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='$DB_NAME'" | grep -q 1; then
    DB_WAS_FRESH=1
fi
ensure_postgres_database "$DB_NAME" "fitscan"

# pgvector extension lives per-database; create on the fitscan DB.
sudo -u postgres psql -d "$DB_NAME" -c "CREATE EXTENSION IF NOT EXISTS vector" >/dev/null

# ============================================================================
# 9. .env file
# ============================================================================

log_step "[9/19] Writing $CHECKOUT_DIR/.env"

ENV_FILE="$CHECKOUT_DIR/.env"
if [ ! -f "$ENV_FILE" ]; then
    log_info "Creating $ENV_FILE with safe defaults"

    FITSCAN_ADMIN_KEY=$(random_hex 32)

    PUBLIC_BASE_URL="http://127.0.0.1:$UVICORN_PORT"
    [ "$PUBLIC_FACING" = "yes" ] && PUBLIC_BASE_URL="http://$DOMAIN"

    cat > "$ENV_FILE" <<ENV
APP_ENV=$APP_ENV
APP_NAME=fitscan
APP_BASE_URL=$PUBLIC_BASE_URL

DATABASE_URL=postgresql://fitscan:$FITSCAN_DB_PASS@127.0.0.1:5432/$DB_NAME

REDIS_URL=redis://127.0.0.1:6379/0
CELERY_BROKER_URL=redis://127.0.0.1:6379/1
CELERY_RESULT_BACKEND=redis://127.0.0.1:6379/2

# ── Admin key - used to mint per-tenant API keys (e.g. for warp) ──
# Treat this like a root password. Save it; you can also recover it
# from /root/.fitscan-admin-key (written below).
FITSCAN_ADMIN_API_KEY=$FITSCAN_ADMIN_KEY
FITSCAN_REQUIRE_API_KEY=true

# ── ML / inference ──
ANTHROPIC_API_KEY=
ENABLE_CLAUDE_VALIDATION=$([ "$APP_ENV" = "production" ] && echo true || echo false)
ENABLE_SMPL_FITTING=false
ENABLE_AVATAR_GENERATION=false
CONFIDENCE_THRESHOLD=0.65

# ── Storage ──
STORAGE_BACKEND=local
LOCAL_STORAGE_PATH=$CHECKOUT_DIR/data/uploads

# ── Logging ──
LOG_LEVEL=$([ "$APP_ENV" = "production" ] && echo INFO || echo DEBUG)
ENV
    chown fitscan:fitscan "$ENV_FILE"
    chmod 600 "$ENV_FILE"

    # Also stash the admin key by itself so it survives an .env edit.
    umask 077
    echo "$FITSCAN_ADMIN_KEY" > /root/.fitscan-admin-key
    log_info "Admin API key also saved to /root/.fitscan-admin-key"
else
    log_skip "$ENV_FILE already exists (not overwriting - edit by hand if needed)"
    setdefault_env "$ENV_FILE" DATABASE_URL "postgresql://fitscan:$FITSCAN_DB_PASS@127.0.0.1:5432/$DB_NAME"
fi

ensure_dir "$CHECKOUT_DIR/data" "fitscan:fitscan" 755
ensure_dir "$CHECKOUT_DIR/data/uploads" "fitscan:fitscan" 755
ensure_dir "$CHECKOUT_DIR/logs" "fitscan:fitscan" 755

# ============================================================================
# 10. Alembic - only on freshly-created DBs
# ============================================================================

log_step "[10/19] Alembic migrations"

if [ "$DB_WAS_FRESH" -eq 1 ]; then
    log_info "Fresh DB - running 'alembic upgrade head'"
    sudo -u fitscan bash -c "cd $CHECKOUT_DIR && $VENV_DIR/bin/alembic upgrade head"
else
    log_skip "DB pre-existed - leaving migrations alone (run 'alembic upgrade head' manually if needed)"
fi

# ============================================================================
# 11. systemd units (API + Celery worker)
# ============================================================================

log_step "[11/19] systemd: $SERVICE_API + $SERVICE_WORKER"

API_UNIT="/etc/systemd/system/${SERVICE_API}.service"
if [ ! -f "$API_UNIT" ]; then
    log_info "Writing $API_UNIT"
    cat > "$API_UNIT" <<UNIT
[Unit]
Description=fitscan API ($APP_ENV)
After=network.target postgresql.service redis-server.service

[Service]
Type=simple
User=fitscan
Group=fitscan
WorkingDirectory=$CHECKOUT_DIR
EnvironmentFile=$ENV_FILE
ExecStart=$VENV_DIR/bin/uvicorn fitscan.api.main:app --host 127.0.0.1 --port $UVICORN_PORT --workers 2
Restart=always
RestartSec=5
StandardOutput=append:$CHECKOUT_DIR/logs/api.log
StandardError=append:$CHECKOUT_DIR/logs/api.err.log

[Install]
WantedBy=multi-user.target
UNIT
else
    log_skip "$API_UNIT already exists"
fi

WORKER_UNIT="/etc/systemd/system/${SERVICE_WORKER}.service"
if [ ! -f "$WORKER_UNIT" ]; then
    log_info "Writing $WORKER_UNIT"
    cat > "$WORKER_UNIT" <<UNIT
[Unit]
Description=fitscan Celery worker ($APP_ENV)
After=network.target redis-server.service

[Service]
Type=simple
User=fitscan
Group=fitscan
WorkingDirectory=$CHECKOUT_DIR
EnvironmentFile=$ENV_FILE
ExecStart=$VENV_DIR/bin/celery -A fitscan.tasks worker --loglevel=info --concurrency=2
Restart=always
RestartSec=5
StandardOutput=append:$CHECKOUT_DIR/logs/worker.log
StandardError=append:$CHECKOUT_DIR/logs/worker.err.log

[Install]
WantedBy=multi-user.target
UNIT
else
    log_skip "$WORKER_UNIT already exists"
fi

systemctl daemon-reload
systemctl enable --now "$SERVICE_API" "$SERVICE_WORKER" >/dev/null

# Restart explicitly in case .env or code changed on a re-run.
systemctl restart "$SERVICE_API" "$SERVICE_WORKER" || true

# ============================================================================
# 12. Optional Nginx vhost
# ============================================================================

if [ "$PUBLIC_FACING" = "yes" ]; then
    log_step "[12/19] Nginx vhost (HTTP only - TLS deferred to certbot)"

    VHOST_AVAIL="/etc/nginx/sites-available/${SITE_NAME}"
    if [ ! -f "$VHOST_AVAIL" ]; then
        log_info "Writing $VHOST_AVAIL"
        cat > "$VHOST_AVAIL" <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;

    client_max_body_size 100M;

    location / {
        proxy_pass http://127.0.0.1:$UVICORN_PORT;
        proxy_http_version 1.1;
        proxy_set_header Host \$host;
        proxy_set_header X-Real-IP \$remote_addr;
        proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto \$scheme;
        proxy_read_timeout 120;
        proxy_connect_timeout 30;
    }

    error_log  /var/log/nginx/${SITE_NAME}_error.log;
    access_log /var/log/nginx/${SITE_NAME}_access.log;
}
NGINX
        ln -sf "$VHOST_AVAIL" "/etc/nginx/sites-enabled/${SITE_NAME}"
        rm -f /etc/nginx/sites-enabled/default
    else
        log_skip "$VHOST_AVAIL already in place"
    fi

    nginx -t
    systemctl reload nginx
else
    log_skip "[12/19] Nginx vhost (PUBLIC_FACING=no - service binds to 127.0.0.1 only)"
fi

# ============================================================================
# 13. Sudoers for fitscan
# ============================================================================

log_step "[13/19] Sudoers for fitscan user (narrow NOPASSWD)"

SUDOERS=/etc/sudoers.d/fitscan
if [ ! -f "$SUDOERS" ]; then
    cat > "$SUDOERS" <<SUDO
# Allow the fitscan user to manage its own services without a password.
fitscan ALL=(root) NOPASSWD: /usr/bin/systemctl restart $SERVICE_API
fitscan ALL=(root) NOPASSWD: /usr/bin/systemctl restart $SERVICE_WORKER
fitscan ALL=(root) NOPASSWD: /usr/bin/systemctl reload nginx
SUDO
    chmod 440 "$SUDOERS"
    visudo -cf "$SUDOERS"
else
    for unit in "$SERVICE_API" "$SERVICE_WORKER"; do
        if ! grep -q "systemctl restart $unit" "$SUDOERS"; then
            echo "fitscan ALL=(root) NOPASSWD: /usr/bin/systemctl restart $unit" >> "$SUDOERS"
        fi
    done
    visudo -cf "$SUDOERS"
fi

# ============================================================================
# 14. Healthcheck (best-effort - service may still be warming)
# ============================================================================

log_step "[14/19] Healthcheck"

# fitscan loads PyTorch + MediaPipe at boot - cold start can take 20-30s.
HEALTH_OK=0
for i in $(seq 1 30); do
    if curl -sf "http://127.0.0.1:$UVICORN_PORT/api/v1/health" >/dev/null 2>&1; then
        log_ok "Health check passed after $((i*2))s"
        HEALTH_OK=1
        break
    fi
    sleep 2
done
if [ "$HEALTH_OK" -eq 0 ]; then
    log_warn "Service didn't pass /api/v1/health within 60s - check 'journalctl -u $SERVICE_API -n 50'"
fi

# ============================================================================
# 15. Netdata Agent (server X-ray)
# ============================================================================

log_step "[15/19] Netdata Agent (server X-ray)"

if [ "${INSTALL_NETDATA:-no}" != "yes" ]; then
    log_skip "INSTALL_NETDATA=$INSTALL_NETDATA (skipping)"
elif systemctl is-active --quiet netdata 2>/dev/null; then
    # Common case on a co-tenant box: warp's bootstrap already installed it.
    log_skip "netdata: already installed + running"
else
    log_info "Installing Netdata (stable channel via kickstart)..."
    wget -qO /tmp/netdata-kickstart.sh https://my-netdata.io/kickstart.sh
    sh /tmp/netdata-kickstart.sh --dont-wait --non-interactive --stable-channel >/dev/null
    rm -f /tmp/netdata-kickstart.sh
fi

NETDATA_CONF=/etc/netdata/netdata.conf
if [ -f "$NETDATA_CONF" ] && ! grep -q "bind socket to IP = 127.0.0.1" "$NETDATA_CONF" 2>/dev/null; then
    log_info "Restricting Netdata to 127.0.0.1:19999"
    sed -i 's|# bind socket to IP = \*|bind socket to IP = 127.0.0.1|' "$NETDATA_CONF" 2>/dev/null || \
        sed -i 's|bind socket to IP = \*|bind socket to IP = 127.0.0.1|' "$NETDATA_CONF"
    systemctl restart netdata 2>/dev/null || true
fi

# ============================================================================
# 16. Cloudflare Tunnel (cloudflared)
# ============================================================================

log_step "[16/19] cloudflared (Cloudflare Tunnel for Netdata)"

if [ "${INSTALL_CLOUDFLARED:-no}" != "yes" ]; then
    log_skip "INSTALL_CLOUDFLARED=$INSTALL_CLOUDFLARED (skipping)"
elif command -v cloudflared >/dev/null 2>&1; then
    log_skip "cloudflared: already installed ($(cloudflared --version 2>&1 | head -1))"
else
    log_info "Adding Cloudflare apt repo + installing cloudflared..."
    curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg | tee /usr/share/keyrings/cloudflare-main.gpg >/dev/null
    echo "deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] https://pkg.cloudflare.com/cloudflared $(lsb_release -cs) main" \
        | tee /etc/apt/sources.list.d/cloudflared.list >/dev/null
    apt-get update >/dev/null
    apt_install_if_missing cloudflared
    log_info "cloudflared installed. Human step required: cloudflared tunnel login (see handoff)"
fi

# ============================================================================
# 17. Vector (Better Stack Logs agent)
# ============================================================================

log_step "[17/19] Vector (Better Stack Logs agent)"

if [ "${INSTALL_LOG_AGENT:-no}" != "yes" ]; then
    log_skip "INSTALL_LOG_AGENT=$INSTALL_LOG_AGENT (skipping)"
elif command -v vector >/dev/null 2>&1; then
    log_skip "vector: already installed ($(vector --version 2>&1 | head -1))"
else
    log_info "Adding Timberio (Vector) apt repo + installing..."
    curl -1sLf 'https://repositories.timber.io/public/vector/setup.deb.sh' | bash >/dev/null
    apt_install_if_missing vector
    # Don't enable + start - Vector with the stock config doesn't ship to
    # any sink, and unconfigured runs spam its journal. Human pastes the
    # Better Stack config + token, then enables.
    systemctl disable vector 2>/dev/null || true
    log_info "vector installed (stopped). Human step required: paste Better Stack token + config (see handoff)"
fi

# ============================================================================
# 18. Handoff
# ============================================================================

HANDOFF=/root/handoff-fitscan.txt
log_step "[done] Writing handoff checklist to $HANDOFF"

ADMIN_KEY=$(grep ^FITSCAN_ADMIN_API_KEY= "$ENV_FILE" | cut -d= -f2)

cat > "$HANDOFF" <<EOF
================================================================================
  fitscan ($APP_ENV) bootstrap complete on $(hostname) - $(date -u +%Y-%m-%dT%H:%M:%SZ)
================================================================================

The script set up everything that doesn't require human judgment or external
state (DNS, license-gated downloads, third-party API keys). The remaining
work is listed below in the order you should do it.

--------------------------------------------------------------------------------
1. ML model weights - SMPL-X + HMR2 (license-gated)
--------------------------------------------------------------------------------
   See fitscan/docs/server-setup.md for the manual walkthrough.
   Until model weights are in place, ENABLE_SMPL_FITTING=false (set above)
   keeps the API serving 2D measurements only.

--------------------------------------------------------------------------------
2. ANTHROPIC_API_KEY
--------------------------------------------------------------------------------
   Get a key from https://console.anthropic.com and set in $ENV_FILE:
     ANTHROPIC_API_KEY=sk-ant-...

   Then restart:
     sudo systemctl restart $SERVICE_API $SERVICE_WORKER

EOF

if [ "$PUBLIC_FACING" = "yes" ]; then
cat >> "$HANDOFF" <<EOF
--------------------------------------------------------------------------------
3. DNS + Let's Encrypt TLS cert
--------------------------------------------------------------------------------
   Add an A record at your DNS provider:
     $DOMAIN  →  $(curl -s4 -m 5 ifconfig.me 2>/dev/null || echo '<this-server-ipv4>')

   Once DNS resolves, run as root:
     apt-get install -y certbot python3-certbot-nginx
     certbot --nginx -d $DOMAIN \\
       --non-interactive --agree-tos -m $LE_EMAIL --redirect

   Then patch APP_BASE_URL:
     sed -i 's|^APP_BASE_URL=http://|APP_BASE_URL=https://|' $ENV_FILE
     sudo systemctl restart $SERVICE_API

EOF
fi

cat >> "$HANDOFF" <<EOF
--------------------------------------------------------------------------------
4. Mint a per-env API key for warp ($APP_ENV)
--------------------------------------------------------------------------------
   The admin key (kept secret) lives in:
     /root/.fitscan-admin-key
     $ENV_FILE  (FITSCAN_ADMIN_API_KEY)

   Use it ONCE to mint a working key for warp:

EOF

if [ "$PUBLIC_FACING" = "yes" ]; then
cat >> "$HANDOFF" <<EOF
     curl -X POST https://$DOMAIN/api/v1/keys/register \\
       -H "X-Admin-API-Key: $ADMIN_KEY" \\
       -F "owner_name=warp-$APP_ENV" \\
       -F "owner_email=ops@nidlo.app" \\
       -F "tier=$([ "$APP_ENV" = "production" ] && echo enterprise || echo pro)"

EOF
else
cat >> "$HANDOFF" <<EOF
     curl -X POST http://127.0.0.1:$UVICORN_PORT/api/v1/keys/register \\
       -H "X-Admin-API-Key: $ADMIN_KEY" \\
       -F "owner_name=warp-$APP_ENV" \\
       -F "owner_email=ops@nidlo.app" \\
       -F "tier=$([ "$APP_ENV" = "production" ] && echo enterprise || echo pro)"

EOF
fi

cat >> "$HANDOFF" <<EOF
   Then on the warp server, paste both into its .env:
     FITSCAN_API_KEY=<minted-key-from-the-curl-response>
     FITSCAN_ADMIN_API_KEY=$ADMIN_KEY

   And re-cache:
     su - deploy -c "cd /var/www/nidlo/warp-$APP_ENV && php artisan config:cache"

--------------------------------------------------------------------------------
5. Cloudflare Tunnel - finish setup (skip if INSTALL_CLOUDFLARED=no, or
   already done by warp's bootstrap on a co-tenant box)
--------------------------------------------------------------------------------
   cloudflared is installed but unconfigured. Do this once per server:

     a. sudo cloudflared tunnel login
        (browser auth - pick the snadstudio.com or nidlo.app zone)
     b. sudo cloudflared tunnel create nidlo-netdata-$APP_ENV
     c. sudo cloudflared tunnel route dns nidlo-netdata-$APP_ENV netdata-$APP_ENV.snadstudio.com
     d. Write /etc/cloudflared/config.yml (replace <tunnel-id>):
          tunnel: nidlo-netdata-$APP_ENV
          credentials-file: /root/.cloudflared/<tunnel-id>.json
          ingress:
            - hostname: netdata-$APP_ENV.snadstudio.com
              service: http://127.0.0.1:19999
            - service: http_status:404
     e. sudo cloudflared service install && sudo systemctl enable --now cloudflared
     f. In Cloudflare → Zero Trust → Access, create an Application for
        netdata-$APP_ENV.snadstudio.com gated by your email.

--------------------------------------------------------------------------------
6. Better Stack Logs - finish setup (skip if INSTALL_LOG_AGENT=no)
--------------------------------------------------------------------------------
   Vector is installed but not running:

     a. Sign up at betterstack.com (free tier: 1 GB/day logs).
     b. Create a Logs source, copy the install command (embeds your token).
     c. Replace /etc/vector/vector.toml with their generated config.
     d. Append this stanza so fitscan systemd journals are tagged + shipped:

          [transforms.tag_env]
          type = "remap"
          inputs = ["journald"]
          source = '.environment = "$APP_ENV"'

     e. Enable + start:
          sudo systemctl enable --now vector

--------------------------------------------------------------------------------
7. Better Stack Uptime - add HTTP monitor
--------------------------------------------------------------------------------
   In Better Stack → Uptime → New Monitor, add:
     fitscan-$APP_ENV   $([ "$PUBLIC_FACING" = "yes" ] && echo "https://$DOMAIN/api/v1/health" || echo "(internal only - skip)")   HTTP 200, 3-min

   Alerts: Slack #nidlo-incidents + email. Threshold: 2 consecutive failures.

--------------------------------------------------------------------------------
8. Verify end-to-end
--------------------------------------------------------------------------------
   Service status:
     sudo systemctl status $SERVICE_API
     sudo systemctl status $SERVICE_WORKER

   Tail logs:
     tail -f $CHECKOUT_DIR/logs/api.log
     tail -f $CHECKOUT_DIR/logs/worker.log

   Health (internal):
     curl -s http://127.0.0.1:$UVICORN_PORT/api/v1/health | jq

EOF

if [ "$PUBLIC_FACING" = "yes" ]; then
cat >> "$HANDOFF" <<EOF
   Health (public, after TLS):
     curl -s https://$DOMAIN/api/v1/health | jq

EOF
fi

cat >> "$HANDOFF" <<EOF
--------------------------------------------------------------------------------
Reference
--------------------------------------------------------------------------------
- DB credentials:        cat /root/.fitscan-db-creds
- Admin API key:         cat /root/.fitscan-admin-key
- This .env file:        $ENV_FILE
- API systemd unit:      $API_UNIT
- Worker systemd unit:   $WORKER_UNIT
EOF

if [ "$PUBLIC_FACING" = "yes" ]; then
cat >> "$HANDOFF" <<EOF
- Nginx vhost:           $VHOST_AVAIL
EOF
fi

cat >> "$HANDOFF" <<EOF
- Sudoers:               $SUDOERS
- ML setup walkthrough:  fitscan/docs/server-setup.md (in the fitscan repo)
- Observability ref:     backend/docs/observability.md (in the warp repo)
- Server split runbook:  backend/docs/server-split-migration.md (in the warp repo)
EOF

echo
log_step "Done. See: $HANDOFF"
log_info "Re-run this script anytime - already-done steps will skip."
