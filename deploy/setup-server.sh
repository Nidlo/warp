#!/usr/bin/env bash
# =============================================================================
# Nidlo Backend (warp) - First-time server provisioning
# =============================================================================
# Idempotent Ubuntu 22.04 / 24.04 LTS provisioner. Installs the full stack and
# wires the per-env supervisor + nginx + cron configs that live in deploy/.
#
# Usage:
#   sudo ./deploy/setup-server.sh --staging
#   sudo ./deploy/setup-server.sh --production
#
# Or via Makefile:
#   make deploy-staging
#   make deploy-production
#
# For code updates AFTER first-time setup, use:  make deploy
#
# Topology after this script runs:
#   Backend API     -> Nginx + PHP-FPM 8.4 (port 443, TLS via certbot later)
#   Queue Worker    -> Supervisor (5 processes, auto-restart, redis driver)
#   WebSocket       -> Supervisor (Laravel Reverb, 127.0.0.1:6001 prod / :6002 staging)
#   Scheduler       -> Cron (per-env user crontab, every minute)
#   Database        -> PostgreSQL (local; managed Postgres is an option later)
#   Cache + Queue   -> Redis (two logical DBs: sessions on 0, cache on 1)
#   Swap            -> 4 GB swapfile, swappiness=10 (OOM guard for AI workload)
#   Frontend        -> Vercel (NOT on this server)
#
# Both staging and production CAN coexist on a single VPS - the per-env config
# filenames in deploy/supervisor/, deploy/nginx/, deploy/cron/ ensure no name
# collisions. Reverb on 6001 (prod) vs 6002 (staging) keeps the WS ports
# separate. Run this script once per env.
# =============================================================================

set -euo pipefail

# ---------------------------------------------------------------------------
# Colors
# ---------------------------------------------------------------------------
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m'

info()    { echo -e "${BLUE}[INFO]${NC}  $*"; }
success() { echo -e "${GREEN}[OK]${NC}    $*"; }
warn()    { echo -e "${YELLOW}[WARN]${NC}  $*"; }
error()   { echo -e "${RED}[ERR]${NC}   $*"; }
step()    { echo -e "\n${BOLD}${CYAN}=> $*${NC}"; }
die()     { error "$@"; exit 1; }

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
DEPLOY_DIR="$SCRIPT_DIR"
APP_USER="deploy"
PHP_VERSION="8.4"
SWAP_SIZE_GB="4"

# Flags
MODE=""

for arg in "$@"; do
    case "$arg" in
        --staging)    MODE="staging" ;;
        --production) MODE="production" ;;
        --help|-h)
            echo "Usage: setup-server.sh [OPTIONS]"
            echo ""
            echo "Options:"
            echo "  --staging      First-time staging server setup"
            echo "  --production   First-time production server setup"
            echo "  --help         Show this help"
            echo ""
            echo "For code updates, use: make deploy"
            exit 0
            ;;
    esac
done

if [ -z "$MODE" ]; then
    die "Specify --staging or --production"
fi

# Per-env identifiers. Keep in sync with deploy/supervisor/, deploy/nginx/, deploy/cron/.
DB_NAME="nidlo_${MODE}"
DB_USER="nidlo_${MODE}"
REVERB_PORT="$([ "$MODE" = "production" ] && echo 6001 || echo 6002)"
SUPERVISOR_QUEUE_CONF="nidlo-queue-${MODE}.conf"
SUPERVISOR_REVERB_CONF="nidlo-reverb-${MODE}.conf"
NGINX_CONF_NAME="nidlo-warp-${MODE}"
CRON_FILE="nidlo-scheduler-${MODE}"

# =============================================================================
# FIRST-TIME SERVER SETUP
# =============================================================================

echo -e "\n${BOLD}${CYAN}"
echo "  ============================================"
echo "    Nidlo Backend (warp) - Setup ($MODE)"
echo "  ============================================"
echo -e "${NC}"

# Must be root
if [ "$(id -u)" -ne 0 ]; then
    die "This script must be run as root (sudo)"
fi

# ---------------------------------------------------------------------------
# 1. System Packages
# ---------------------------------------------------------------------------
step "1/10 - Installing system packages"

apt-get update -qq

if ! command -v php$PHP_VERSION &>/dev/null; then
    apt-get install -y software-properties-common
    add-apt-repository -y ppa:ondrej/php
    apt-get update -qq
fi

apt-get install -y \
    php${PHP_VERSION}-fpm \
    php${PHP_VERSION}-pgsql \
    php${PHP_VERSION}-mbstring \
    php${PHP_VERSION}-xml \
    php${PHP_VERSION}-curl \
    php${PHP_VERSION}-gd \
    php${PHP_VERSION}-bcmath \
    php${PHP_VERSION}-zip \
    php${PHP_VERSION}-redis \
    php${PHP_VERSION}-intl \
    php${PHP_VERSION}-fileinfo \
    nginx \
    postgresql \
    postgresql-contrib \
    redis-server \
    supervisor \
    git \
    unzip \
    curl \
    acl

success "System packages installed"

# ---------------------------------------------------------------------------
# 2. Swap file (OOM guard for AI workload colocation)
# ---------------------------------------------------------------------------
step "2/10 - Configuring ${SWAP_SIZE_GB}GB swap"

if swapon --show | grep -q '/swapfile'; then
    info "Swap already configured: $(swapon --show | grep /swapfile)"
else
    fallocate -l "${SWAP_SIZE_GB}G" /swapfile
    chmod 600 /swapfile
    mkswap /swapfile
    swapon /swapfile
    grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
    # Swappiness 10 = swap reluctantly (default 60 is too eager for DB hosts)
    grep -q '^vm.swappiness' /etc/sysctl.conf \
        || echo 'vm.swappiness=10' >> /etc/sysctl.conf
    sysctl -p >/dev/null
    success "Swap enabled (${SWAP_SIZE_GB}G at /swapfile, vm.swappiness=10)"
fi

# ---------------------------------------------------------------------------
# 3. Composer
# ---------------------------------------------------------------------------
step "3/10 - Installing Composer"

if ! command -v composer &>/dev/null; then
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
fi
success "Composer $(composer --version 2>/dev/null | grep -oP '\d+\.\d+\.\d+' | head -1)"

# ---------------------------------------------------------------------------
# 4. Deploy user
# ---------------------------------------------------------------------------
step "4/10 - Ensuring deploy user exists"

if ! id "$APP_USER" &>/dev/null; then
    adduser --disabled-password --gecos "" "$APP_USER"
    success "Created user '$APP_USER'"
else
    info "User '$APP_USER' already exists"
fi

# Make the checkout writable by the deploy user (the live server already has
# this; idempotent re-run is safe)
chown -R "$APP_USER:$APP_USER" "$BACKEND_DIR"

# ---------------------------------------------------------------------------
# 5. Database
# ---------------------------------------------------------------------------
step "5/10 - Setting up PostgreSQL"

systemctl enable postgresql
systemctl start postgresql

sudo -u postgres psql -tc "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'" | grep -q 1 || \
    sudo -u postgres psql -c "CREATE USER ${DB_USER} WITH PASSWORD 'CHANGE_ME_IMMEDIATELY';"

sudo -u postgres psql -tc "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'" | grep -q 1 || \
    sudo -u postgres psql -c "CREATE DATABASE ${DB_NAME} OWNER ${DB_USER};"

success "PostgreSQL configured (db=${DB_NAME}, user=${DB_USER})"
warn "Rotate the placeholder DB password before going live - it is in the .env file you write next."

# ---------------------------------------------------------------------------
# 6. Redis
# ---------------------------------------------------------------------------
step "6/10 - Configuring Redis"

systemctl enable redis-server
systemctl start redis-server
success "Redis running"

# ---------------------------------------------------------------------------
# 7. Application Code
# ---------------------------------------------------------------------------
step "7/10 - Setting up application"

cd "$BACKEND_DIR"

# Install dependencies as the deploy user (composer caches in $HOME)
if [ "$MODE" = "production" ]; then
    sudo -u "$APP_USER" composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
else
    sudo -u "$APP_USER" composer install --no-interaction --prefer-dist --optimize-autoloader
fi

# Environment file
if [ ! -f ".env" ]; then
    sudo -u "$APP_USER" cp .env.example .env
    sudo -u "$APP_USER" php artisan key:generate --force
    warn "Created .env - fill in all third-party credentials before launch."
    warn "See docs/deploy-runbook.md, section 'A.7.5 Env-var checklist'."
fi

# Migrations + seed (idempotent; safe to re-run)
sudo -u "$APP_USER" php artisan migrate --force
sudo -u "$APP_USER" php artisan db:seed --force

# Storage symlink
sudo -u "$APP_USER" php artisan storage:link 2>/dev/null || true

# Storage + bootstrap/cache permissions.
#
# Two-user trap this avoids: nginx + PHP-FPM upload files as their own
# user (www-data on default Ubuntu), the supervisor queue worker reads
# them as $APP_USER (deploy). Without group-sharing + the setgid bit on
# directories, the worker fails with "Permission denied" on every scan
# upload because it can't read www-data-owned files.
#
# Fix:
#   - chown to $APP_USER:www-data so both writers + readers share a group
#   - chmod 775 so the group has rwx access
#   - setgid (g+s) on every directory so NEW files created inside inherit
#     the www-data group regardless of who creates them
#   - usermod $APP_USER into the www-data group as a belt+suspenders for
#     the edge case where PHP-FPM has been swapped to run as www-data
#     (default) rather than $APP_USER
#
# If you later swap PHP-FPM to run as $APP_USER directly (see /etc/php/8.4/
# fpm/pool.d/www.conf), the dual-user trap is eliminated entirely and
# these flags become redundant - they stay harmless.
chown -R "$APP_USER:www-data" "$BACKEND_DIR/storage" "$BACKEND_DIR/bootstrap/cache"
chmod -R u+rwX,g+rwX,o+rX "$BACKEND_DIR/storage" "$BACKEND_DIR/bootstrap/cache"
find "$BACKEND_DIR/storage" "$BACKEND_DIR/bootstrap/cache" -type d -exec chmod g+s {} \;
usermod -aG www-data "$APP_USER" || true

success "Application code ready"

# ---------------------------------------------------------------------------
# 8. Nginx
# ---------------------------------------------------------------------------
step "8/10 - Configuring Nginx (${NGINX_CONF_NAME})"

NGINX_SRC="$DEPLOY_DIR/nginx/${NGINX_CONF_NAME}.conf"
NGINX_DST="/etc/nginx/sites-available/${NGINX_CONF_NAME}"

if [ -f "$NGINX_SRC" ]; then
    cp "$NGINX_SRC" "$NGINX_DST"
    ln -sf "$NGINX_DST" "/etc/nginx/sites-enabled/${NGINX_CONF_NAME}"
    rm -f /etc/nginx/sites-enabled/default

    if nginx -t 2>/dev/null; then
        systemctl reload nginx
        success "Nginx configured"
    else
        warn "Nginx config has errors - run: sudo nginx -t"
        warn "(TLS certs are not yet issued; certbot step happens later)"
    fi
else
    warn "Missing $NGINX_SRC - skipping nginx install"
fi

# ---------------------------------------------------------------------------
# 9. Supervisor (queue worker + Reverb)
# ---------------------------------------------------------------------------
step "9/10 - Configuring Supervisor (${SUPERVISOR_QUEUE_CONF}, ${SUPERVISOR_REVERB_CONF})"

SUPERVISOR_DIR="/etc/supervisor/conf.d"

if [ -f "$DEPLOY_DIR/supervisor/${SUPERVISOR_QUEUE_CONF}" ]; then
    cp "$DEPLOY_DIR/supervisor/${SUPERVISOR_QUEUE_CONF}" "$SUPERVISOR_DIR/"
    success "Queue worker config installed (5 procs, ${APP_USER}, redis)"
else
    warn "Missing $DEPLOY_DIR/supervisor/${SUPERVISOR_QUEUE_CONF}"
fi

if [ -f "$DEPLOY_DIR/supervisor/${SUPERVISOR_REVERB_CONF}" ]; then
    cp "$DEPLOY_DIR/supervisor/${SUPERVISOR_REVERB_CONF}" "$SUPERVISOR_DIR/"
    success "Reverb supervisor config installed (127.0.0.1:${REVERB_PORT})"
else
    warn "Missing $DEPLOY_DIR/supervisor/${SUPERVISOR_REVERB_CONF}"
fi

supervisorctl reread
supervisorctl update
supervisorctl start "nidlo-queue-${MODE}:*" 2>/dev/null || true
supervisorctl start "nidlo-reverb-${MODE}" 2>/dev/null || true

info "Verify supervised processes: sudo supervisorctl status | grep ${MODE}"

# ---------------------------------------------------------------------------
# 10. Cron (Laravel Scheduler) + Optimize
# ---------------------------------------------------------------------------
step "10/10 - Configuring scheduler cron + optimizing"

CRON_LINE="* * * * * cd $BACKEND_DIR && /usr/bin/php artisan schedule:run >> /dev/null 2>&1"

if crontab -u "$APP_USER" -l 2>/dev/null | grep -Fq "$BACKEND_DIR && /usr/bin/php artisan schedule:run"; then
    success "Scheduler cron already configured for $APP_USER"
else
    (crontab -u "$APP_USER" -l 2>/dev/null; echo "$CRON_LINE") | crontab -u "$APP_USER" -
    success "Scheduler cron installed (runs every minute as $APP_USER)"
fi

cd "$BACKEND_DIR"
sudo -u "$APP_USER" php artisan config:cache
sudo -u "$APP_USER" php artisan route:cache
sudo -u "$APP_USER" php artisan view:cache
sudo -u "$APP_USER" php artisan event:cache 2>/dev/null || true
success "Application optimized"

# =============================================================================
# Summary
# =============================================================================
echo ""
echo -e "${BOLD}${GREEN}"
echo "  ============================================"
echo "        Server setup complete ($MODE)"
echo "  ============================================"
echo -e "${NC}"
echo ""
echo "  Services:"
printf "    %-22s %s\n" "PHP-FPM"           "systemd"
printf "    %-22s %s\n" "Nginx"             "systemd"
printf "    %-22s %s\n" "PostgreSQL"        "systemd"
printf "    %-22s %s\n" "Redis"             "systemd"
printf "    %-22s %s\n" "Queue worker (x5)" "supervisor (nidlo-queue-$MODE)"
printf "    %-22s %s\n" "Reverb WebSocket"  "supervisor (nidlo-reverb-$MODE, :$REVERB_PORT)"
printf "    %-22s %s\n" "Scheduler"         "cron (-u $APP_USER, every minute)"
printf "    %-22s %s\n" "Swap"              "${SWAP_SIZE_GB}G at /swapfile (vm.swappiness=10)"
echo ""
echo "  Next steps:"
echo "    1. Fill credentials in $BACKEND_DIR/.env"
echo "       (see docs/deploy-runbook.md section 'A.7.5 Env-var checklist')"
echo "    2. Update server_name in /etc/nginx/sites-available/${NGINX_CONF_NAME}"
echo "    3. Issue TLS:  sudo certbot --nginx -d <your-hostname>"
echo "    4. Point Vercel frontend env vars at this server"
echo ""
echo "  Deploy updates:  cd $BACKEND_DIR && make deploy"
echo "  Server status:   cd $BACKEND_DIR && make server-status"
echo "  Server logs:     cd $BACKEND_DIR && make server-logs"
echo ""
