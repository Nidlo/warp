#!/usr/bin/env bash
# =============================================================================
# StitchHub Backend — Server Setup & Deployment (Standalone)
# =============================================================================
# Self-contained script for provisioning an Ubuntu server for the Laravel backend.
# Lives inside the backend repo — no dependency on the root monorepo.
#
# Usage:
#   ./deploy/setup-server.sh --staging      # First-time staging setup
#   ./deploy/setup-server.sh --production   # First-time production setup
#
# Or via Makefile:
#   make deploy-staging
#   make deploy-production
#
# For code updates, use:  make deploy
#
# ARCHITECTURE:
#   Backend API     → Nginx + PHP-FPM 8.4
#   Queue Worker    → Supervisor (2 processes, auto-restart)
#   WebSocket       → Supervisor (Laravel Reverb, port 8080)
#   Scheduler       → Cron job (every minute)
#   Database        → PostgreSQL (local or managed)
#   Cache/Queue     → Redis
#   Frontend        → Vercel (NOT on this server)
#
# Designed for Ubuntu 22.04/24.04 LTS.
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
step()    { echo -e "\n${BOLD}${CYAN}▸ $*${NC}"; }
die()     { error "$@"; exit 1; }

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------
# Resolve the backend directory (where this repo is cloned on the server)
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BACKEND_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
DEPLOY_DIR="$SCRIPT_DIR"
APP_USER="www-data"
PHP_VERSION="8.4"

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

# =============================================================================
# FIRST-TIME SERVER SETUP
# =============================================================================

echo -e "\n${BOLD}${CYAN}"
echo "  ╔═══════════════════════════════════════════╗"
echo "  ║   StitchHub Backend — Setup ($MODE)  ║"
echo "  ╚═══════════════════════════════════════════╝"
echo -e "${NC}"

# Must be root
if [ "$(id -u)" -ne 0 ]; then
    die "This script must be run as root (sudo)"
fi

# ---------------------------------------------------------------------------
# 1. System Packages
# ---------------------------------------------------------------------------
step "1/9 — Installing system packages"

apt-get update -qq

# Add PHP repository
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
# 2. Composer
# ---------------------------------------------------------------------------
step "2/9 — Installing Composer"

if ! command -v composer &>/dev/null; then
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
fi
success "Composer $(composer --version 2>/dev/null | grep -oP '\d+\.\d+\.\d+' | head -1)"

# ---------------------------------------------------------------------------
# 3. Database
# ---------------------------------------------------------------------------
step "3/9 — Setting up PostgreSQL"

systemctl enable postgresql
systemctl start postgresql

# Create database & user (idempotent)
sudo -u postgres psql -tc "SELECT 1 FROM pg_roles WHERE rolname='stitchhub'" | grep -q 1 || \
    sudo -u postgres psql -c "CREATE USER stitchhub WITH PASSWORD 'CHANGE_ME_IMMEDIATELY';"

sudo -u postgres psql -tc "SELECT 1 FROM pg_database WHERE datname='stitchhub'" | grep -q 1 || \
    sudo -u postgres psql -c "CREATE DATABASE stitchhub OWNER stitchhub;"

if [ "$MODE" = "staging" ]; then
    sudo -u postgres psql -tc "SELECT 1 FROM pg_database WHERE datname='stitchhub_testing'" | grep -q 1 || \
        sudo -u postgres psql -c "CREATE DATABASE stitchhub_testing OWNER stitchhub;"
fi

success "PostgreSQL configured"
warn "IMPORTANT: Change the database password in .env AND PostgreSQL"

# ---------------------------------------------------------------------------
# 4. Redis
# ---------------------------------------------------------------------------
step "4/9 — Configuring Redis"

systemctl enable redis-server
systemctl start redis-server
success "Redis running"

# ---------------------------------------------------------------------------
# 5. Application Code
# ---------------------------------------------------------------------------
step "5/9 — Setting up application"

cd "$BACKEND_DIR"

# Install dependencies
if [ "$MODE" = "production" ]; then
    composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev
else
    composer install --no-interaction --prefer-dist --optimize-autoloader
fi

# Environment file
if [ ! -f ".env" ]; then
    cp .env.example .env
    php artisan key:generate --force
    warn "Created .env — update it with real credentials!"
fi

# Migrations & seeding
php artisan migrate --force
php artisan db:seed --force

# Storage link
php artisan storage:link 2>/dev/null || true

# Permissions
chown -R $APP_USER:$APP_USER "$BACKEND_DIR/storage" "$BACKEND_DIR/bootstrap/cache"
chmod -R 775 "$BACKEND_DIR/storage" "$BACKEND_DIR/bootstrap/cache"

success "Application code ready"

# ---------------------------------------------------------------------------
# 6. Nginx
# ---------------------------------------------------------------------------
step "6/9 — Configuring Nginx"

NGINX_CONF="/etc/nginx/sites-available/stitchhub-backend"

if [ -f "$DEPLOY_DIR/nginx/stitchhub-backend.conf" ]; then
    cp "$DEPLOY_DIR/nginx/stitchhub-backend.conf" "$NGINX_CONF"
    ln -sf "$NGINX_CONF" /etc/nginx/sites-enabled/stitchhub-backend
    rm -f /etc/nginx/sites-enabled/default

    if nginx -t 2>/dev/null; then
        systemctl reload nginx
        success "Nginx configured"
    else
        warn "Nginx config has errors — run: sudo nginx -t"
    fi
else
    warn "No Nginx config found at $DEPLOY_DIR/nginx/"
    info "Expected: $DEPLOY_DIR/nginx/stitchhub-backend.conf"
fi

# ---------------------------------------------------------------------------
# 7. Supervisor (Queue Worker + Reverb)
# ---------------------------------------------------------------------------
step "7/9 — Configuring Supervisor"

SUPERVISOR_DIR="/etc/supervisor/conf.d"

# Queue worker
if [ -f "$DEPLOY_DIR/supervisor/stitchhub-queue.conf" ]; then
    sed "s|/var/www/stitchhub/backend|$BACKEND_DIR|g" \
        "$DEPLOY_DIR/supervisor/stitchhub-queue.conf" > "$SUPERVISOR_DIR/stitchhub-queue.conf"
    success "Queue worker config installed"
else
    warn "No queue supervisor config found"
fi

# Reverb (WebSocket)
if [ -f "$DEPLOY_DIR/supervisor/stitchhub-reverb.conf" ]; then
    sed "s|/var/www/stitchhub/backend|$BACKEND_DIR|g" \
        "$DEPLOY_DIR/supervisor/stitchhub-reverb.conf" > "$SUPERVISOR_DIR/stitchhub-reverb.conf"
    success "Reverb supervisor config installed"
else
    warn "No Reverb supervisor config found"
fi

supervisorctl reread
supervisorctl update
supervisorctl start all 2>/dev/null || true

success "Supervisor configured"
info "Check status: sudo supervisorctl status"

# ---------------------------------------------------------------------------
# 8. Cron (Laravel Scheduler)
# ---------------------------------------------------------------------------
step "8/9 — Configuring Cron (Scheduler)"

CRON_LINE="* * * * * cd $BACKEND_DIR && php artisan schedule:run >> /dev/null 2>&1"

if sudo crontab -u $APP_USER -l 2>/dev/null | grep -q "schedule:run"; then
    success "Scheduler cron already configured"
else
    (sudo crontab -u $APP_USER -l 2>/dev/null; echo "$CRON_LINE") | sudo crontab -u $APP_USER -
    success "Scheduler cron installed (runs every minute)"
fi

# ---------------------------------------------------------------------------
# 9. Cache & Optimize
# ---------------------------------------------------------------------------
step "9/9 — Optimizing"

cd "$BACKEND_DIR"
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache 2>/dev/null || true
success "Application optimized"

# =============================================================================
# Summary
# =============================================================================
echo ""
echo -e "${BOLD}${GREEN}"
echo "  ╔═══════════════════════════════════════════╗"
echo "  ║       Backend Server Setup Complete!      ║"
echo "  ╚═══════════════════════════════════════════╝"
echo -e "${NC}"
echo ""
echo "  What's running:"
echo "  ┌─────────────────────┬──────────────────────────────────┐"
echo "  │ Service             │ Managed By                       │"
echo "  ├─────────────────────┼──────────────────────────────────┤"
echo "  │ PHP-FPM             │ systemd (auto-start on boot)     │"
echo "  │ Nginx               │ systemd (auto-start on boot)     │"
echo "  │ PostgreSQL          │ systemd (auto-start on boot)     │"
echo "  │ Redis               │ systemd (auto-start on boot)     │"
echo "  │ Queue Worker (x2)   │ Supervisor (auto-restart)        │"
echo "  │ Reverb WebSocket    │ Supervisor (auto-restart)        │"
echo "  │ Laravel Scheduler   │ Cron (every minute)              │"
echo "  │ Frontend            │ Vercel (separate)                │"
echo "  └─────────────────────┴──────────────────────────────────┘"
echo ""
echo "  Next steps:"
echo "    1. Update $BACKEND_DIR/.env with real credentials"
echo "    2. Update Nginx config with your domain name"
echo "    3. Set up SSL: sudo certbot --nginx -d YOUR_DOMAIN"
echo "    4. Point Vercel frontend env vars to this server's API URL"
echo ""
echo "  Deploy updates:  cd $BACKEND_DIR && make deploy"
echo "  Server status:   cd $BACKEND_DIR && make server-status"
echo "  Server logs:     cd $BACKEND_DIR && make server-logs"
echo ""
