# Nidlo deploy runbook

Top-to-bottom recipe for standing up Nidlo's infrastructure on fresh Ubuntu 24.04 servers. Written for someone who already runs Linux servers - pasteable command blocks, one-line rationales, no hand-holding. If a step needs a beginner-friendly explanation, see the commit history of this repo (the conversation that produced this doc walked through every edge case).

**Target topology (3 servers):**

```
                  ┌────────────────────────┐
                  │  Vercel                │
                  │  weft (frontend)       │
                  │  nidlo.app             │
                  │  staging.nidlo.app     │
                  └────────────┬───────────┘
                               │ HTTPS
                  ┌────────────▼───────────┐         ┌──────────────────────┐
                  │  Production server     │ HTTP    │  Fitscan server      │
                  │  api.nidlo.app         │────────▶│  fitscan.nidlo.app   │
                  │  warp (Laravel + Reverb)│        │  fastapi + uvicorn   │
                  │  Postgres + Redis      │         │  Postgres (its own)  │
                  └────────────────────────┘         └──────────────────────┘
                               ▲
                               │ pg_dump / pg_restore (one-time, Phase C)
                               │
                  ┌────────────┴───────────┐
                  │  Staging server        │
                  │  (current Contabo)     │
                  │  api.staging.nidlo.app │
                  │  warp staging          │
                  │  fitscan.staging.nidlo.app │
                  │  + Postgres + Redis    │
                  └────────────────────────┘
```

Three servers, four hostnames, one domain.

> **Single-VPS variant (current production).** The active production VPS runs warp + Fitscan + staging warp + staging Fitscan on **one box** rather than three separate ones. Phases A and B are still the recipe, just executed back-to-back on the same host. When you do this: (a) the swapfile in A.1.5 becomes non-optional (Fitscan's PyTorch processes spike memory hard during scans), (b) Reverb staging binds to `127.0.0.1:6002` instead of `6001` so the two envs don't collide, and (c) every supervisor / nginx / cron config file in `deploy/` has a per-env suffix (`-production` vs `-staging`) for the same reason. The Phase C migration recipe (and the generalized "Migrating to a new VPS" recipe in section 10) still applies when you decide to split off Fitscan or staging onto its own box.
>
> **Conventions in this doc:** placeholders look like `<PROD_HOST>`, `<FITSCAN_HOST>`, `<STAGING_HOST>` (IPv4). Commands run as `root` unless noted; `# (as deploy)` means switch via `su - deploy -c '...'` or `ssh deploy@host`. Anything in `${braces}` is a shell variable you set just above the block.

---

## Table of contents

1. [Prerequisites](#1-prerequisites)
2. [Phase A - Provision the production server](#2-phase-a--provision-the-production-server)
3. [Phase B - Provision the fitscan server](#3-phase-b--provision-the-fitscan-server)
4. [Phase C - Data migration (Contabo → production)](#4-phase-c--data-migration-contabo--production)
5. [Phase D - Re-seed staging on the Contabo box](#5-phase-d--re-seed-staging-on-the-contabo-box)
6. [Phase E - DNS swap to nidlo.app](#6-phase-e--dns-swap-to-nidloapp)
7. [Phase F - Re-issue TLS certs via Let's Encrypt](#7-phase-f--re-issue-tls-certs-via-lets-encrypt)
8. [Phase G - Update GitHub Actions secrets](#8-phase-g--update-github-actions-secrets)
9. [Phase H - First end-to-end deploy + verification](#9-phase-h--first-end-to-end-deploy--verification)
10. [Phase I - Observability + alerting](#10-phase-i--observability--alerting)
11. [Operations](#11-operations)
12. [Pitfalls - rough edges to avoid](#12-pitfalls--rough-edges-to-avoid)
13. [Appendix - templates](#13-appendix--templates)

---

## 1. Prerequisites

Before you start anything below:

- [ ] **Three Ubuntu 24.04 boxes** ordered + reachable via SSH (production / fitscan / staging-is-current-Contabo).
- [ ] **Local SSH keypair** at `~/.ssh/nidlo_deploy` (and `.pub`). If you don't have one: `ssh-keygen -t ed25519 -C "gh-actions-nidlo-deploy" -f ~/.ssh/nidlo_deploy -N ""`. The same key is used to SSH into all three servers - keep one key, use it everywhere; it's how GitHub Actions reaches each box.
- [ ] **DNS provider** (where `nidlo.app` is registered) - you need to add A records and wait for propagation.
- [ ] **gh CLI** installed + authenticated locally (`gh auth status`).
- [ ] **GitHub deploy-keys feature enabled** on the org. Check via `gh api /orgs/Nidlo --jq .deploy_keys_enabled_for_repositories`. If `false`, flip it: `gh api -X PATCH /orgs/Nidlo -F deploy_keys_enabled_for_repositories=true`.
- [ ] **Contabo (staging) box** still running with the current data - Phase C dumps from it.
- [ ] **Vercel project** for weft already configured - domains added in the Vercel dashboard.

Variables you'll need throughout (set in each shell session):

```bash
export PROD_HOST=<new-prod-ipv4>
export FITSCAN_HOST=<new-fitscan-ipv4>
export STAGING_HOST=173.212.231.131    # current Contabo
export DEPLOY_EMAIL=<your-email>        # for Let's Encrypt registration
```

---

## 2. Phase A - Provision the production server

Run **on the new production server** as `root`.

### A.1 - System packages

```bash
set -e

apt-get update
apt-get install -y software-properties-common ca-certificates curl gnupg lsb-release

# PHP 8.4 (noble's default is 8.3)
add-apt-repository -y ppa:ondrej/php

apt-get update
apt-get install -y \
    php8.4-cli php8.4-fpm \
    php8.4-pgsql php8.4-redis php8.4-intl \
    php8.4-mbstring php8.4-xml php8.4-bcmath \
    php8.4-gd php8.4-zip php8.4-curl \
    postgresql-16 postgresql-client-16 \
    redis-server nginx supervisor \
    build-essential pkg-config libpq-dev git jq

curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer
update-alternatives --set php /usr/bin/php8.4

# Sanity
php --version | head -1
psql --version
redis-server --version | head -1
nginx -v 2>&1
composer --version | head -1
```

### A.1.5 - Swap file (OOM guard)

Production runs Postgres, Redis, PHP-FPM, 5+ queue workers, Reverb, and (on the single-VPS variant) Fitscan with its Python + PyTorch process. An AI scan can spike memory 1-3 GB per process. With no swap, a co-incidence of two scans + traffic peak triggers the OOM-killer, which picks a victim arbitrarily (often Postgres). Add a 4 GB swapfile as a safety net; it stays unused under normal load.

```bash
fallocate -l 4G /swapfile
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile

# Persist across reboots
grep -q '/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab

# Swap reluctantly (default 60 is too eager for a DB host)
grep -q '^vm.swappiness' /etc/sysctl.conf || echo 'vm.swappiness=10' >> /etc/sysctl.conf
sysctl -p

# Verify
free -h | grep Swap   # should show 4.0Gi
cat /proc/sys/vm/swappiness   # should print 10
```

### A.2 - UFW (firewall)

If `ufw` is active on the box and default-deny, port 80/443 won't reach Let's Encrypt:

```bash
ufw status verbose      # check
ufw allow 80/tcp
ufw allow 443/tcp
ufw allow 22/tcp        # don't lose your SSH session
ufw reload
```

### A.3 - Create the deploy user

```bash
adduser --disabled-password --gecos "" deploy

mkdir -p /home/deploy/.ssh
# Paste your local nidlo_deploy.pub line here:
echo "<paste-contents-of-local-nidlo_deploy.pub>" >> /home/deploy/.ssh/authorized_keys
chmod 700 /home/deploy/.ssh
chmod 600 /home/deploy/.ssh/authorized_keys
chown -R deploy:deploy /home/deploy/.ssh

# Test from your local machine (NEW terminal):
#   ssh -i ~/.ssh/nidlo_deploy deploy@${PROD_HOST} echo ok
```

### A.4 - PostgreSQL database + role

```bash
systemctl is-active postgresql

# Generate one strong password - saved to a root-only file for later
WARP_DB_PASS=$(openssl rand -base64 32 | tr -d '=' | tr '/' '_')
umask 077
cat > /root/.nidlo-db-creds <<EOF
WARP_DB_USER=nidlo
WARP_DB_PASS=$WARP_DB_PASS
WARP_DB_NAME=nidlo
EOF

sudo -u postgres psql <<EOF
CREATE ROLE nidlo WITH LOGIN PASSWORD '$WARP_DB_PASS' CREATEDB;
CREATE DATABASE nidlo OWNER nidlo;
EOF

# Verify
PGPASSWORD="$WARP_DB_PASS" psql -h 127.0.0.1 -U nidlo -d nidlo -c 'SELECT current_database(), current_user;'
redis-cli ping
```

> Production has **one** DB on this server (no `_staging` here - that lives on the staging box).

### A.5 - Per-repo SSH deploy keys (so deploy user can clone private repos)

GitHub requires unique deploy keys per private repo. We generate one on the server, register the `.pub` as a deploy key on `Nidlo/warp`.

```bash
mkdir -p /var/www/nidlo
chown -R deploy:deploy /var/www/nidlo
chmod 755 /var/www/nidlo            # PITFALL #1 - see Section 11

su - deploy -c '
set -e
mkdir -p ~/.ssh
chmod 700 ~/.ssh
ssh-keygen -t ed25519 -f ~/.ssh/warp_deploy -N "" -C "deploy@prod->Nidlo/warp"

cat > ~/.ssh/config <<SSHCONFIG
Host github-warp
    HostName github.com
    User git
    IdentityFile ~/.ssh/warp_deploy
    IdentitiesOnly yes
SSHCONFIG
chmod 600 ~/.ssh/config
ssh-keyscan -t ed25519 github.com >> ~/.ssh/known_hosts 2>/dev/null
chmod 600 ~/.ssh/known_hosts

cat ~/.ssh/warp_deploy.pub
'
```

Copy the printed pubkey. **From your local machine:**

```bash
cat > /tmp/warp_prod_deploy.pub <<'PUB'
<paste-the-pubkey-line>
PUB
gh repo deploy-key add /tmp/warp_prod_deploy.pub --repo Nidlo/warp --title "Production server"
gh repo deploy-key list --repo Nidlo/warp
rm /tmp/warp_prod_deploy.pub
```

### A.6 - Clone warp + install deps

Back on the production server, as root:

```bash
su - deploy -c '
set -e
git clone git@github-warp:Nidlo/warp.git /var/www/nidlo/warp-production
cd /var/www/nidlo/warp-production
git checkout production

# --no-scripts skips the post-autoload package:discover that needs .env.
# We re-run it explicitly after .env is in place.
composer install --no-dev --no-scripts --optimize-autoloader --no-interaction
'
```

### A.7 - Write production `.env`

```bash
set -a; source /root/.nidlo-db-creds; set +a

cat > /var/www/nidlo/warp-production/.env <<ENV
APP_NAME=Nidlo
APP_ENV=production
APP_KEY=
APP_DEBUG=false
APP_URL=https://api.nidlo.app

LOG_CHANNEL=stack
LOG_LEVEL=info

DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=$WARP_DB_NAME
DB_USERNAME=$WARP_DB_USER
DB_PASSWORD=$WARP_DB_PASS

REDIS_HOST=127.0.0.1
REDIS_PORT=6379
REDIS_PASSWORD=null
CACHE_STORE=redis
QUEUE_CONNECTION=redis
SESSION_DRIVER=redis
# 30-day sliding session window. Re-OTP only after 30 days of total
# inactivity - every authenticated request rolls the TTL forward.
SESSION_LIFETIME=43200
SESSION_EXPIRE_ON_CLOSE=false
SESSION_DOMAIN=.nidlo.app
# Separate cache DB from session DB so `cache:clear` can't log everyone
# out. Default Redis ships with 16 logical DBs.
REDIS_CACHE_DB=1

# SPA uses the Sanctum cookie flow, whose lifetime is governed by
# SESSION_LIFETIME above. SANCTUM_EXPIRATION only matters if a future
# mobile / CLI client mints a Bearer token - null = never expire.
SANCTUM_EXPIRATION=null

FRONTEND_URL=https://nidlo.app
SANCTUM_STATEFUL_DOMAINS=nidlo.app
CORS_ALLOWED_ORIGINS=https://nidlo.app

BROADCAST_CONNECTION=reverb
REVERB_SERVER_HOST=127.0.0.1
REVERB_SERVER_PORT=6001
REVERB_HOST=api.nidlo.app
REVERB_PORT=443
REVERB_SCHEME=https
REVERB_APP_ID=
REVERB_APP_KEY=
REVERB_APP_SECRET=

MAIL_MAILER=log
MAIL_FROM_ADDRESS=hello@nidlo.app
MAIL_FROM_NAME=Nidlo

# Third-party API keys - fill in before going live. See pitfall #4.
MOOLRE_BASE_URL=https://sandbox.moolre.com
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
AUTO_PAYOUT_ENABLED=true
IMAGEKIT_PUBLIC_KEY=
IMAGEKIT_PRIVATE_KEY=
IMAGEKIT_URL_ENDPOINT=https://ik.imagekit.io/snad
ARKESEL_API_KEY=
ARKESEL_SENDER_ID=
HUBTEL_CLIENT_ID=
HUBTEL_CLIENT_SECRET=
SENTRY_LARAVEL_DSN=
RESEND_API_KEY=

# Fitscan service is on its own box - reach it via private network or HTTPS.
# For internal-only, use a private IP. For public, the nidlo.app hostname.
FITSCAN_URL=https://fitscan.nidlo.app
ENV

chown deploy:deploy /var/www/nidlo/warp-production/.env
chmod 600 /var/www/nidlo/warp-production/.env

# Generate APP_KEY + run discovery + migrations + cache
su - deploy -c '
set -e
cd /var/www/nidlo/warp-production
php artisan key:generate --no-interaction --force
# Migrations are run AFTER data restore - see Phase C. Skip here.
php artisan package:discover --ansi
'
```

> **Don't run migrations yet.** Phase C will restore the existing Contabo DB into this fresh `nidlo` database. Running `migrate` first would create empty tables that `pg_restore` then collides with.

### A.7.5 - Env-var checklist (production)

Use this table to verify the `.env` you wrote in A.7 has every key the app reads at runtime. Group A is boot-or-fail; B is feature-or-fail (the app boots, but the feature returns "service not configured" errors); C is hardening / production defaults; D is optional / deferred.

| Key | Group | Production value pattern | Notes |
|---|---|---|---|
| `APP_NAME` | A | `Nidlo` | |
| `APP_ENV` | A | `production` / `staging` | Drives default for `IMAGEKIT_FOLDER_PREFIX`, `SENTRY_ENVIRONMENT` |
| `APP_KEY` | A | `base64:...` (32 bytes) | Generated by `php artisan key:generate` |
| `APP_DEBUG` | A | `false` | NEVER true in production |
| `APP_URL` | A | `https://warp.snadstudio.com` -> `https://api.nidlo.app` | |
| `FRONTEND_URL` | A | `https://nidlo.snadstudio.com` -> `https://nidlo.app` | |
| `DB_CONNECTION` | A | `pgsql` | Laravel defaults to mysql; must override |
| `DB_HOST` `DB_PORT` `DB_DATABASE` `DB_USERNAME` `DB_PASSWORD` | A | Local Postgres | |
| `REDIS_HOST` `REDIS_PORT` | A | `127.0.0.1` `6379` | |
| `REDIS_CLIENT` | A | `predis` | Project standard - pure PHP, no compile |
| `REDIS_PASSWORD` | A | `null` | Only set if redis requires auth |
| `REDIS_DB` `REDIS_CACHE_DB` | A | prod `0` `1`, **staging `2` `3`** | Two-DB split: `cache:clear` shouldn't log everyone out. On a shared single-VPS Redis, staging MUST differ from prod or the two envs corrupt each other's sessions (Filament 403). Group A, not C, on single-VPS deploys. |
| `CACHE_STORE` `CACHE_PREFIX` | C | `redis` `nidlo_` | Prefix isolates this app on shared Redis |
| `QUEUE_CONNECTION` | A | `redis` | |
| `SESSION_DRIVER` | A | `redis` | |
| `SESSION_COOKIE` | C | leave UNSET | Auto-derives to `nidlo-<APP_ENV>-session`. Only set for a bespoke name. The env segment is what keeps the browser from sending one cookie to both staging + prod on the shared `.snadstudio.com` parent domain. |
| `SESSION_DOMAIN` | A | `.snadstudio.com` (-> `.nidlo.app`) | Leading dot allows cross-subdomain cookie |
| `SESSION_LIFETIME` | C | `43200` (30 days) | PWA - re-OTP costs paid SMS, keep long |
| `SESSION_ENCRYPT` `SESSION_SECURE_COOKIE` `SESSION_EXPIRE_ON_CLOSE` `SESSION_PATH` | C | `true` `true` `false` `/` | |
| `SANCTUM_STATEFUL_DOMAINS` | A | `nidlo.snadstudio.com` (-> `nidlo.app`) | Frontend hostname, no scheme |
| `SANCTUM_EXPIRATION` | C | `null` | Cookie auth ignores this; only Bearer tokens use it |
| `BROADCAST_CONNECTION` | A | `reverb` | |
| `REVERB_APP_ID` `REVERB_APP_KEY` `REVERB_APP_SECRET` | A | Random per env, NOT defaults | Generate per A.11 |
| `REVERB_HOST` `REVERB_PORT` `REVERB_SCHEME` | A | `warp.snadstudio.com` `443` `https` | Public-facing values |
| `REVERB_SERVER_HOST` `REVERB_SERVER_PORT` | A | `127.0.0.1` `6001` (staging: `6002`) | Where the daemon binds |
| `MAIL_MAILER` | B | `resend` (not `log`!) | `log` silently logs every transactional email to a file |
| `RESEND_API_KEY` | B | `re_...` | Fill or no email goes out |
| `MAIL_FROM_ADDRESS` `MAIL_FROM_NAME` | B | `hello@nidlo.app` `Nidlo` | Must match a verified Resend sender domain |
| `ARKESEL_API_KEY` `ARKESEL_SENDER_ID` | B | from Arkesel | **Without this, OTP login fails - no one can sign up** |
| `HUBTEL_CLIENT_ID` `HUBTEL_CLIENT_SECRET` `HUBTEL_SENDER_ID` | B | from Hubtel | SMS failover; single-provider risk if empty |
| `MOOLRE_API_USER` `MOOLRE_PUBLIC_KEY` `MOOLRE_SECRET_KEY` `MOOLRE_ACCOUNT_NUMBER` `MOOLRE_WEBHOOK_SECRET` | B | from Moolre | Primary payment gateway |
| `MOOLRE_BASE_URL` | C | `https://api.moolre.com` | |
| `PAYSTACK_PUBLIC_KEY` `PAYSTACK_SECRET_KEY` `PAYSTACK_WEBHOOK_SECRET` | B | from Paystack | Payment fallback |
| `PLATFORM_FEE_RATE` `PLATFORM_FEE_MINIMUM` | C | `10` `100` | Percent x 1, pesewas |
| `AUTO_PAYOUT_ENABLED` | C | `true` (when ready) | Gate for the ProcessInstantPayout listener |
| `IMAGEKIT_PUBLIC_KEY` `IMAGEKIT_PRIVATE_KEY` | B | from ImageKit | **Without this, every upload returns "service not configured"** |
| `IMAGEKIT_URL_ENDPOINT` | A | `https://ik.imagekit.io/snad` | |
| `IMAGEKIT_FOLDER_PREFIX` | C | `nidlo/production` (auto-derived from APP_ENV) | Env-scoping prevents staging cleanups from touching prod assets |
| `GOOGLE_CLIENT_ID` `GOOGLE_CLIENT_SECRET` | B | from Google Cloud Console | OAuth |
| `APPLE_CLIENT_ID` | B | `app.nidlo.<bundle>` | Apple Sign-In |
| `LIGHTHOUSE_DEBUG` | C | `0` | Otherwise GraphQL leaks stack traces to clients |
| `LIGHTHOUSE_SECURITY_DISABLE_INTROSPECTION` | C | `true` | Hide schema from public `/graphql` |
| `LIGHTHOUSE_MAX_QUERY_COMPLEXITY` `LIGHTHOUSE_MAX_QUERY_DEPTH` | C | `300` `10` | DoS guard |
| `FITSCAN_URL` `FITSCAN_API_KEY` `FITSCAN_ADMIN_API_KEY` | A | Phase B output | See A.11 + B.10 |
| `CORS_ALLOWED_ORIGINS` | A | `https://nidlo.snadstudio.com` (-> `https://nidlo.app`) | Comma-separated |
| `CORS_ALLOWED_ORIGINS_PATTERNS` | D | `#^https://nidlo-frontend-[a-z0-9-]+\.vercel\.app$#` | Only if Vercel preview URLs need API access |
| `SENTRY_LARAVEL_DSN` | C | from Sentry | Without it the first incident leaves no audit trail |
| `FIREBASE_CREDENTIALS` `FIREBASE_PROJECT_ID` | D | from Firebase | FCM push - schema-only / beta-deferred today |
| `AWS_*` | D | Backblaze B2 keys | Off-CDN backup storage; planned, not wired |
| `TERMS_VERSION` `PRIVACY_VERSION` | D | Bump when legal text changes | Has defaults in config |

After populating, re-cache and verify the app boots:

```bash
su - deploy -c '
cd /var/www/nidlo/warp-production
php artisan config:cache
php artisan route:cache
php artisan event:cache
'
curl -sf -o /dev/null -w "%{http_code}\n" http://127.0.0.1/  # expect 200 / 302
```

### A.8 - nginx vhost (HTTP first; TLS in Phase F)

```bash
cat > /etc/nginx/sites-available/warp-production <<'NGINX'
server {
    listen 80;
    listen [::]:80;
    server_name api.nidlo.app;

    root /var/www/nidlo/warp-production/public;
    index index.php;
    client_max_body_size 50M;
    charset utf-8;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
    location ~ /\.(?!well-known).* { deny all; }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_log  /var/log/nginx/warp-production_error.log;
    access_log /var/log/nginx/warp-production_access.log;
}
NGINX

ln -sf /etc/nginx/sites-available/warp-production /etc/nginx/sites-enabled/warp-production
rm -f /etc/nginx/sites-enabled/default

usermod -aG deploy www-data
chmod -R g+w /var/www/nidlo/warp-production/storage /var/www/nidlo/warp-production/bootstrap/cache

systemctl enable --now php8.4-fpm
nginx -t && systemctl reload nginx
```

### A.9 - Supervisor for Reverb

```bash
cat > /etc/supervisor/conf.d/nidlo-reverb-production.conf <<'CONF'
[program:nidlo-reverb-production]
process_name=%(program_name)s
command=php /var/www/nidlo/warp-production/artisan reverb:start
directory=/var/www/nidlo/warp-production
autostart=true
autorestart=true
user=deploy
redirect_stderr=true
stdout_logfile=/var/log/supervisor/nidlo-reverb-production.log
stopwaitsecs=3600
CONF

supervisorctl reread
supervisorctl update
supervisorctl status nidlo-reverb-production
```

> **Why we bind to 127.0.0.1:6001 (not 0.0.0.0:8080).** Public traffic enters at 443 on nginx, which proxies the `/app` and `/apps` paths to the loopback Reverb. Exposing Reverb directly to the internet bypasses the firewall rules and TLS termination. Staging mirrors this on `127.0.0.1:6002` so the two envs coexist on one VPS.

### A.9.5 - Supervisor for the queue worker

**Critical.** Without these workers, every dispatched job sits in Redis untouched: payouts queue but never execute, AI scans stay "pending" forever, no emails / push / SMS are sent, account deletion (RTBF) silently fails. `QUEUE_CONNECTION=redis` in the `.env` only routes jobs **to** Redis - something has to **consume** them.

```bash
cat > /etc/supervisor/conf.d/nidlo-queue-production.conf <<'CONF'
[program:nidlo-queue-production]
process_name=%(program_name)s_%(process_num)02d
command=/usr/bin/php /var/www/nidlo/warp-production/artisan queue:work redis --sleep=3 --tries=3 --max-time=3600 --max-jobs=1000 --backoff=10
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
user=deploy
numprocs=5
redirect_stderr=true
stdout_logfile=/var/log/supervisor/nidlo-queue-production.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=5
stopwaitsecs=3600
CONF

supervisorctl reread
supervisorctl update
supervisorctl status | grep nidlo-queue-production
```

Flag rationale (worth understanding because tuning these is a real choice you'll re-make under load):

- `--sleep=3` - poll interval when the queue is empty. Low overhead + fast wake on a new job.
- `--tries=3` - retry a failing job three times before moving it to `failed_jobs`. Anything past three is almost always a real bug, not a transient.
- `--max-time=3600` + `--max-jobs=1000` - the worker exits after 1 hour or 1000 jobs, and supervisor restarts it. Two independent guardrails against PHP memory bloat over long-lived processes.
- `--backoff=10` - 10s between retries. Gives transient Moolre / SMS provider errors room to recover before the next attempt.
- `numprocs=5` - five parallel workers. Beta scale (2-3) works on as few as 2; AI scans are long-running so 5 keeps short jobs from starving behind them. Each worker is a separate PHP process (~50-80 MB) so do the multiplication when sizing the VPS.
- `stopwaitsecs=3600` - supervisor waits up to an hour for an in-flight job to finish on `stop` / `restart`. Critical: a deploy mid-payment-transfer must not kill the worker between "debit buyer" and "credit designer". Matches `--max-time`.

Quick sanity:

```bash
# Are the procs running and the queue draining?
supervisorctl status | grep nidlo-queue-production
redis-cli -n 0 LLEN queues:default     # should be near 0
```

If they're stuck in `STARTING` or flip to `FATAL`, the log is the first thing to check:

```bash
tail -50 /var/log/supervisor/nidlo-queue-production.log
```

The most common cause is a permissions mismatch: the `user=deploy` line must match the actual file owner of `/var/www/nidlo/warp-production/.env` (otherwise the workers can't read the env and immediately die).

> **Deploy semantics.** `make deploy` runs `php artisan queue:restart`, which sets a Redis signal flag. Running workers check the flag between jobs; when they see it, they exit cleanly. Supervisor's `autorestart=true` brings them back, now running the new code. You do **not** need to `supervisorctl restart` the queue program on deploy. (Reverb is different - its WebSocket process holds long-lived connections, so the Makefile restarts it explicitly.)

### A.10 - Narrow sudoers for the deploy user

```bash
cat > /etc/sudoers.d/deploy <<'SUDO'
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload nginx
deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart nidlo-reverb-production
deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart nidlo-queue-production:*
SUDO
chmod 440 /etc/sudoers.d/deploy
visudo -cf /etc/sudoers.d/deploy

# Practical test
su - deploy -c 'sudo -n /usr/bin/systemctl reload nginx && echo OK'
```

> **Pitfall #9:** use the full path `/usr/bin/systemctl`. `/bin/systemctl` looks correct but sudoers does literal matching - these are NOT interchangeable even though `/bin` is a symlink to `/usr/bin`.

### A.11 - Generate Reverb keys + patch `.env`

Reverb authenticates WebSocket handshakes against three values: `APP_ID`, `APP_KEY`, `APP_SECRET`. Without them set, every browser WSS connect attempt is rejected and chat / order-status / payment-status broadcasts go nowhere.

```bash
# Generate one set of keys (cryptographically random)
echo "REVERB_APP_ID=$(od -An -N4 -tu4 < /dev/urandom | tr -d ' ' | cut -c1-8)"
echo "REVERB_APP_KEY=$(openssl rand -hex 16)"
echo "REVERB_APP_SECRET=$(openssl rand -hex 32)"
```

Patch warp's `.env` with the three values, plus the **public-facing** Reverb host / port / scheme (these are what the frontend sees - not the internal bind address):

```bash
# Replace <ID> / <KEY> / <SECRET> with the values you just generated.
# Replace <DOMAIN> with the public hostname for this env (api.nidlo.app
# for production, api.staging.nidlo.app for staging).
sed -i 's|^REVERB_APP_ID=.*|REVERB_APP_ID=<ID>|'         /var/www/nidlo/warp-production/.env
sed -i 's|^REVERB_APP_KEY=.*|REVERB_APP_KEY=<KEY>|'      /var/www/nidlo/warp-production/.env
sed -i 's|^REVERB_APP_SECRET=.*|REVERB_APP_SECRET=<SECRET>|' /var/www/nidlo/warp-production/.env
sed -i 's|^REVERB_HOST=.*|REVERB_HOST=<DOMAIN>|'         /var/www/nidlo/warp-production/.env
sed -i 's|^REVERB_PORT=.*|REVERB_PORT=443|'              /var/www/nidlo/warp-production/.env
sed -i 's|^REVERB_SCHEME=.*|REVERB_SCHEME=https|'        /var/www/nidlo/warp-production/.env

# Re-cache + restart Reverb so it picks up the new keys
su - deploy -c 'cd /var/www/nidlo/warp-production && php artisan config:cache'
supervisorctl restart nidlo-reverb-production
```

> **Three pairs that confuse people.** `REVERB_HOST/PORT/SCHEME` are frontend-visible (port 443, public hostname). `REVERB_SERVER_HOST/PORT` are where Reverb itself binds (`127.0.0.1:6001` - nginx proxies to it). `REVERB_APP_KEY` is public (frontend sends it in the WSS handshake); `REVERB_APP_SECRET` is server-only and must never appear in any Vercel env or browser bundle. See pitfall #5.

### A.12 - Add WSS proxy in nginx

Browsers can't talk to internal `127.0.0.1:6001` directly - they connect over TLS to `wss://<DOMAIN>/app/<KEY>`, and nginx upgrades + proxies the connection through to Reverb. Two location blocks per env: `/app/` for the WebSocket itself, `/apps/` for warp's "trigger broadcast" HTTP calls.

```bash
# Per-env snippet - change the upstream port for staging (6002 instead of 6001)
cat > /etc/nginx/snippets/reverb-production.conf <<'NGINX'
location /app/ {
    proxy_pass http://127.0.0.1:6001;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 86400;
}
location /apps/ {
    proxy_pass http://127.0.0.1:6001;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
}
NGINX

# Insert the include into the vhost (idempotent: grep-guarded)
grep -q 'snippets/reverb-production.conf' /etc/nginx/sites-available/warp-production \
  || sed -i '/^    location \/ {/i \    include snippets/reverb-production.conf;\n' /etc/nginx/sites-available/warp-production

nginx -t && systemctl reload nginx
```

### A.13 - Verify the WSS handshake

```bash
APP_KEY="<the-REVERB_APP_KEY-you-set>"
curl -sv -X GET \
  -H "Connection: Upgrade" \
  -H "Upgrade: websocket" \
  -H "Sec-WebSocket-Version: 13" \
  -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
  --max-time 3 \
  "https://<DOMAIN>/app/${APP_KEY}" 2>&1 | grep -E '^< HTTP'
```

Expect `< HTTP/1.1 101 Switching Protocols`. Any other response (especially 404, 502, 405) means either the snippet didn't include, Reverb isn't running, or the key in the URL doesn't match what's in the .env.

---

## 3. Phase B - Provision the fitscan server

Run **on the new fitscan server** as `root`. This is leaner than Phase A - Python only, no PHP, no nginx (fitscan is reached via warp).

> **Fitscan-specific deep-dive lives in [`Nidlo/fitscan/docs/server-setup.md`](https://github.com/Nidlo/fitscan/blob/development/docs/server-setup.md).** That doc covers every fitscan env var (what it does + when to set), the full SMPL + HMR2 model download walkthrough (license-gated, ~700 MB total), the Anthropic API key wiring, and the end-to-end "fully working" audit checklist. Use this Phase B for OS + service plumbing, then jump to the fitscan doc for ML-asset + feature-flag flipping.

### B.1 - System packages

```bash
set -e

apt-get update
apt-get install -y software-properties-common ca-certificates curl gnupg

# Python 3.11 (noble's default is 3.12; fitscan pins 3.11)
add-apt-repository -y ppa:deadsnakes/ppa

apt-get update
apt-get install -y \
    python3.11 python3.11-venv python3.11-dev \
    postgresql-16 postgresql-client-16 \
    redis-server \
    build-essential pkg-config libpq-dev git

python3.11 --version
psql --version
redis-server --version | head -1
```

### B.2 - UFW

If fitscan is **internal only** (reverse-proxied through warp), DON'T allow 80/443 from the world; only allow SSH + maybe a private port from the production server's IP.

If fitscan is **public** at `fitscan.nidlo.app` (you'll terminate TLS here via nginx), allow 80/443 as in Phase A.

```bash
ufw allow 22/tcp
# Public mode:
ufw allow 80/tcp
ufw allow 443/tcp
# OR Internal-only mode (replace with your prod server's IP):
# ufw allow from <PROD_HOST> to any port 8000 proto tcp
ufw reload
```

### B.3 - Deploy user + SSH key (same pattern as A.3 + A.5)

```bash
adduser --disabled-password --gecos "" deploy
mkdir -p /home/deploy/.ssh
echo "<paste-contents-of-local-nidlo_deploy.pub>" >> /home/deploy/.ssh/authorized_keys
chmod 700 /home/deploy/.ssh
chmod 600 /home/deploy/.ssh/authorized_keys
chown -R deploy:deploy /home/deploy/.ssh

mkdir -p /home/fitscan
chown -R deploy:deploy /home/fitscan
chmod 755 /home/fitscan

su - deploy -c '
set -e
mkdir -p ~/.ssh && chmod 700 ~/.ssh
ssh-keygen -t ed25519 -f ~/.ssh/fitscan_deploy -N "" -C "deploy@fitscan->Nidlo/fitscan"

cat > ~/.ssh/config <<SSHCONFIG
Host github-fitscan
    HostName github.com
    User git
    IdentityFile ~/.ssh/fitscan_deploy
    IdentitiesOnly yes
SSHCONFIG
chmod 600 ~/.ssh/config
ssh-keyscan -t ed25519 github.com >> ~/.ssh/known_hosts 2>/dev/null
chmod 600 ~/.ssh/known_hosts

cat ~/.ssh/fitscan_deploy.pub
'
```

**Locally:**

```bash
cat > /tmp/fitscan_prod_deploy.pub <<'PUB'
<paste-the-pubkey-line>
PUB
gh repo deploy-key add /tmp/fitscan_prod_deploy.pub --repo Nidlo/fitscan --title "Production server"
rm /tmp/fitscan_prod_deploy.pub
```

### B.4 - PostgreSQL DB + role

```bash
FITSCAN_DB_PASS=$(openssl rand -base64 32 | tr -d '=' | tr '/' '_')
umask 077
cat > /root/.fitscan-db-creds <<EOF
FITSCAN_DB_USER=fitscan
FITSCAN_DB_PASS=$FITSCAN_DB_PASS
FITSCAN_DB_NAME=fitscan
EOF

sudo -u postgres psql <<EOF
CREATE ROLE fitscan WITH LOGIN PASSWORD '$FITSCAN_DB_PASS' CREATEDB;
CREATE DATABASE fitscan OWNER fitscan;
EOF
```

### B.5 - Clone + install

```bash
su - deploy -c '
set -e
git clone git@github-fitscan:Nidlo/fitscan.git /home/fitscan/app
cd /home/fitscan/app
git checkout production

python3.11 -m venv venv
venv/bin/pip install --upgrade pip --quiet
venv/bin/pip install -e . psycopg2-binary pgvector alembic --quiet
'
```

> The `pip install` is the slow step - PyTorch + MediaPipe + OpenCV total ~3GB of wheels. Allow 10-15 min on first run. If it fails on disk space, `df -h` to verify ≥20GB free.

### B.6 - `.env` + alembic baseline

```bash
set -a; source /root/.fitscan-db-creds; set +a

cat > /home/fitscan/app/.env <<ENV
APP_ENV=production
LOG_LEVEL=INFO
API_PORT=8000

DATABASE_URL=postgresql://$FITSCAN_DB_USER:$FITSCAN_DB_PASS@127.0.0.1:5432/$FITSCAN_DB_NAME

STORAGE_BACKEND=local
CELERY_BROKER_URL=redis://127.0.0.1:6379/0

ANTHROPIC_API_KEY=
ENABLE_CLAUDE_VALIDATION=false
ENABLE_SMPL_FITTING=false
ENABLE_AVATAR_GENERATION=false
CONFIDENCE_THRESHOLD=0.65
MAX_IMAGE_SIZE_MB=10

CORS_ALLOWED_ORIGINS=https://nidlo.app,https://staging.nidlo.app
ENV
chown deploy:deploy /home/fitscan/app/.env
chmod 600 /home/fitscan/app/.env

# Tables get created either by alembic upgrade OR by Base.metadata.create_all
# on first service startup. We let alembic do it cleanly:
su - deploy -c 'cd /home/fitscan/app && venv/bin/alembic upgrade head'
```

### B.7 - systemd unit

```bash
cat > /etc/systemd/system/fitscan.service <<'UNIT'
[Unit]
Description=Nidlo Fitscan AI body measurement service
After=network.target postgresql.service redis-server.service
Wants=network-online.target

[Service]
Type=simple
User=deploy
Group=deploy
WorkingDirectory=/home/fitscan/app
EnvironmentFile=/home/fitscan/app/.env
ExecStart=/home/fitscan/app/venv/bin/uvicorn fitscan.api.main:app --host 127.0.0.1 --port 8000 --workers 1
Restart=on-failure
RestartSec=5s
StandardOutput=journal
StandardError=journal
SyslogIdentifier=fitscan
NoNewPrivileges=true
PrivateTmp=true

[Install]
WantedBy=multi-user.target
UNIT

systemctl daemon-reload
systemctl enable --now fitscan
sleep 25     # PyTorch + MediaPipe cold-start
systemctl status fitscan --no-pager | head -10
curl -sI http://127.0.0.1:8000/api/v1/health
```

### B.8 - Optional: public-facing fitscan via nginx + TLS

If fitscan needs a public domain (frontend uploads photos directly), install nginx + a vhost that proxies to `127.0.0.1:8000`:

```bash
apt-get install -y nginx certbot python3-certbot-nginx

cat > /etc/nginx/sites-available/fitscan <<'NGINX'
server {
    listen 80;
    listen [::]:80;
    server_name fitscan.nidlo.app;
    client_max_body_size 50M;

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
    }
}
NGINX
ln -sf /etc/nginx/sites-available/fitscan /etc/nginx/sites-enabled/fitscan
nginx -t && systemctl reload nginx
# Certs handled in Phase F.
```

### B.9 - Sudoers

```bash
cat > /etc/sudoers.d/deploy <<'SUDO'
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart fitscan
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload fitscan
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload nginx
SUDO
chmod 440 /etc/sudoers.d/deploy
visudo -cf /etc/sudoers.d/deploy
```

### B.10 - Enable API-key auth + mint per-env keys

Fitscan gates real measurement endpoints behind an `X-API-Key` header (per `FS-NIDLO-AUTH-03`). Admin operations - including minting new keys - are gated by a separate `X-Admin-API-Key`. In dev / CI we disable it with `FITSCAN_REQUIRE_API_KEY=false`; **in production it must be on**.

```bash
# 1. Generate ONE strong admin secret. Save it locally; it's used in 3 places:
#    - fitscan's .env (this box)        - to validate X-Admin-API-Key
#    - warp-staging's .env              - for admin operations from warp
#    - warp-production's .env           - same
ADMIN_KEY="fsk_admin_$(openssl rand -hex 32)"
echo "ADMIN KEY (save now - won't be shown again): $ADMIN_KEY"

# 2. Patch fitscan's .env to enable auth + bind the admin key
sed -i 's|^FITSCAN_REQUIRE_API_KEY=.*|FITSCAN_REQUIRE_API_KEY=true|' /home/fitscan/app/.env \
  || echo "FITSCAN_REQUIRE_API_KEY=true" >> /home/fitscan/app/.env
sed -i "s|^FITSCAN_ADMIN_API_KEY=.*|FITSCAN_ADMIN_API_KEY=${ADMIN_KEY}|" /home/fitscan/app/.env \
  || echo "FITSCAN_ADMIN_API_KEY=${ADMIN_KEY}" >> /home/fitscan/app/.env

# 3. Restart fitscan so it picks up the new env
sudo -n /usr/bin/systemctl restart fitscan
sleep 25

# 4. Mint a key per warp environment. The admin key authenticates the call.
#    Save the returned `api_key` strings - they're not shown again.
echo "=== STAGING KEY ==="
curl -sX POST http://127.0.0.1:8000/api/v1/keys/register \
  -H "X-Admin-API-Key: ${ADMIN_KEY}" \
  -F "owner_name=warp-staging" \
  -F "owner_email=ops@nidlo.app" \
  -F "tier=pro"
echo

echo "=== PRODUCTION KEY ==="
curl -sX POST http://127.0.0.1:8000/api/v1/keys/register \
  -H "X-Admin-API-Key: ${ADMIN_KEY}" \
  -F "owner_name=warp-production" \
  -F "owner_email=ops@nidlo.app" \
  -F "tier=enterprise"
echo
```

Each `POST /keys/register` returns:

```json
{ "api_key": "fsk_<48-hex>", "tier": "pro", "monthly_limit": 1000,
  "note": "Store this key securely. It will not be shown again." }
```

Available tiers and quotas come from `fitscan/config.py`'s `Settings` (`free_tier_monthly_limit`, `pro_tier_monthly_limit`, `enterprise_tier_monthly_limit`). Override via env if you need bigger ceilings.

### B.11 - Wire the keys into warp's `.env`

Warp reads two env vars per [`config/services.php`](../config/services.php) - `FITSCAN_API_KEY` (the regular customer key, sent as `X-API-Key`) and `FITSCAN_ADMIN_API_KEY` (the shared admin secret).

```bash
ADMIN_KEY="<the-admin-key-from-step-B.10.1>"
STAGING_KEY="<the-api_key-from-the-staging-mint>"
PROD_KEY="<the-api_key-from-the-production-mint>"

set_env_key() {
  local file="$1" key="$2" value="$3"
  if grep -q "^${key}=" "$file"; then
    sed -i "s|^${key}=.*|${key}=${value}|" "$file"
  else
    echo "${key}=${value}" >> "$file"
  fi
}

# Staging
set_env_key /var/www/nidlo/warp-staging/.env  FITSCAN_API_KEY        "$STAGING_KEY"
set_env_key /var/www/nidlo/warp-staging/.env  FITSCAN_ADMIN_API_KEY  "$ADMIN_KEY"

# Production
set_env_key /var/www/nidlo/warp-production/.env  FITSCAN_API_KEY        "$PROD_KEY"
set_env_key /var/www/nidlo/warp-production/.env  FITSCAN_ADMIN_API_KEY  "$ADMIN_KEY"

# Re-cache so Laravel picks up the new env values
su - deploy -c '
set -e
cd /var/www/nidlo/warp-staging   && php artisan config:cache
cd /var/www/nidlo/warp-production && php artisan config:cache
'
```

### B.12 - Verify the auth gate enforces

```bash
echo "no-key  → $(curl -sX POST http://127.0.0.1:8000/api/v1/measure -o /dev/null -w '%{http_code}')"
echo "bad-key → $(curl -sX POST http://127.0.0.1:8000/api/v1/measure -H 'X-API-Key: fsk_garbage' -o /dev/null -w '%{http_code}')"
echo "stg-key → $(curl -sX POST http://127.0.0.1:8000/api/v1/measure -H "X-API-Key: $STAGING_KEY" -o /dev/null -w '%{http_code}')"
echo "prd-key → $(curl -sX POST http://127.0.0.1:8000/api/v1/measure -H "X-API-Key: $PROD_KEY" -o /dev/null -w '%{http_code}')"
```

Expected:

```text
no-key  → 401
bad-key → 401
stg-key → 422
prd-key → 422
```

The `422` is fitscan saying "auth passed; you forgot to attach an image". Anything else (especially `200`) means auth isn't gating - investigate.

> **Notes on key handling**
>
> - **Raw keys are shown once.** Fitscan stores only the SHA-256 hash. Lost a key? Mint a new one rather than recovering.
> - **Revocation:** `psql -d fitscan -c "UPDATE api_keys SET is_active=false WHERE owner_name='<name>';"` or use the admin endpoint in `fitscan/api/admin_routes.py`.
> - **Rotation:** mint a new key, swap warp's `.env`, `php artisan config:cache`, then deactivate the old key. The admin key itself rotates the same way - pick a new one, update fitscan + both warp envs, restart fitscan, re-cache warp.
> - **Per-server admin key.** When fitscan splits to its own server (Phase B for a fresh box), generate a fresh `FITSCAN_ADMIN_API_KEY` for the new server. Only the production warp env needs to know that new admin key; staging keeps using the Contabo admin key.

---

## 4. Phase C - Data migration (Contabo → production)

Move warp's existing data from the current Contabo box to the new production server.

### C.1 - Dump on Contabo

**On `${STAGING_HOST}` (Contabo) as root:**

```bash
TODAY=$(date -u +%Y%m%d-%H%M%S)
mkdir -p /root/backups

# Snapshot the production data. -Fc = custom format (compressed, restorable with pg_restore)
sudo -u postgres pg_dump -Fc -d nidlo > /root/backups/nidlo-prod-${TODAY}.dump

# Sanity
ls -la /root/backups/nidlo-prod-${TODAY}.dump
sudo -u postgres psql -d nidlo -c "SELECT count(*) FROM users;" 2>/dev/null || true
```

Copy the dump to the production server:

```bash
scp -i ~/.ssh/nidlo_deploy /root/backups/nidlo-prod-${TODAY}.dump root@${PROD_HOST}:/root/
```

> The `scp` is from your local laptop bouncing - or `rsync` directly between the boxes if they have SSH between them.

### C.2 - Restore on production

**On `${PROD_HOST}` as root:**

```bash
# Stop warp from hitting the DB during restore (no service is bound yet
# since this is a fresh server, but defensive):
systemctl stop php8.4-fpm nginx 2>/dev/null || true
supervisorctl stop nidlo-reverb-production 2>/dev/null || true

# Drop + recreate to ensure restore is clean
sudo -u postgres dropdb --if-exists nidlo
sudo -u postgres createdb -O nidlo nidlo

# Restore (use the actual filename you scp'd over)
DUMP_FILE=$(ls -t /root/nidlo-prod-*.dump | head -1)
sudo -u postgres pg_restore -d nidlo --no-owner --role=nidlo "$DUMP_FILE"

# Verify row counts match what was on Contabo
sudo -u postgres psql -d nidlo -c "SELECT count(*) FROM users;"
sudo -u postgres psql -d nidlo -c "SELECT count(*) FROM orders;"

# Run any new migrations that haven't been applied yet
su - deploy -c '
set -e
cd /var/www/nidlo/warp-production
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
'

# Bring services back
systemctl start php8.4-fpm nginx
supervisorctl start nidlo-reverb-production
```

### C.3 - Verify

```bash
curl -sI http://api.nidlo.app/up
# Expect HTTP 200 (or 302 to login route, depending on app)
```

> **Pitfall #5** - if you've already started warp on the new server before restoring, `Base.metadata.create_all` / Eloquent migrations may have created empty tables. `pg_restore` will hit `relation "X" already exists` errors. Drop the DB and recreate before restoring (the C.2 block above does this).

---

## 5. Phase D - Re-seed staging on the Contabo box

Now that production data is safely on the new server, blow away the Contabo DB and recreate it as `nidlo_staging` from scratch.

**On `${STAGING_HOST}` as root:**

```bash
# Optional: take one more belt-and-suspenders snapshot before destruction
TODAY=$(date -u +%Y%m%d-%H%M%S)
sudo -u postgres pg_dump -Fc -d nidlo > /root/backups/nidlo-last-on-contabo-${TODAY}.dump

# Drop the old production DB on staging, create the staging DB
sudo -u postgres psql <<EOF
DROP DATABASE IF EXISTS nidlo;
DROP DATABASE IF EXISTS nidlo_staging;
CREATE DATABASE nidlo_staging OWNER nidlo;
EOF

# Update the staging checkout's .env to point at the staging DB name
sed -i 's|^DB_DATABASE=.*|DB_DATABASE=nidlo_staging|' /var/www/nidlo/warp-staging/.env
sed -i 's|^APP_URL=.*|APP_URL=https://api.staging.nidlo.app|' /var/www/nidlo/warp-staging/.env
sed -i 's|^APP_ENV=.*|APP_ENV=staging|' /var/www/nidlo/warp-staging/.env

# Run migrations + seed fresh
su - deploy -c '
set -e
cd /var/www/nidlo/warp-staging
php artisan migrate --force
php artisan db:seed --force
php artisan config:cache && php artisan route:cache
'

# Restart services on staging too - make sure they pick up the new DB name
supervisorctl restart nidlo-reverb-staging
sudo systemctl reload php8.4-fpm
```

> If fitscan is staying single-box (i.e. you DON'T provision a separate fitscan-staging), the existing fitscan on Contabo can keep running - just update its `.env` to `APP_ENV=staging` and re-stamp alembic if you wiped its DB.

---

## 6. Phase E - DNS swap to nidlo.app

DNS-side changes at your registrar / DNS provider:

| Record | Type | Value | Purpose |
|---|---|---|---|
| `nidlo.app` | CNAME (or A/ALIAS) | `cname.vercel-dns.com` | weft production (Vercel) |
| `staging.nidlo.app` | CNAME | `cname.vercel-dns.com` | weft staging (Vercel) |
| `api.nidlo.app` | A | `${PROD_HOST}` | warp production |
| `api.staging.nidlo.app` | A | `${STAGING_HOST}` | warp staging |
| `fitscan.nidlo.app` | A | `${FITSCAN_HOST}` | fitscan production (only if public) |
| `fitscan.staging.nidlo.app` | A | `${STAGING_HOST}` | fitscan staging (only if public) |

**Wait for propagation** - check before issuing certs:

```bash
dig +short A api.nidlo.app
dig +short A api.staging.nidlo.app
dig +short A fitscan.nidlo.app   # if applicable
```

Each should return the right IP. Vercel will tell you the exact CNAME target in its dashboard - use that, not `cname.vercel-dns.com` if it differs.

> **Pitfall #7:** `curl ifconfig.me` may return your IPv6 address on Contabo - don't use that for `APP_URL` or you'll generate a malformed URL that Symfony rejects (`http://2a02:c207:...` is invalid; IPv6 in URLs needs `[brackets]`). Always use the IPv4.

---

## 7. Phase F - Re-issue TLS certs via Let's Encrypt

Once DNS points at the right boxes, install certbot + issue certs.

### Production server (`${PROD_HOST}`)

```bash
apt-get install -y certbot python3-certbot-nginx

certbot --nginx \
  -d api.nidlo.app \
  --non-interactive --agree-tos \
  -m ${DEPLOY_EMAIL} \
  --redirect

# Swap APP_URL from http → https and re-cache
sed -i 's|^APP_URL=http://|APP_URL=https://|' /var/www/nidlo/warp-production/.env
su - deploy -c 'cd /var/www/nidlo/warp-production && php artisan config:cache'

curl -sI https://api.nidlo.app/up    # expect 200
```

### Fitscan server (`${FITSCAN_HOST}`) - only if public

```bash
certbot --nginx \
  -d fitscan.nidlo.app \
  --non-interactive --agree-tos \
  -m ${DEPLOY_EMAIL} \
  --redirect

curl -sI https://fitscan.nidlo.app/api/v1/health    # expect 200
```

### Staging server (`${STAGING_HOST}`)

```bash
certbot --nginx \
  -d api.staging.nidlo.app \
  --non-interactive --agree-tos \
  -m ${DEPLOY_EMAIL} \
  --redirect

# If fitscan-staging is public:
certbot --nginx \
  -d fitscan.staging.nidlo.app \
  --non-interactive --agree-tos \
  -m ${DEPLOY_EMAIL} \
  --redirect

# Update staging .env
sed -i 's|^APP_URL=.*|APP_URL=https://api.staging.nidlo.app|' /var/www/nidlo/warp-staging/.env
su - deploy -c 'cd /var/www/nidlo/warp-staging && php artisan config:cache'
```

> **Pitfall #6:** if certbot times out with `Timeout during connect (likely firewall problem)`, your UFW is blocking 80. `ufw allow 80/tcp && ufw reload`. Contabo's panel-level firewall may also need 80/443 opened separately.

---

## 8. Phase G - Update GitHub Actions secrets

Now that production lives on `${PROD_HOST}` and fitscan on `${FITSCAN_HOST}`, swap the existing secrets to the new IPs.

**On your local machine:**

```bash
# === Nidlo/warp ===
gh secret set PRODUCTION_HOST  --repo Nidlo/warp -b "${PROD_HOST}"
gh secret set PRODUCTION_USER  --repo Nidlo/warp -b "deploy"
gh secret set PRODUCTION_BACKEND_PATH --repo Nidlo/warp -b "/var/www/nidlo/warp-production"
gh secret set PRODUCTION_SSH_KEY --repo Nidlo/warp --body-file ~/.ssh/nidlo_deploy

# STAGING_* still points at Contabo:
gh secret set STAGING_HOST     --repo Nidlo/warp -b "${STAGING_HOST}"
gh secret set STAGING_USER     --repo Nidlo/warp -b "deploy"
gh secret set STAGING_BACKEND_PATH --repo Nidlo/warp -b "/var/www/nidlo/warp-staging"
gh secret set STAGING_SSH_KEY  --repo Nidlo/warp --body-file ~/.ssh/nidlo_deploy

# === Nidlo/fitscan ===
# fitscan-ci.yml uses a single set of secrets (no staging/prod split today).
# Point them at the new fitscan-prod box. Add staging later if you split fitscan envs.
gh secret set DEPLOY_HOST    --repo Nidlo/fitscan -b "${FITSCAN_HOST}"
gh secret set DEPLOY_USER    --repo Nidlo/fitscan -b "deploy"
gh secret set DEPLOY_SSH_KEY --repo Nidlo/fitscan --body-file ~/.ssh/nidlo_deploy

gh secret list --repo Nidlo/warp
gh secret list --repo Nidlo/fitscan
```

> If you want a true staging fitscan with its own server, add a second SSH key + a STAGING_*-prefixed set of secrets, then fork the fitscan-ci.yml deploy job into staging + production blocks (mirror the warp pattern).

---

## 9. Phase H - First end-to-end deploy + verification

Trigger a deploy on each environment to confirm everything's wired.

### H.1 - warp production

```bash
# Make any small commit on dev-snad (or use an existing one), PR through:
#   dev-snad → development → staging → production
# The push to production triggers deploy.yml.

# Watch the run
gh run list --repo Nidlo/warp --workflow=deploy.yml --branch=production --limit 1
LATEST=$(gh run list --repo Nidlo/warp --workflow=deploy.yml --branch=production --limit 1 --json databaseId --jq '.[0].databaseId')
gh run watch $LATEST --repo Nidlo/warp
```

### H.2 - fitscan production

```bash
# Same PR chain on Nidlo/fitscan triggers fitscan-ci.yml's deploy job
LATEST=$(gh run list --repo Nidlo/fitscan --workflow=fitscan-ci.yml --branch=production --limit 1 --json databaseId --jq '.[0].databaseId')
gh run watch $LATEST --repo Nidlo/fitscan
```

### H.3 - Verification matrix

Run from your local machine - every row should pass:

```bash
# warp production
curl -sI https://api.nidlo.app/up                          # expect 200 + JSON body
curl -s  https://api.nidlo.app/up                          # {"status":"ok"} or similar

# warp staging
curl -sI https://api.staging.nidlo.app/up                  # expect 200

# fitscan production (or staging.fitscan.nidlo.app)
curl -sI https://fitscan.nidlo.app/api/v1/health           # expect 200 + JSON

# Frontend
curl -sI https://nidlo.app/                                # Vercel
curl -sI https://staging.nidlo.app/                        # Vercel preview
```

On any server, also verify:

```bash
systemctl status php8.4-fpm nginx postgresql redis-server fitscan --no-pager
supervisorctl status
```

### H.4 - Sentry wiring (BE-NIDLO-LAUNCH-01 / FS-NIDLO-OPS-01)

Both services ship a one-shot probe that fires a tagged event when
`SENTRY_DSN` is set, or exits 0 with a friendly skip message when it
isn't. Safe to re-run anywhere. Confirm the event lands at
`https://sentry.io/issues/?query=is:unresolved` within ~30s.

```bash
# warp
ssh deploy@<PROD_HOST> "cd /var/www/nidlo/warp-production && php artisan sentry:smoke-test"

# fitscan
ssh fitscan@<FITSCAN_HOST> "cd /home/fitscan/app && make sentry-smoke"
```

### H.5 - Deep-link sanity (BE-NIDLO-NOTIF + FE-NIDLO-AUTH)

Verifies the `FRONTEND_URL` env var on warp resolves to an absolute,
production-host URL - without it, SMS/email links arrive as bare
`/orders/...` paths that mail clients won't open.

```bash
ssh deploy@<PROD_HOST> \
  "cd /var/www/nidlo/warp-production && \
   php artisan tinker --execute='echo config(\"app.frontend_url\");'"
# expect: https://nidlo.app  (NOT empty, NOT localhost, NOT testing host)
```

Then end-to-end: open `https://nidlo.app/orders/<some-real-id>` in an
incognito window. The auth guard should redirect to
`/auth/phone?next=%2Forders%2F<id>`. After OTP login, you land on the
order page - not `/dashboard`.

### H.6 - fitscan admin gate (FS-NIDLO-AUTH-03)

```bash
# Unauthenticated - must reject with 401
curl -i -X POST https://fitscan.nidlo.app/api/v1/keys/register \
  -F owner_name=probe -F owner_email=probe@nidlo.test -F tier=free
# expect: HTTP/1.1 401 (NOT 503 - 503 means FITSCAN_ADMIN_API_KEY is unset)

# With admin key - should mint a customer key
curl -X POST https://fitscan.nidlo.app/api/v1/keys/register \
  -H "X-Admin-API-Key: $FITSCAN_ADMIN_API_KEY" \
  -F owner_name="Nidlo Backend" -F owner_email=ops@nidlo.test -F tier=pro
# expect: {"api_key":"fsk_...","tier":"pro","monthly_limit":1000}
```

---

## 10. Phase I - Observability + alerting

Wire up the monitoring stack so you can see what's happening on the server
without SSHing in. **Run this after the app is healthy in Phase H** - the
checks below assume `/up` and `/api/v1/health` already return 200.

Full reference for which tool answers which question:
[`observability.md`](./observability.md).

### I.1 - Netdata Agent (server X-ray)

Run **on each VPS** (production + staging + fitscan if separate). The
bootstrap scripts install this by default when `INSTALL_NETDATA=yes`. If
you skipped it, install manually:

```bash
wget -O /tmp/netdata-kickstart.sh https://my-netdata.io/kickstart.sh
sh /tmp/netdata-kickstart.sh --dont-wait --stable-channel
```

Bind to localhost only (don't expose port 19999 publicly):

```bash
sudo sed -i 's|# bind socket to IP = \*|bind socket to IP = 127.0.0.1|' \
  /etc/netdata/netdata.conf
sudo systemctl restart netdata
```

Verify:

```bash
curl -s http://127.0.0.1:19999/api/v1/info | jq .version
# expect: a Netdata version string
```

What you get automatically with zero config:
- CPU per core, load avg, context switches
- Memory + swap + page-cache hit rate
- Disk I/O per device + space utilization
- Network I/O per interface + TCP retransmits
- Every systemd unit (cpu/mem per service)
- postgres connections + transactions
- redis ops per sec + memory
- nginx requests per sec + status codes
- php-fpm pool saturation

### I.2 - Cloudflare Tunnel (`cloudflared`) for Netdata access

Skip if your team will only ever access Netdata via SSH tunnel
(`ssh -L 19999:127.0.0.1:19999 deploy@<host>`).

Install once per server:

```bash
curl -fsSL https://pkg.cloudflare.com/cloudflare-main.gpg \
  | sudo tee /usr/share/keyrings/cloudflare-main.gpg >/dev/null
echo "deb [signed-by=/usr/share/keyrings/cloudflare-main.gpg] \
  https://pkg.cloudflare.com/cloudflared $(lsb_release -cs) main" \
  | sudo tee /etc/apt/sources.list.d/cloudflared.list
sudo apt-get update
sudo apt-get install -y cloudflared
```

Authenticate (one-time, opens a browser on your laptop):

```bash
# On the server:
sudo cloudflared tunnel login
# Pick the snadstudio.com (or nidlo.app) zone in the browser.
```

Create the tunnel + route DNS:

```bash
# Production server:
sudo cloudflared tunnel create nidlo-netdata-prod
sudo cloudflared tunnel route dns nidlo-netdata-prod netdata-prod.snadstudio.com

# Staging server:
sudo cloudflared tunnel create nidlo-netdata-stage
sudo cloudflared tunnel route dns nidlo-netdata-stage netdata-stage.snadstudio.com
```

Write the tunnel config - `/etc/cloudflared/config.yml`:

```yaml
tunnel: nidlo-netdata-prod
credentials-file: /root/.cloudflared/<tunnel-id>.json

ingress:
  - hostname: netdata-prod.snadstudio.com
    service: http://127.0.0.1:19999
  - service: http_status:404
```

Install + start as a service:

```bash
sudo cloudflared service install
sudo systemctl enable --now cloudflared
sudo systemctl status cloudflared | head -10   # expect: active (running)
```

In the Cloudflare dashboard → Zero Trust → Access → Applications, create a
self-hosted application for `netdata-prod.snadstudio.com` and add a policy:
"allow `ops@nidlo.app` (or your team emails)". Free.

Verify from your laptop:

```bash
open https://netdata-prod.snadstudio.com   # prompts for email-OTP, then opens Netdata
```

### I.3 - Better Stack Uptime (external probes)

No server-side install. All configuration in the Better Stack web UI.

1. Create account at `betterstack.com` (free tier: 10 monitors).
2. Add the following monitors:

| Monitor name | URL | Expected | Check interval |
|---|---|---|---|
| warp-production | `https://warp.snadstudio.com/up` | HTTP 200 | 3 min |
| warp-staging | `https://warp-stage.snadstudio.com/up` | HTTP 200 | 3 min |
| fitscan-production | `https://fitscan.snadstudio.com/api/v1/health` | HTTP 200 | 3 min |
| fitscan-staging | `https://fitscan-stage.snadstudio.com/api/v1/health` | HTTP 200 | 3 min |
| weft-production | `https://nidlo.snadstudio.com` | HTTP 200 | 3 min |
| reverb-production | `https://warp.snadstudio.com/app/<REVERB_APP_KEY>` (WebSocket) | HTTP 101 | 5 min |

For the Reverb monitor, use Better Stack's "WebSocket" probe type.

3. Configure alerts → Slack `#nidlo-incidents` + email `ops@nidlo.app`.
4. Set alert threshold: **2 consecutive failures** (avoids flapping on
   one-off network blips).

### I.4 - Better Stack Logs agent (server logs in browser)

Run **on production servers only** (`vector` is what pipes the logs).

Sign up at `betterstack.com` → Logs → create a new source → grab the install
command. It'll look something like:

```bash
curl -sSL https://logs.betterstack.com/.../install.sh | sudo bash
```

Edit `/etc/vector/vector.toml` to also follow Laravel's log file (Vector
defaults to journald only):

```toml
[sources.laravel_log]
type = "file"
include = ["/var/www/nidlo/warp-production/storage/logs/laravel.log"]
read_from = "end"

[transforms.tag_env]
type = "remap"
inputs = ["journald", "laravel_log"]
source = '.environment = "production"'

[sinks.betterstack]
type = "http"
inputs = ["tag_env"]
# ... (auto-generated by the install script)
```

```bash
sudo systemctl restart vector
sudo systemctl status vector | head -10
```

In Better Stack UI:
- Create a saved view "Production errors" - filter `level:error OR level:critical`.
- Create an alert: "if `production errors` view exceeds 5 events in 1 min, ping `#nidlo-incidents`".

### I.5 - Healthchecks.io (scheduler heartbeat)

Sign up at `healthchecks.io` → create a check → copy the ping URL (looks
like `https://hc-ping.com/<uuid>`).

Add to `app/Console/Kernel.php` (or `routes/console.php` in Laravel 12)
inside the `schedule:run` definition:

```php
$schedule->command('your:job')
    ->everyMinute()
    ->thenPing('https://hc-ping.com/<uuid>')   // healthchecks.io hits this on success
    ->thenPingOnFailure('https://hc-ping.com/<uuid>/fail');
```

For Celery beat in fitscan, add a periodic task that hits the URL:

```python
# fitscan/fitscan/tasks/heartbeat.py
import os, httpx
from celery import shared_task

@shared_task
def heartbeat():
    url = os.getenv("HEALTHCHECKS_PING_URL")
    if url:
        httpx.get(url, timeout=5)
```

Verify each check pings within its expected window in the Healthchecks UI.
If a ping doesn't arrive, Healthchecks emails + Slack-pings you.

### I.6 - Sentry environment + Performance toggle

Already wired during Phase A.7 (warp `.env`) and Phase B (fitscan `.env`).
Verify:

```bash
grep SENTRY_LARAVEL_DSN /var/www/nidlo/warp-production/.env
grep APP_ENV /var/www/nidlo/warp-production/.env  # must be "production"
```

In Sentry UI:
- Settings → Projects → warp → Performance → enable.
- Set `traces_sample_rate=0.1` for warp (10% of requests), `0.05` for fitscan, `0.0` on staging projects.
- Set up alert rule: "Critical-level errors → Slack `#nidlo-incidents`".

### I.7 - Smoke test: trigger each alert path

Before declaring observability "done", trigger each path so you know the
alerts actually reach you:

```bash
# 1. Netdata reachable
open https://netdata-prod.snadstudio.com

# 2. Better Stack uptime: temporarily break a monitor URL (e.g. change
#    /up to /upXX), wait 6 min, confirm Slack alert. Then revert.

# 3. Better Stack Logs: SSH in and `logger -p user.err "test alert"`.
#    Confirm the line appears in Better Stack within 30s.

# 4. Healthchecks: pause the scheduler (`sudo systemctl stop cron` or
#    comment out the schedule). Wait beyond the grace period.
#    Confirm Healthchecks emails you.

# 5. Sentry: trigger a test error in a non-production code path. Confirm
#    it lands in Sentry with environment="production".
```

If any of the five doesn't fire - fix it before moving on. A monitor you
don't trust is worse than no monitor.

---

## 11. Operations

### Reading logs

| What | Where |
|---|---|
| warp HTTP requests | `/var/log/nginx/warp-production_access.log`, `..._error.log` |
| warp PHP runtime | `/var/www/nidlo/warp-production/storage/logs/laravel.log` |
| Reverb (WebSocket) | `/var/log/supervisor/nidlo-reverb-production.log` |
| Fitscan service | `journalctl -u fitscan -f` |
| Postgres | `journalctl -u postgresql -f` |
| Redis | `journalctl -u redis-server -f` |
| CI workflow logs | `gh run view <run-id> --repo Nidlo/<repo> --log` |

### Restarting services

```bash
# Warp (PHP + nginx)
sudo systemctl reload php8.4-fpm
sudo systemctl reload nginx

# Reverb
sudo supervisorctl restart nidlo-reverb-production

# Fitscan
sudo systemctl restart fitscan
```

### Editing `.env` on the server (without 500ing live users)

`.env` is read live when no `config:cache` exists, and read from `bootstrap/cache/config.php` once cached. Editing `.env` and leaving stale cache around is the #1 cause of mid-deploy 500s. Both `make deploy` and the standalone `make recache` target wrap the cache-rebuild in maintenance mode + an HTTP health gate so users never see a half-configured app:

```bash
# After ANY .env edit on the server:
cd /var/www/nidlo/warp-production    # or warp-staging
sudo -u deploy nano .env             # or however you edit
sudo -u deploy make recache
```

`make recache` does, in order:
1. `php artisan down` - traffic gets a clean 503 page, NOT a 500
2. `optimize:clear` + `optimize` - rebuilds config + route + view + event caches from the new .env
3. `systemctl reload php8.4-fpm` - workers pick up the new bytecode + opcache flushes
4. Smoke-test `http://127.0.0.1/up` - if the new state doesn't 200, **maintenance mode stays ON** so you have time to fix it
5. `php artisan up` - traffic resumes

If the smoke test fails, you'll see:

```
  Health check FAILED. Staying in maintenance mode.
  Once fixed:  sudo -u deploy php artisan up
```

The user-facing 503 page remains until you manually `php artisan up`. Investigate the cause in `storage/logs/laravel.log`, fix, re-run `make recache`, then bring traffic back.

**Hard rule:** don't run `php artisan optimize:clear` directly on production. Use `make recache`. The raw command leaves a window where requests hit a half-configured app, and that's exactly the 500-storm we hit in the May 15 ops session that triggered this doc section.

### Stale autoload classmap after a file rename (the wedged-routes-cache trap)

Symptom, every request including `/up` (so the deploy health gate blocks):

```
require(.../bootstrap/cache/routes-v7.php): Failed to open stream: No such file or directory
  at RouteServiceProvider::loadCachedRoutes()
```

Cause: `make deploy` runs `composer install --no-dev`, which is a **no-op
when dependencies are unchanged**, so `--optimize-autoloader` never fires
on a code-only push. After any `git mv` / file rename (e.g. a class moved
to a new filename) the classmap in `vendor/composer/autoload_classmap.php`
still points at the old path. The deploy's `php artisan optimize:clear`
deletes `routes-v7.php`, then `route:cache` fails to resolve the moved
class and never regenerates it - the app is wedged and the health gate
holds it in maintenance mode.

Recovery on a wedged box:

```bash
cd /var/www/nidlo/warp-<env>
sudo -u deploy composer dump-autoload --optimize --classmap-authoritative
sudo -u deploy php artisan optimize:clear
sudo -u deploy php artisan config:cache && \
sudo -u deploy php artisan route:cache && \
sudo -u deploy php artisan view:cache && \
sudo -u deploy php artisan event:cache
sudo systemctl reload php8.4-fpm
curl -sf -o /dev/null -w "%{http_code}\n" http://127.0.0.1/up   # want 200/302
sudo -u deploy php artisan up
```

Permanent fix (already in the `make deploy` + `make recache` targets):
`composer dump-autoload --optimize --classmap-authoritative` runs every
deploy regardless of whether deps changed, and the cache rebuild is an
explicit `config:cache && route:cache && view:cache && event:cache` chain
(not the opaque `php artisan optimize`) so a failing step aborts the
deploy with the real error while maintenance mode is still on, instead of
leaving a wedged half-state for the health gate to report generically.

### Storage + bootstrap/cache permissions (the dual-user trap)

The default Laravel deploy has a quiet trap: nginx + PHP-FPM run as `www-data` and write upload files as `www-data:www-data`, but the supervisor queue worker runs as `deploy` and can't read those files. Every async scan upload fails with `Permission denied` on the worker side. The web-facing layer keeps working so nothing pages, but the scan queue silently piles up failed jobs.

This is the symptom:

```
fopen(/var/www/nidlo/warp-<env>/storage/app/private/scan-jobs/<uuid>/front.jpg): Failed to open stream: Permission denied
```

Three fixes layered on top of each other - `setup-server.sh` now applies all three on fresh provisioning. Re-apply by hand if you have a pre-existing box that wasn't set up with these:

```bash
# 1. Group-share storage + bootstrap/cache between deploy and www-data
sudo chown -R deploy:www-data /var/www/nidlo/warp-<env>/storage \
                              /var/www/nidlo/warp-<env>/bootstrap/cache
sudo chmod -R u+rwX,g+rwX,o+rX /var/www/nidlo/warp-<env>/storage \
                               /var/www/nidlo/warp-<env>/bootstrap/cache

# 2. setgid on every directory so NEW files inherit the www-data group
sudo find /var/www/nidlo/warp-<env>/storage \
         /var/www/nidlo/warp-<env>/bootstrap/cache \
         -type d -exec chmod g+s {} \;

# 3. Put deploy IN the www-data group (covers reads of pre-existing files
#    created before the setgid bit was set)
sudo usermod -aG www-data deploy

# 4. Restart workers so the new group membership takes effect
sudo supervisorctl restart nidlo-queue-<env>:*
```

After this, run a scan from the admin / app and watch `/var/log/supervisor/nidlo-queue-<env>.log` - the `Processing` -> `Processed` lifecycle should complete without permission errors.

**Deeper fix (eliminates the trap permanently)**: make PHP-FPM run as `deploy` so the whole stack uses one user.

```bash
sudo sed -i 's/^user = www-data/user = deploy/; s/^group = www-data/group = deploy/' \
    /etc/php/8.4/fpm/pool.d/www.conf
sudo systemctl reload php8.4-fpm
```

After this swap, every file in the checkout - whether created by a web upload, an artisan command, or the queue worker - is `deploy:deploy`. The group-share + setgid + usermod above all become redundant but stay harmless.

`setup-server.sh` does NOT swap the FPM user automatically because the swap requires a brief FPM reload (in-flight requests dropped for ~1s) and operators should schedule it. Plan it for a quiet minute and run the two-line command above.

### Rollback to a previous commit

Each deploy script does `git reset --hard origin/<branch>`. To roll back, force the branch to point at an older commit, then re-trigger the deploy:

```bash
# Locally - revert the production branch to a known-good commit
cd backend
git checkout production
git reset --hard <last-good-sha>
git push origin production --force-with-lease

# This push triggers deploy.yml again; the server fetches the older code.
```

> Force-pushing to `production` should be reserved for emergencies. The preferred path is `git revert` + PR.

### Rotating the deploy SSH key

If you suspect compromise:

```bash
# Local - generate a new key
ssh-keygen -t ed25519 -f ~/.ssh/nidlo_deploy_new -N ""

# Add the .pub to each server's /home/deploy/.ssh/authorized_keys
# (keep the old one until verified - then remove)

# Push the new private key to GH secrets (each repo)
gh secret set PRODUCTION_SSH_KEY --repo Nidlo/warp --body-file ~/.ssh/nidlo_deploy_new
# ... etc for STAGING_SSH_KEY, DEPLOY_SSH_KEY ...

# Once a deploy succeeds with the new key, delete the old pubkey from each server's authorized_keys.
```

### Backups

Add to `/etc/cron.d/nidlo-pg-backup` on each DB-hosting server:

```cron
0 3 * * * postgres pg_dump -Fc -d nidlo > /var/backups/nidlo-$(date +\%Y\%m\%d).dump && find /var/backups -name "nidlo-*.dump" -mtime +14 -delete
```

Replicate to off-box storage (S3, Backblaze, rsync to another VPS) - out of scope for this doc but don't skip it.

### Migrating to a new VPS (general server move)

This generalizes Phase C (which is specifically "old Contabo -> new production server"). Use it for any move: VPS provider change, scaling up to a bigger box, swapping IPs, etc.

```bash
# ---------- Step 1. On the OLD server: snapshot everything you need ----------
# Database
sudo -u postgres pg_dump -Fc -d nidlo > /tmp/nidlo-final.dump

# .env (contains keys, paths, all per-env config)
cp /var/www/nidlo/warp-production/.env /tmp/warp-prod.env

# Storage (signed JWTs, uploaded scan photos cached locally, etc.)
tar -czf /tmp/warp-prod-storage.tgz -C /var/www/nidlo/warp-production storage

# scp all three to the new box (or via an intermediary you control)
scp /tmp/nidlo-final.dump /tmp/warp-prod.env /tmp/warp-prod-storage.tgz \
    deploy@<NEW_HOST>:/tmp/

# ---------- Step 2. On the NEW server: full Phase A ----------
# Run this runbook end-to-end through A.13. Do NOT run migrations yet
# (A.7 says "skip migrations - Phase C handles it"). The .env you write
# in A.7 is throwaway; we overwrite it in Step 3.

# ---------- Step 3. On the NEW server: restore data + env ----------
# Stop services so nothing writes during restore
supervisorctl stop nidlo-queue-production:* nidlo-reverb-production
systemctl stop nginx

# Restore env (this is your authoritative one - keep keys + secrets)
cp /tmp/warp-prod.env /var/www/nidlo/warp-production/.env
chown deploy:deploy /var/www/nidlo/warp-production/.env
chmod 600 /var/www/nidlo/warp-production/.env

# Restore DB - drop the fresh empty one A.4 created, replace with the dump
sudo -u postgres dropdb nidlo
sudo -u postgres createdb -O nidlo nidlo
sudo -u postgres pg_restore -d nidlo --no-owner --role=nidlo /tmp/nidlo-final.dump

# Restore storage (cached generated assets, local scan PII, etc.)
sudo -u deploy tar -xzf /tmp/warp-prod-storage.tgz -C /var/www/nidlo/warp-production/

# Bring up
su - deploy -c 'cd /var/www/nidlo/warp-production && php artisan migrate --force'  # picks up any new migrations
su - deploy -c 'cd /var/www/nidlo/warp-production && php artisan config:cache && php artisan route:cache && php artisan event:cache'
systemctl start nginx
supervisorctl start nidlo-queue-production:* nidlo-reverb-production

# ---------- Step 4. DNS flip ----------
# Lower the A record TTL to 60s an hour before the cutover so propagation is fast.
# Point api.nidlo.app at <NEW_HOST>. Verify with `dig +short api.nidlo.app` from
# a few networks. Frontend requires no change (it just resolves the hostname).

# ---------- Step 5. Verify before decommissioning the old box ----------
# Healthcheck the new server end-to-end
curl -sf https://api.nidlo.app/up | head
# Tail logs while doing one real action through the frontend (login + place order)
make server-logs   # from the checkout on the new server

# ---------- Step 6. Decommission ----------
# Keep the old box read-only for 7 days as a fallback.
# Snapshot one more pg_dump on the OLD box and stash it off-VPS.
# Then destroy the old box.
```

> **What can go wrong.** (a) Sequence resets - `pg_restore` of a full Postgres dump preserves sequences correctly, but if you ever do a manual `INSERT` between Step 1 and Step 3 (e.g., to test the new server), serial PKs collide on the first real write. Re-dump if there's been any traffic to the new box. (b) Storage drift - the `.tgz` is a snapshot; anything new on the old box during the window between Step 1 and Step 4 is lost. Keep that window short (sub-hour). (c) The `.env` you copy may reference `127.0.0.1` for things the new box doesn't host (e.g. a managed Postgres URL). Audit it against A.7.5 before activating services.

---

## 12. Pitfalls - rough edges to avoid

Hard-won from setting this up the first time. Read these *before* you start; they'll save hours.

### #1 - Restrictive umask leaks into mkdir

If a `umask 077` runs earlier in your shell (e.g. for writing a creds file), subsequent `mkdir -p /var/www/nidlo` inherits the umask and the directory becomes `drwx------`. nginx (`www-data`) then can't traverse it → bare 404s with no PHP-FPM involvement.

**Fix:** `chmod 755 /var/www/nidlo` (or whichever parent) after creating.

### #2 - Makefile self-update chicken-and-egg

`backend/Makefile`'s `deploy` target itself runs `git fetch + git reset --hard`. The first deploy after a Makefile change uses the OLD recipe (make reads the Makefile once at startup). Workaround: manually pull on the server before the deploy:

```bash
ssh deploy@host 'cd /var/www/nidlo/warp-production && git fetch origin && git reset --hard origin/production'
```

Long-term fix: move the `git fetch + reset` into `deploy.yml`'s SSH script (before `make deploy`). Tracked as a follow-up.

### #3 - `.env` vs `.env.test` priority in fitscan

`alembic/env.py` loads dotenv files. The original code loaded `.env.test` *first*, which on production silently routed alembic at a sqlite file (because `.env.test` is checked into the repo as a CI fixture). The current code loads `.env` first; if you add new dotenv loading, mirror that order.

### #4 - fitscan cold-start timing (don't shorten the healthcheck loop)

PyTorch + MediaPipe + SMPL-X take ~20-30s to import. The deploy healthcheck polls every 2s for up to 60s. Don't replace with a flat `sleep 3` - the curl will fire before uvicorn is listening and the deploy fails for no good reason.

### #5 - Reverb server-side vs client-side env vars

| Variable | Used by |
|---|---|
| `REVERB_HOST` / `REVERB_PORT` | The CLIENT (browser/Vercel frontend) when it dials in |
| `REVERB_SERVER_HOST` / `REVERB_SERVER_PORT` | The SERVER's bind address |

Setting only `REVERB_HOST=127.0.0.1 REVERB_PORT=6001` makes Reverb default-bind to `0.0.0.0:8080`. Always set the `_SERVER_*` pair.

### #6 - Adopting alembic on an existing schema

If postgres already has tables (created by Eloquent migrations OR `Base.metadata.create_all`), alembic's `upgrade head` tries to `CREATE TABLE` them again and fails with `relation already exists`. Run **once** per DB:

```bash
venv/bin/alembic stamp head
```

This marks the current state as "already at head" without running DDL. Subsequent `upgrade head` calls are clean no-ops or apply new revisions.

### #7 - UFW default-deny

Contabo's stock Ubuntu image had UFW active with default-deny incoming and only 22/8001/8002 allowed. Let's Encrypt times out, certbot fails. Always:

```bash
ufw allow 22/tcp; ufw allow 80/tcp; ufw allow 443/tcp; ufw reload
```

### #8 - `curl ifconfig.me` returns IPv6

On Contabo, the network stack preferred IPv6 outbound. `APP_URL=http://$(curl ifconfig.me)` becomes `http://2a02:c207:...` which is a malformed URL (IPv6 needs `[brackets]`). Use `curl -4 ifconfig.me` or hardcode the IPv4 from your SSH connection string.

### #9 - sudoers literal path matching

`/etc/sudoers.d/<user>` rules must use the FULL real path of the binary. `/bin/systemctl` and `/usr/bin/systemctl` do not match each other even though `/bin → /usr/bin` is a symlink on Ubuntu 24.04. Always:

```sudoers
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart fitscan
```

If you sed a sudoers file, anchor your pattern: `s|/bin/systemctl|/usr/bin/systemctl|g` will recursively expand inside `/usr/bin/systemctl` and produce `/usr/usr/bin/systemctl`. Rewrite the file from scratch instead.

### Bonus - GitHub org-level deploy-keys flag

`Nidlo` org had `deploy_keys_enabled_for_repositories=false` by default, which blocks every `gh repo deploy-key add` with HTTP 422. Re-enable:

```bash
gh api -X PATCH /orgs/Nidlo -F deploy_keys_enabled_for_repositories=true
```

### Bonus - branch protection on private repos is paywalled

Free private repos don't get branch protection (classic API and Rulesets both 403 with "Upgrade to GitHub Pro"). `Nidlo/weft` is public so it's protected; warp + fitscan rely on the workflow discipline rule in memory.

---

## 13. Appendix - templates

### A. nginx vhost (Laravel)

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name <DOMAIN>;

    root /var/www/nidlo/<CHECKOUT>/public;
    index index.php;
    client_max_body_size 50M;
    charset utf-8;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.4-fpm.sock;
    }
    location ~ /\.(?!well-known).* { deny all; }
    location = /favicon.ico { access_log off; log_not_found off; }
    location = /robots.txt  { access_log off; log_not_found off; }

    error_log  /var/log/nginx/<NAME>_error.log;
    access_log /var/log/nginx/<NAME>_access.log;
}
```

### B. nginx vhost (FastAPI reverse proxy)

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name fitscan.nidlo.app;
    client_max_body_size 50M;

    location / {
        proxy_pass http://127.0.0.1:8000;
        proxy_set_header Host $host;
        proxy_set_header X-Real-IP $remote_addr;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 300s;
    }
}
```

### C. systemd unit (fitscan)

See Phase B.7 above.

### D. supervisor program (Reverb)

```ini
[program:nidlo-reverb-<ENV>]
process_name=%(program_name)s
command=php /var/www/nidlo/warp-<ENV>/artisan reverb:start
directory=/var/www/nidlo/warp-<ENV>
autostart=true
autorestart=true
user=deploy
redirect_stderr=true
stdout_logfile=/var/log/supervisor/nidlo-reverb-<ENV>.log
stopwaitsecs=3600
```

### E. sudoers fragment (deploy user)

```sudoers
# /etc/sudoers.d/deploy
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart fitscan
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload fitscan
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl restart php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload php8.4-fpm
deploy ALL=(root) NOPASSWD: /usr/bin/systemctl reload nginx
deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart nidlo-reverb-production
deploy ALL=(root) NOPASSWD: /usr/bin/supervisorctl restart nidlo-reverb-staging
```

### F. `.env` minimum keys for warp

See Phase A.7 above for the full template. The keys that *must* be set (or warp won't boot or won't serve correctly):

- `APP_KEY` - generated by `php artisan key:generate`
- `APP_URL` - full URL including `https://`
- `DB_*` - credentials matching the postgres role
- `REDIS_HOST`
- `SESSION_DOMAIN` - `.nidlo.app` (leading dot to share cookies across subdomains)
- `SANCTUM_STATEFUL_DOMAINS` - frontend domain that issues SPA requests
- `CORS_ALLOWED_ORIGINS` - must include the frontend origin

### G. Deploy verification one-liner

Run from any client after a deploy to confirm all four endpoints are alive:

```bash
for url in https://api.nidlo.app/up \
           https://api.staging.nidlo.app/up \
           https://fitscan.nidlo.app/api/v1/health \
           https://nidlo.app/; do
  printf "%-50s " "$url"
  curl -sI -o /dev/null -w '%{http_code}\n' --max-time 10 "$url"
done
```

Expect `200` (or `302` redirect, which means the request reached Laravel/the app correctly).

---

## Session safety in production

Nidlo uses Sanctum SPA cookie auth backed by Redis. Sessions live in
Redis DB 0; the app cache lives in Redis DB 1 (see `REDIS_DB` and
`REDIS_CACHE_DB` in `.env.example`). With this topology, most artisan
commands are session-safe - but a few will silently log every active
user out and force them to re-OTP. Burning paid SMS through Arkesel
because somebody ran the wrong command on prod is a bad day; treat
this section as the bright line.

**Safe on production / staging:**

| Command | What it touches | Effect on sessions |
|---|---|---|
| `php artisan migrate --force` | Schema (additive). Run on every deploy. | None |
| `php artisan cache:clear` | Only Redis DB 1 (the `cache` connection) | None - sessions live in DB 0 |
| `php artisan config:cache` / `config:clear` | Compiled config | None |
| `php artisan route:cache` / `route:clear` | Compiled route table | None |
| `php artisan view:cache` / `view:clear` | Compiled Blade templates | None |
| `php artisan lighthouse:clear-cache` | Lighthouse schema AST | None |
| `php artisan event:cache` | Compiled event-listener map | None |
| `php artisan queue:restart` | Sends a signal to running workers | None - sessions not in the queue |
| `sudo supervisorctl restart nidlo-reverb-*` | WebSocket worker | None |
| Restarting php-fpm | Process state | None - sessions in Redis, not in-process |

**DANGEROUS - will log every user out:**

| Command | Why it's destructive | What to do instead |
|---|---|---|
| `php artisan migrate:fresh` | Drops every table including `personal_access_tokens` and any session-related rows | Use targeted migrations only. **NEVER** on prod/staging. |
| `php artisan db:wipe` | Same as above, no schema rebuild | Don't. |
| `php artisan tinker` then `Redis::flushdb()` | Flushes the current Redis DB (default = DB 0, the session store) | If you need to flush cache, use `cache:clear`. |
| `redis-cli FLUSHALL` | Flushes every Redis DB on the instance | Never run on a server that has live users. |
| `redis-cli -n 0 FLUSHDB` | Flushes session DB explicitly | Same - never. |
| Rotating `APP_KEY` | `SESSION_ENCRYPT=true` means old session payloads can't be decrypted with the new key - silent invalidation across the board | Schedule key rotations during a planned maintenance window. Email/push users in advance. |
| Redis server restart **without** AOF or RDB persistence | In-memory data lost on restart, including all sessions | Production Redis MUST have AOF (`appendonly yes`) or RDB snapshots configured. Verify with `redis-cli CONFIG GET appendonly` - expect `yes`. |

**Session lifetime:** `SESSION_LIFETIME=43200` (30 days). Sliding-window:
every authenticated request rewrites the Redis key's TTL, so an active
user is renewed forever. Only an inactive user past the window has to
re-OTP. Tune up if your audience is weekly/monthly.

**Verifying after a deploy:** `redis-cli -n 0 DBSIZE` before and after
should be close (session count drops only as inactive users age out).
A sudden drop to zero means something flushed DB 0 - investigate
immediately.

### Cross-environment session collision (the recurring Filament 403)

Symptom: an admin logs into staging, navigates away, returns later, and
the panel shows a hard **403 Forbidden** that only a manual browser
cookie-clear escapes. Recurs every few sessions.

Cause (two halves, both required for the bug):

1. The session cookie name used to derive from `APP_NAME` only, so
   staging + production both emitted `nidlo-session`. On the shared
   `.snadstudio.com` parent domain the browser sent that one cookie to
   BOTH `warp.snadstudio.com` and `warp-stage.snadstudio.com`.
2. Staging's `.env` left `REDIS_DB` unset, defaulting to `0` - the same
   DB production uses for sessions. Both apps read/wrote the same Redis
   session key. A login on one env overwrote the other's session; the
   stale session resolved to a user who isn't an admin in THIS env's
   DB, so `canAccessPanel()` failed and Filament aborted with 403.

Permanent fix (shipped):

- `config/session.php` now derives the cookie name as
  `nidlo-<APP_ENV>-session`, so the browser keeps staging and production
  cookies separate. No code change needed per env - it auto-derives from
  `APP_ENV`.
- Each env MUST also use a distinct `REDIS_DB` / `REDIS_CACHE_DB` (prod
  `0`/`1`, staging `2`/`3`) so the SERVER side can't collide either. The
  cookie split alone is not enough; you need both halves. See the
  `REDIS_DB` row in the A.7.5 env checklist.
- `EnsurePanelAccess` middleware (in the admin auth chain) converts any
  residual "authenticated user fails `canAccessPanel()`" case into a
  clean logout + redirect to `/admin/login` with a flash message,
  instead of the dead-end 403. This is a safety net for ANY cause of
  the symptom (role revoked mid-session, etc.), not just the cross-env
  one. Authorization is unchanged: a non-admin is still denied, just
  bounced to login rather than trapped.

After deploying the cookie-name change, every admin re-logs in ONCE per
env (their old `nidlo-session` cookie no longer matches
`nidlo-<env>-session`), then it's stable forever.

---

## Glossary

- **warp** - backend repo (`Nidlo/warp`). Laravel 12 + Lighthouse GraphQL.
- **weft** - frontend repo (`Nidlo/weft`). Next.js 16 + Vercel.
- **fitscan** - AI body-scan service (`Nidlo/fitscan`). FastAPI + PyTorch.
- **dev-snad** - working branch. All Snad's commits land here first.
- **promotion chain** - `dev-snad → development → staging → production`, one PR per hop. Never push directly to `staging` or `production`.

---

**Last updated:** 2026-05-13
