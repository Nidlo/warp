#!/usr/bin/env bash
# Bootstrap a fresh Ubuntu 24.04 server to run warp (Nidlo Laravel backend).
# Idempotent - safe to re-run after any failure; already-done steps skip
# in milliseconds.
#
# What it does:
#   1.  Sanity (root + Ubuntu 24.04 + ports 80/443 free)
#   2.  Gather inputs (DOMAIN, deploy pubkey, LE email, env)
#   3.  apt: PHP 8.4 + Postgres 16 + Redis + Nginx + Supervisor + Composer
#   4.  UFW: 22 / 80 / 443
#   5.  Deploy user + authorized_keys
#   6.  Per-repo GitHub deploy key generation + paused for human to register
#   7.  Clone Nidlo/warp at the chosen branch
#   8.  composer install --no-scripts (avoids the routes/ai.php abort_if bug)
#   9.  Postgres role + database
#   10. Write fresh .env (DB + Redis + Sanctum + Reverb keys generated below)
#   11. APP_KEY + package:discover + migrate + caches
#   12. Generate Reverb APP_ID/KEY/SECRET, patch .env, set frontend-visible host/port/scheme
#   13. Supervisor program for nidlo-reverb-{ENV}
#   14. Nginx vhost (HTTP only - TLS deferred to certbot, see handoff)
#   15. /etc/sudoers.d/deploy with the narrow NOPASSWD set
#   16. Netdata Agent (server X-ray, bound to 127.0.0.1)
#   17. cloudflared (Cloudflare Tunnel for Netdata access)
#   18. Vector (Better Stack Logs agent - apt install only; token paste in handoff)
#   19. Write /root/handoff.txt with the still-manual checklist
#
# What it does NOT do (intentionally - see handoff.txt):
#   - DNS A record (you configure at your registrar)
#   - Let's Encrypt cert issuance (DNS must propagate first)
#   - Service API keys (Moolre / Paystack / ImageKit / Resend / Sentry - fill later)
#   - Fitscan API key wiring (mint on the fitscan box, paste here)
#   - Vercel env vars on the weft side
#   - Cloudflare Tunnel login + route (per-account; first-run human step)
#   - Better Stack Logs token paste (per-account; handoff documents the steps)
#   - Healthchecks.io ping URL paste (per-check; handoff documents the steps)
#
# Run:
#     sudo bash scripts/bootstrap/bootstrap-warp.sh
#
# Unattended (CI / re-provisioning) - pre-set these env vars:
#     DOMAIN=api.nidlo.app
#     APP_ENV=production         # or 'staging'
#     LE_EMAIL=ops@nidlo.app
#     DEPLOY_PUBKEY="ssh-ed25519 AAAA..."
#     INSTALL_NETDATA=yes        # default yes for production, no for staging
#     INSTALL_CLOUDFLARED=yes    # default yes for production, no for staging
#     INSTALL_LOG_AGENT=yes      # default yes for production, no for staging
#     UNATTENDED=1               # disables the "press enter to continue" pauses
#                                # - implies you've already added the deploy key
#                                # to GitHub or handle it out-of-band

set -e

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "${HERE}/lib/common.sh"
source "${HERE}/lib/prompts.sh"

# ============================================================================
# 0. Sanity
# ============================================================================

require_root
require_ubuntu_24_04

if ss -tlnp 2>/dev/null | grep -qE ':80\s|:443\s'; then
    log_warn "Something's already bound to 80 or 443 on this box."
    log_warn "  If that's a previous nginx, the script will reconfigure it."
    log_warn "  If it's an unrelated service, you should stop it first."
    if [ -z "${UNATTENDED:-}" ]; then
        prompt_yes_no "Continue anyway?" "n" || die "Aborted."
    fi
fi

# ============================================================================
# 1. Gather inputs
# ============================================================================

cat <<'BANNER'

  ╔══════════════════════════════════════════════════════════════╗
  ║    bootstrap-warp.sh - Nidlo Laravel backend installer       ║
  ║    Provisions a fresh Ubuntu 24.04 server end-to-end.        ║
  ║    Idempotent - safe to re-run after any failure.            ║
  ╚══════════════════════════════════════════════════════════════╝

BANNER

log_step "Gathering inputs"

prompt_default APP_ENV    "Environment [production|staging]" "production"
[[ "$APP_ENV" =~ ^(production|staging)$ ]] || die "APP_ENV must be 'production' or 'staging'"

if [ "$APP_ENV" = "production" ]; then
    DEFAULT_DOMAIN="api.nidlo.app"
else
    DEFAULT_DOMAIN="api.staging.nidlo.app"
fi

prompt_default DOMAIN     "Public hostname (DNS A record will point here)" "$DEFAULT_DOMAIN"
prompt_default LE_EMAIL   "Email for Let's Encrypt registration"           "ops@nidlo.app"
prompt_multiline DEPLOY_PUBKEY \
    "Paste the contents of your local ~/.ssh/nidlo_deploy.pub (the pub key, one line)"

[ -n "$DEPLOY_PUBKEY" ] || die "DEPLOY_PUBKEY is empty - can't proceed without an admin key"

# Monitoring stack - defaults differ by APP_ENV. Production gets the full
# stack; staging stays lean (no per-VPS metrics noise, fewer Better Stack
# free-tier slots burned). See docs/observability.md for the rationale.
if [ "$APP_ENV" = "production" ]; then
    DEFAULT_MON_FLAG="yes"
else
    DEFAULT_MON_FLAG="no"
fi
prompt_default INSTALL_NETDATA     "Install Netdata Agent (server X-ray)? [yes|no]"          "$DEFAULT_MON_FLAG"
prompt_default INSTALL_CLOUDFLARED "Install cloudflared (Cloudflare Tunnel)? [yes|no]"       "$DEFAULT_MON_FLAG"
prompt_default INSTALL_LOG_AGENT   "Install Vector (Better Stack Logs agent)? [yes|no]"     "$DEFAULT_MON_FLAG"

CHECKOUT_DIR="/var/www/nidlo/warp-${APP_ENV}"
SUPERVISOR_PROG="nidlo-reverb-${APP_ENV}"
case "$APP_ENV" in
    production) REVERB_BIND_PORT=6001; SITE_NAME="warp-production" ;;
    staging)    REVERB_BIND_PORT=6002; SITE_NAME="warp-staging" ;;
esac

echo
log_info "Will install warp ($APP_ENV) at: $CHECKOUT_DIR"
log_info "Public hostname:                   $DOMAIN"
log_info "Reverb internal bind:              127.0.0.1:$REVERB_BIND_PORT"
log_info "Supervisor program:                $SUPERVISOR_PROG"
log_info "Netdata Agent:                     $INSTALL_NETDATA"
log_info "Cloudflare Tunnel (cloudflared):   $INSTALL_CLOUDFLARED"
log_info "Vector (BetterStack Logs):         $INSTALL_LOG_AGENT"
echo

if [ -z "${UNATTENDED:-}" ]; then
    prompt_yes_no "Proceed?" "y" || die "Aborted."
fi

# ============================================================================
# 2. apt - system packages
# ============================================================================

log_step "[2/17] System packages"

apt-get update >/dev/null
apt_install_if_missing software-properties-common ca-certificates curl gnupg lsb-release jq

add_apt_repository_if_missing ppa:ondrej/php
apt-get update >/dev/null

apt_install_if_missing \
    php8.4-cli php8.4-fpm \
    php8.4-pgsql php8.4-redis php8.4-intl \
    php8.4-mbstring php8.4-xml php8.4-bcmath \
    php8.4-gd php8.4-zip php8.4-curl \
    postgresql-16 postgresql-client-16 \
    redis-server nginx supervisor \
    build-essential pkg-config libpq-dev git

if ! command -v composer >/dev/null; then
    log_info "composer: installing"
    curl -sS https://getcomposer.org/installer | php -- \
        --install-dir=/usr/local/bin --filename=composer --quiet
else
    log_skip "composer: already installed ($(composer --version | head -1))"
fi

# Make PHP 8.4 the default `php` (Ondrej installs it as php8.4)
update-alternatives --set php /usr/bin/php8.4 2>/dev/null || true

# ============================================================================
# 3. UFW
# ============================================================================

log_step "[3/17] UFW firewall"

if ! command -v ufw >/dev/null; then
    apt_install_if_missing ufw
fi
ufw_allow_if_missing 22/tcp
ufw_allow_if_missing 80/tcp
ufw_allow_if_missing 443/tcp
ufw --force enable >/dev/null

# ============================================================================
# 4. Deploy user
# ============================================================================

log_step "[4/17] Deploy user"

ensure_user deploy
add_authorized_key deploy "$DEPLOY_PUBKEY"

# ============================================================================
# 5. Per-repo GitHub deploy key
# ============================================================================

log_step "[5/17] GitHub deploy key for warp"

DEPLOY_HOME=$(getent passwd deploy | cut -d: -f6)
WARP_KEY="${DEPLOY_HOME}/.ssh/warp_deploy"

if [ ! -f "$WARP_KEY" ]; then
    log_info "Generating $WARP_KEY"
    sudo -u deploy ssh-keygen -t ed25519 -f "$WARP_KEY" -N "" \
        -C "deploy@$(hostname)->Nidlo/warp" >/dev/null
else
    log_skip "$WARP_KEY already exists"
fi

# SSH config alias so `git@github-warp:Nidlo/warp.git` resolves to this key
SSH_CONFIG="${DEPLOY_HOME}/.ssh/config"
if ! grep -q "^Host github-warp$" "$SSH_CONFIG" 2>/dev/null; then
    log_info "Adding github-warp alias to $SSH_CONFIG"
    sudo -u deploy tee -a "$SSH_CONFIG" > /dev/null <<EOF

Host github-warp
    HostName github.com
    User git
    IdentityFile $WARP_KEY
    IdentitiesOnly yes
EOF
    chmod 600 "$SSH_CONFIG"
else
    log_skip "github-warp SSH alias already configured"
fi

# Trust github.com so first git operation doesn't fail on host-key prompt
sudo -u deploy bash -c "ssh-keyscan -t ed25519 github.com >> ${DEPLOY_HOME}/.ssh/known_hosts 2>/dev/null"
sudo -u deploy bash -c "sort -u ${DEPLOY_HOME}/.ssh/known_hosts -o ${DEPLOY_HOME}/.ssh/known_hosts" || true

echo
echo "  ${_C_BOLD}${_C_YELLOW}HUMAN STEP${_C_RESET}: register the deploy key on GitHub"
echo "  --------------------------------------------"
echo "  Public key for Nidlo/warp:"
echo
cat "${WARP_KEY}.pub" | sed 's/^/    /'
echo
echo "  → https://github.com/Nidlo/warp/settings/keys/new"
echo "    Title: $(hostname) ($APP_ENV)   |   Read-only"
echo

if [ -z "${UNATTENDED:-}" ]; then
    pause_for_human "Add the key above as a deploy key on Nidlo/warp"
fi

# ============================================================================
# 6. Clone warp
# ============================================================================

log_step "[6/17] Clone warp"

ensure_dir /var/www/nidlo "deploy:deploy" 755

if [ ! -d "$CHECKOUT_DIR/.git" ]; then
    log_info "Cloning Nidlo/warp into $CHECKOUT_DIR"
    sudo -u deploy git clone git@github-warp:Nidlo/warp.git "$CHECKOUT_DIR"
    sudo -u deploy git -C "$CHECKOUT_DIR" checkout "$APP_ENV"
else
    log_skip "$CHECKOUT_DIR already cloned"
    log_info "Refreshing to origin/$APP_ENV"
    sudo -u deploy git -C "$CHECKOUT_DIR" fetch origin
    sudo -u deploy git -C "$CHECKOUT_DIR" reset --hard "origin/$APP_ENV"
fi

# ============================================================================
# 7. Composer install
# ============================================================================

log_step "[7/17] Composer install (--no-scripts to bypass package:discover)"

if [ ! -f "$CHECKOUT_DIR/vendor/autoload.php" ]; then
    sudo -u deploy bash -c "cd $CHECKOUT_DIR && composer install --no-dev --no-scripts --optimize-autoloader --no-interaction"
else
    log_skip "vendor/ already present (re-run composer manually if you need to refresh)"
fi

# ============================================================================
# 8. Postgres role + database
# ============================================================================

log_step "[8/17] Postgres role + database"

systemctl_enable_now postgresql
systemctl_enable_now redis-server

CREDS_FILE=/root/.nidlo-db-creds
if [ ! -f "$CREDS_FILE" ]; then
    log_info "Generating database password (saving to $CREDS_FILE)"
    NIDLO_DB_PASS=$(openssl rand -base64 32 | tr -d '=' | tr '/' '_')
    umask 077
    cat > "$CREDS_FILE" <<EOF
# Generated $(date -u +%Y-%m-%dT%H:%M:%SZ) by bootstrap-warp.sh
NIDLO_DB_USER=nidlo
NIDLO_DB_PASS=$NIDLO_DB_PASS
EOF
else
    log_skip "$CREDS_FILE exists, reusing"
    set -a; source "$CREDS_FILE"; set +a
fi

ensure_postgres_role "nidlo" "$NIDLO_DB_PASS"

if [ "$APP_ENV" = "production" ]; then
    DB_NAME="nidlo"
else
    DB_NAME="nidlo_staging"
fi
ensure_postgres_database "$DB_NAME" "nidlo"

# ============================================================================
# 9. .env file
# ============================================================================

log_step "[9/17] Writing $CHECKOUT_DIR/.env"

ENV_FILE="$CHECKOUT_DIR/.env"
if [ ! -f "$ENV_FILE" ]; then
    log_info "Creating $ENV_FILE with safe defaults"

    REVERB_APP_ID=$(random_app_id)
    REVERB_APP_KEY=$(random_hex 16)
    REVERB_APP_SECRET=$(random_hex 32)

    cat > "$ENV_FILE" <<ENV
APP_NAME=Nidlo
APP_ENV=$APP_ENV
APP_KEY=
APP_DEBUG=$([ "$APP_ENV" = "production" ] && echo false || echo true)
APP_URL=http://$DOMAIN

LOG_CHANNEL=stack
LOG_LEVEL=$([ "$APP_ENV" = "production" ] && echo info || echo debug)

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=$DB_NAME
DB_USERNAME=nidlo
DB_PASSWORD=$NIDLO_DB_PASS

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_DOMAIN=.${DOMAIN#*.}

FRONTEND_URL=
SANCTUM_STATEFUL_DOMAINS=
CORS_ALLOWED_ORIGINS=

BROADCAST_CONNECTION=reverb
REVERB_APP_ID=$REVERB_APP_ID
REVERB_APP_KEY=$REVERB_APP_KEY
REVERB_APP_SECRET=$REVERB_APP_SECRET
REVERB_HOST=$DOMAIN
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=$REVERB_BIND_PORT

MAIL_MAILER=log
MAIL_FROM_ADDRESS=hello@nidlo.app
MAIL_FROM_NAME=Nidlo

# ── Service API keys - fill in via handoff.txt before going live ──
RESEND_API_KEY=
MOOLRE_BASE_URL=https://api.moolre.com
MOOLRE_API_USER=
MOOLRE_PUBLIC_KEY=
MOOLRE_SECRET_KEY=
MOOLRE_ACCOUNT_NUMBER=
MOOLRE_WEBHOOK_SECRET=
PAYSTACK_PUBLIC_KEY=
PAYSTACK_SECRET_KEY=
PAYSTACK_WEBHOOK_SECRET=
PLATFORM_FEE_RATE=10
PLATFORM_FEE_MINIMUM=100
AUTO_PAYOUT_ENABLED=$([ "$APP_ENV" = "production" ] && echo true || echo false)
IMAGEKIT_PUBLIC_KEY=
IMAGEKIT_PRIVATE_KEY=
IMAGEKIT_URL_ENDPOINT=https://ik.imagekit.io/snad
ARKESEL_API_KEY=
ARKESEL_SENDER_ID=
HUBTEL_CLIENT_ID=
HUBTEL_CLIENT_SECRET=
HUBTEL_SENDER_ID=
SENTRY_LARAVEL_DSN=

# ── Fitscan integration - fill in via handoff.txt ──
FITSCAN_URL=https://fitscan.${DOMAIN#*.}
FITSCAN_API_KEY=
FITSCAN_ADMIN_API_KEY=
ENV
    chown deploy:deploy "$ENV_FILE"
    chmod 600 "$ENV_FILE"
else
    log_skip "$ENV_FILE already exists (not overwriting - edit by hand if needed)"
    # Refresh DB password from creds file in case it changed
    setdefault_env "$ENV_FILE" DB_PASSWORD "$NIDLO_DB_PASS"
fi

# ============================================================================
# 10. APP_KEY, package:discover, migrate, cache
# ============================================================================

log_step "[10/17] Laravel key + discovery + migrations + caches"

if grep -q '^APP_KEY=$' "$ENV_FILE"; then
    log_info "Generating APP_KEY"
    sudo -u deploy bash -c "cd $CHECKOUT_DIR && php artisan key:generate --no-interaction --force >/dev/null"
else
    log_skip "APP_KEY already set"
fi

sudo -u deploy bash -c "cd $CHECKOUT_DIR && php artisan package:discover --ansi"
sudo -u deploy bash -c "cd $CHECKOUT_DIR && php artisan migrate --force"
sudo -u deploy bash -c "cd $CHECKOUT_DIR && php artisan config:cache && php artisan route:cache && php artisan view:cache"

# ============================================================================
# 11. (Reverb keys are baked into .env above - nothing to do here)
# ============================================================================

# ============================================================================
# 12. Supervisor for Reverb
# ============================================================================

log_step "[12/17] Supervisor program for Reverb ($SUPERVISOR_PROG)"

SUPERVISOR_CONF="/etc/supervisor/conf.d/${SUPERVISOR_PROG}.conf"
if [ ! -f "$SUPERVISOR_CONF" ]; then
    log_info "Writing $SUPERVISOR_CONF"
    cat > "$SUPERVISOR_CONF" <<CONF
[program:${SUPERVISOR_PROG}]
process_name=%(program_name)s
command=php $CHECKOUT_DIR/artisan reverb:start
directory=$CHECKOUT_DIR
autostart=true
autorestart=true
user=deploy
redirect_stderr=true
stdout_logfile=/var/log/supervisor/${SUPERVISOR_PROG}.log
stopwaitsecs=3600
CONF
    supervisorctl reread >/dev/null
    supervisorctl update >/dev/null
else
    log_skip "$SUPERVISOR_CONF already in place"
    supervisorctl restart "$SUPERVISOR_PROG" >/dev/null || true
fi

# ============================================================================
# 13. Nginx vhost + Reverb WSS snippet
# ============================================================================

log_step "[13/17] Nginx vhost + Reverb WSS proxy snippet"

systemctl_enable_now php8.4-fpm

VHOST_AVAIL="/etc/nginx/sites-available/${SITE_NAME}"
if [ ! -f "$VHOST_AVAIL" ]; then
    log_info "Writing $VHOST_AVAIL"
    cat > "$VHOST_AVAIL" <<NGINX
server {
    listen 80;
    listen [::]:80;
    server_name $DOMAIN;

    root $CHECKOUT_DIR/public;
    index index.php;
    client_max_body_size 50M;
    charset utf-8;

    include snippets/reverb-${APP_ENV}.conf;

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php\$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }

    location ~ /\.(?!well-known).* { deny all; }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_log  /var/log/nginx/${SITE_NAME}_error.log;
    access_log /var/log/nginx/${SITE_NAME}_access.log;
}
NGINX
    ln -sf "$VHOST_AVAIL" "/etc/nginx/sites-enabled/${SITE_NAME}"
    rm -f /etc/nginx/sites-enabled/default
else
    log_skip "$VHOST_AVAIL already in place"
fi

REVERB_SNIPPET="/etc/nginx/snippets/reverb-${APP_ENV}.conf"
if [ ! -f "$REVERB_SNIPPET" ]; then
    log_info "Writing $REVERB_SNIPPET"
    cat > "$REVERB_SNIPPET" <<NGINX
# Reverb WSS proxy - $APP_ENV
location /app/ {
    proxy_pass http://127.0.0.1:$REVERB_BIND_PORT;
    proxy_http_version 1.1;
    proxy_set_header Upgrade \$http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host \$host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto \$scheme;
    proxy_read_timeout 86400;
}
location /apps/ {
    proxy_pass http://127.0.0.1:$REVERB_BIND_PORT;
    proxy_set_header Host \$host;
    proxy_set_header X-Real-IP \$remote_addr;
    proxy_set_header X-Forwarded-For \$proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto \$scheme;
}
NGINX
else
    log_skip "$REVERB_SNIPPET already in place"
fi

# Permissions: nginx (www-data) reads code via deploy group; storage + bootstrap/cache writable by group
usermod -aG deploy www-data
chmod -R g+w "$CHECKOUT_DIR/storage" "$CHECKOUT_DIR/bootstrap/cache"

# /var/www/nidlo must be traversable by www-data - fix the umask 077 trap
chmod 755 /var/www/nidlo

nginx -t
systemctl reload nginx

# ============================================================================
# 14. Sudoers for deploy
# ============================================================================

log_step "[14/17] Sudoers for deploy user (narrow NOPASSWD)"

SUDOERS=/etc/sudoers.d/deploy
if [ ! -f "$SUDOERS" ]; then
    cat > "$SUDOERS" <<SUDO
# Allow the deploy user to manage Nidlo app services without a password.
# Only the units our CI deploys touch.
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload nginx
deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart $SUPERVISOR_PROG
SUDO
    chmod 440 "$SUDOERS"
    visudo -cf "$SUDOERS"
else
    # Make sure our entry is present even if file existed
    if ! grep -q "supervisorctl restart $SUPERVISOR_PROG" "$SUDOERS"; then
        echo "deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart $SUPERVISOR_PROG" >> "$SUDOERS"
        visudo -cf "$SUDOERS"
    else
        log_skip "$SUDOERS already configured"
    fi
fi

# ============================================================================
# 15. Netdata Agent (server X-ray)
# ============================================================================

log_step "[15/17] Netdata Agent (server X-ray)"

if [ "${INSTALL_NETDATA:-no}" != "yes" ]; then
    log_skip "INSTALL_NETDATA=$INSTALL_NETDATA (skipping)"
elif systemctl is-active --quiet netdata 2>/dev/null; then
    log_skip "netdata: already installed + running"
else
    log_info "Installing Netdata (stable channel via kickstart)..."
    # --dont-wait runs non-interactively; --stable-channel pins to releases
    # rather than the rolling 'nightly' build.
    wget -qO /tmp/netdata-kickstart.sh https://my-netdata.io/kickstart.sh
    sh /tmp/netdata-kickstart.sh --dont-wait --non-interactive --stable-channel >/dev/null
    rm -f /tmp/netdata-kickstart.sh
fi

# Bind to localhost - port 19999 must NEVER be reachable from the public
# internet. Access goes through Cloudflare Tunnel (step 16) or SSH tunnel.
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

log_step "[16/17] cloudflared (Cloudflare Tunnel for Netdata)"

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

log_step "[17/17] Vector (Better Stack Logs agent)"

if [ "${INSTALL_LOG_AGENT:-no}" != "yes" ]; then
    log_skip "INSTALL_LOG_AGENT=$INSTALL_LOG_AGENT (skipping)"
elif command -v vector >/dev/null 2>&1; then
    log_skip "vector: already installed ($(vector --version 2>&1 | head -1))"
else
    log_info "Adding Timberio (Vector) apt repo + installing..."
    curl -1sLf 'https://repositories.timber.io/public/vector/setup.deb.sh' | bash >/dev/null
    apt_install_if_missing vector
    # Vector starts on boot but with the stock /etc/vector/vector.toml it
    # ships no data anywhere. Human pastes their Better Stack source token
    # into the config; see handoff. We don't enable + start the unit here
    # because an unconfigured Vector spams its journal log.
    systemctl disable vector 2>/dev/null || true
    log_info "vector installed (stopped). Human step required: paste Better Stack token + config (see handoff)"
fi

# ============================================================================
# 18. Handoff
# ============================================================================

HANDOFF=/root/handoff.txt
log_step "[done] Writing handoff checklist to $HANDOFF"

REVERB_APP_KEY=$(grep ^REVERB_APP_KEY= "$ENV_FILE" | cut -d= -f2)

cat > "$HANDOFF" <<EOF
================================================================================
  warp ($APP_ENV) bootstrap complete on $(hostname) - $(date -u +%Y-%m-%dT%H:%M:%SZ)
================================================================================

The script set up everything that doesn't require human judgment or external
state (DNS, registrations, license-gated downloads). The remaining work is
listed below in the order you should do it.

--------------------------------------------------------------------------------
1. DNS
--------------------------------------------------------------------------------
   Add an A record at your DNS provider:
     $DOMAIN  →  $(curl -s4 -m 5 ifconfig.me 2>/dev/null || echo '<this-server-ipv4>')

   Wait for propagation (check with: dig +short A $DOMAIN)

--------------------------------------------------------------------------------
2. Let's Encrypt TLS cert
--------------------------------------------------------------------------------
   Once DNS resolves, run as root:

     apt-get install -y certbot python3-certbot-nginx
     certbot --nginx -d $DOMAIN \\
       --non-interactive --agree-tos -m $LE_EMAIL --redirect

   Then swap APP_URL from http → https + re-cache:
     sed -i 's|^APP_URL=http://|APP_URL=https://|' $ENV_FILE
     su - deploy -c "cd $CHECKOUT_DIR && php artisan config:cache"

--------------------------------------------------------------------------------
3. Service API keys
--------------------------------------------------------------------------------
   Edit $ENV_FILE and fill in the empty values:

     RESEND_API_KEY=               # https://resend.com/api-keys
     MOOLRE_API_USER=              # https://moolre.com dashboard
     MOOLRE_PUBLIC_KEY=
     MOOLRE_SECRET_KEY=
     MOOLRE_ACCOUNT_NUMBER=
     MOOLRE_WEBHOOK_SECRET=
     PAYSTACK_PUBLIC_KEY=          # https://dashboard.paystack.com
     PAYSTACK_SECRET_KEY=
     PAYSTACK_WEBHOOK_SECRET=
     IMAGEKIT_PUBLIC_KEY=          # https://imagekit.io
     IMAGEKIT_PRIVATE_KEY=
     ARKESEL_API_KEY=              # https://arkesel.com
     ARKESEL_SENDER_ID=
     HUBTEL_CLIENT_ID=
     HUBTEL_CLIENT_SECRET=
     SENTRY_LARAVEL_DSN=

   Then re-cache:
     su - deploy -c "cd $CHECKOUT_DIR && php artisan config:cache"

--------------------------------------------------------------------------------
4. Fitscan integration
--------------------------------------------------------------------------------
   Once the fitscan server is up (run bootstrap-fitscan.sh on it):

     a. SSH to the fitscan box and copy the FITSCAN_ADMIN_API_KEY from
        its /home/fitscan/app/.env

     b. Use that admin key to mint a per-env API key for warp:
          curl -X POST https://<fitscan-host>/api/v1/keys/register \\
            -H "X-Admin-API-Key: <admin-key>" \\
            -F "owner_name=warp-$APP_ENV" \\
            -F "owner_email=$LE_EMAIL" \\
            -F "tier=$([ "$APP_ENV" = "production" ] && echo enterprise || echo pro)"

     c. Patch this server's .env with both values:
          sed -i 's|^FITSCAN_API_KEY=.*|FITSCAN_API_KEY=<minted-key>|' $ENV_FILE
          sed -i 's|^FITSCAN_ADMIN_API_KEY=.*|FITSCAN_ADMIN_API_KEY=<admin-key>|' $ENV_FILE
          su - deploy -c "cd $CHECKOUT_DIR && php artisan config:cache"

--------------------------------------------------------------------------------
5. Frontend (Vercel) - Reverb env vars
--------------------------------------------------------------------------------
   In the Vercel dashboard for weft, add to the $APP_ENV environment:

     NEXT_PUBLIC_REVERB_APP_KEY  = $REVERB_APP_KEY
     NEXT_PUBLIC_REVERB_HOST     = $DOMAIN
     NEXT_PUBLIC_REVERB_PORT     = 443
     NEXT_PUBLIC_REVERB_SCHEME   = https
     NEXT_PUBLIC_API_URL         = https://$DOMAIN/graphql
     NEXT_PUBLIC_APP_URL         = https://${DOMAIN/api./}    # adjust if your frontend host differs

   Then redeploy weft (Vercel rebuilds the bundle to inline NEXT_PUBLIC_* vars).

--------------------------------------------------------------------------------
6. Cloudflare Tunnel - finish setup (skip if INSTALL_CLOUDFLARED=no)
--------------------------------------------------------------------------------
   cloudflared is installed but unconfigured. Do this once per server:

     a. Authenticate (opens browser on your laptop):
          sudo cloudflared tunnel login
        Pick the snadstudio.com (or nidlo.app) zone.

     b. Create the tunnel:
          sudo cloudflared tunnel create nidlo-netdata-$APP_ENV

     c. Route DNS:
          sudo cloudflared tunnel route dns nidlo-netdata-$APP_ENV netdata-$APP_ENV.snadstudio.com

     d. Write /etc/cloudflared/config.yml (replace <tunnel-id>):
          tunnel: nidlo-netdata-$APP_ENV
          credentials-file: /root/.cloudflared/<tunnel-id>.json
          ingress:
            - hostname: netdata-$APP_ENV.snadstudio.com
              service: http://127.0.0.1:19999
            - service: http_status:404

     e. Install + start the service:
          sudo cloudflared service install
          sudo systemctl enable --now cloudflared

     f. In Cloudflare dashboard → Zero Trust → Access → Applications:
        create a self-hosted app for netdata-$APP_ENV.snadstudio.com,
        add a policy "allow email = $LE_EMAIL".

--------------------------------------------------------------------------------
7. Better Stack Logs - finish setup (skip if INSTALL_LOG_AGENT=no)
--------------------------------------------------------------------------------
   Vector is installed but not running (no token configured yet):

     a. Sign up at betterstack.com (free tier: 1 GB/day logs).
     b. Create a Logs source. Copy the install command they show - it
        embeds your source token.
     c. Replace /etc/vector/vector.toml with their generated config.
     d. Append this stanza so Laravel's log file is also shipped:

          [sources.laravel_log]
          type = "file"
          include = ["$CHECKOUT_DIR/storage/logs/laravel.log"]
          read_from = "end"

          [transforms.tag_env]
          type = "remap"
          inputs = ["journald", "laravel_log"]
          source = '.environment = "$APP_ENV"'

     e. Enable + start:
          sudo systemctl enable --now vector
          sudo systemctl status vector | head -10

--------------------------------------------------------------------------------
8. Better Stack Uptime - add HTTP monitors
--------------------------------------------------------------------------------
   In the same Better Stack account → Uptime → New Monitor:

     warp-$APP_ENV       https://$DOMAIN/up                       HTTP 200, 3-min
     reverb-$APP_ENV     wss://$DOMAIN/app/$REVERB_APP_KEY        WebSocket, 5-min

   Alerts: route to Slack #nidlo-incidents + email $LE_EMAIL.
   Threshold: 2 consecutive failures (avoids flapping).

--------------------------------------------------------------------------------
9. Healthchecks.io - scheduler heartbeat (optional)
--------------------------------------------------------------------------------
   Recommended if you have Laravel scheduled tasks:

     a. Sign up at healthchecks.io (free tier: 20 checks).
     b. Create a check "warp-$APP_ENV scheduler". Copy the ping URL.
     c. Add to $ENV_FILE:
          HEALTHCHECKS_PING_URL=https://hc-ping.com/<uuid>
     d. In app/Console/Kernel.php (or routes/console.php), append to each
        scheduled task:
          ->thenPing(env('HEALTHCHECKS_PING_URL'))
          ->thenPingOnFailure(env('HEALTHCHECKS_PING_URL').'/fail');
     e. Re-cache:
          su - deploy -c "cd $CHECKOUT_DIR && php artisan config:cache"

--------------------------------------------------------------------------------
10. Verify end-to-end
--------------------------------------------------------------------------------
   After certs land:

     curl -sI https://$DOMAIN/up                    # expect 200
     curl -sI https://$DOMAIN/graphql               # expect 405 (GET not allowed)
     curl -sv -X GET \\
       -H "Connection: Upgrade" -H "Upgrade: websocket" \\
       -H "Sec-WebSocket-Version: 13" \\
       -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \\
       --max-time 3 \\
       "https://$DOMAIN/app/$REVERB_APP_KEY" 2>&1 | grep "HTTP/1.1 101"

     supervisorctl status $SUPERVISOR_PROG          # expect RUNNING

   Then trigger each alert path once (so you know they actually fire):
     - Break a Better Stack monitor URL briefly → wait → confirm Slack ping
     - SSH in: logger -p user.err "test"             → confirm Vector ships it
     - Pause cron / scheduler                        → confirm Healthchecks pings
     - Throw a test exception in dev                 → confirm Sentry catches it
     - Open https://netdata-$APP_ENV.snadstudio.com  → browser metrics load

--------------------------------------------------------------------------------
Reference
--------------------------------------------------------------------------------
- DB credentials:        cat /root/.nidlo-db-creds
- This .env file:        $ENV_FILE
- Nginx vhost:           $VHOST_AVAIL
- Reverb supervisor:     $SUPERVISOR_CONF
- Sudoers:               $SUDOERS
- Full deploy runbook:   docs/deploy-runbook.md (Phase I covers monitoring)
- Observability ref:     docs/observability.md
- Server split runbook:  docs/server-split-migration.md
- Fitscan setup doc:     fitscan/docs/server-setup.md (in the fitscan repo)
EOF

echo
log_step "Done. See: $HANDOFF"
log_info "Re-run this script anytime - already-done steps will skip."
