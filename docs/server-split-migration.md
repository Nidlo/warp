# Co-tenant → split-host migration runbook

How to move from "everything on one Contabo VPS" to "staging on the current VPS, production on a new dedicated VPS" with zero data loss and minimum downtime.

Target topology after split:

```
┌────────────────────────────────────────┐    ┌────────────────────────────────────────┐
│ STAGING SERVER (current Contabo)       │    │ PRODUCTION SERVER (new Contabo)        │
│ ────────────────────────────────       │    │ ─────────────────────────────────      │
│ warp-staging        (PHP-FPM)          │    │ warp-production      (PHP-FPM)         │
│ fitscan-staging     (uvicorn)          │    │ fitscan-production   (uvicorn)         │
│ reverb-staging      (supervisor)       │    │ reverb-production    (supervisor)      │
│ postgres            (nidlo_staging DB) │    │ postgres             (nidlo DB)        │
│ redis                                  │    │ redis                                  │
│ nginx               (HTTP/443)         │    │ nginx                (HTTP/443)        │
│ netdata-stage       (127.0.0.1:19999)  │    │ netdata-prod         (127.0.0.1:19999) │
│ cloudflared         (tunnel to CF)     │    │ cloudflared          (tunnel to CF)    │
│ vector              (logs → BetterStack)│   │ vector               (logs → BetterStack)│
└────────────────────────────────────────┘    └────────────────────────────────────────┘
       │                                              │
       └──── weft (Vercel) talks to both via DNS ────┘
```

Updated 2026-05-15. Owner: Snad.

---

## When to do this split

Signals it's time:
- Production traffic competing with staging tests for CPU / RAM
- A staging deploy or migration broke production (shared DB / shared Redis would cause this)
- You want production-only access controls / firewall rules
- You're about to onboard real beta clients and want isolation
- A Sentry alert traces back to staging activity polluting prod

If NONE of those are true: stay co-tenanted. Don't add ops complexity prematurely.

---

## Pre-flight checklist (T-7 days)

| Item | Why | How to verify |
|---|---|---|
| [ ] New Contabo VPS ordered, SSH working as root | Need somewhere to land production | `ssh root@<new-ip> uname -a` returns Ubuntu 24.04 |
| [ ] DNS provider access confirmed | DNS swap is the cutover moment | log into the registrar |
| [ ] All production-only API keys identified | Moolre / Paystack live keys mustn't move from a leaked old box | check current `/var/www/nidlo/warp-production/.env` for non-empty values |
| [ ] `pg_dump` of production DB tested on the old box | Verify backup → restore works before you bet on it | run a dry-run dump + restore-to-temp-DB on the old box |
| [ ] DNS TTL lowered to 60s | Fast propagation during cutover | `dig +noall +answer warp.snadstudio.com` shows TTL ≤ 60 |
| [ ] Maintenance window announced | If you have any real users, give them ~30 min heads-up | Slack / status page / email |
| [ ] Vercel env vars NOT changed yet | Frontend keeps pointing at old IPs until DNS flips | leave alone |
| [ ] All current production secrets backed up to 1Password / Bitwarden | If new server install corrupts the .env, you can paste it back | manual check |
| [ ] Better Stack monitors set to "muted" for prod hostnames during the window | Avoid alert spam during cutover | mute via Better Stack UI |
| [ ] Cloudflare Tunnel account on Cloudflare ready (`snadstudio.com` zone) | Netdata tunnel needs it on day-one | log into Cloudflare dashboard |

---

## Cutover sequence (T-0)

Reserve a **60-90 minute window**. Expected actual downtime: 5-10 minutes (DNS flip + cert issuance).

### Step 1 - Bootstrap the new production server (T+0 min, ~25 min)

On the new VPS:

```bash
# As root on the new prod box
git clone https://github.com/Nidlo/warp.git /tmp/warp
cd /tmp/warp/scripts/bootstrap

# Production install - answers the prompts using production-grade defaults
APP_ENV=production \
DOMAIN=warp.snadstudio.com \
LE_EMAIL=ops@nidlo.app \
DEPLOY_PUBKEY="$(cat ~/.ssh/nidlo_deploy.pub)" \
INSTALL_NETDATA=yes \
INSTALL_CLOUDFLARED=yes \
INSTALL_LOG_AGENT=yes \
bash bootstrap-warp.sh
```

When the script pauses for the GitHub deploy-key paste, register it at `github.com/Nidlo/warp/settings/keys/new`. Read-only.

Then for fitscan on the same box (because we picked 2-server topology - fitscan stays bundled with warp on each tier):

```bash
APP_ENV=production \
PUBLIC_FACING=yes \
DOMAIN=fitscan.snadstudio.com \
LE_EMAIL=ops@nidlo.app \
DEPLOY_PUBKEY="$(cat ~/.ssh/nidlo_deploy.pub)" \
INSTALL_NETDATA=no \
INSTALL_CLOUDFLARED=no \
INSTALL_LOG_AGENT=yes \
bash bootstrap-fitscan.sh
```

(Netdata + cloudflared already installed by the warp script; the fitscan script auto-detects and skips.)

### Step 2 - Move secrets (T+25 min, ~5 min)

On the OLD (staging-now, was-production) box:

```bash
# Print the production env. You'll paste into the new box's .env manually.
cat /var/www/nidlo/warp-production/.env
```

On the NEW prod box, **append/replace** the following keys in `/var/www/nidlo/warp-production/.env`:

```
# Identity that MUST be preserved (sessions, encrypted cookies, WebSocket auth)
APP_KEY=<paste from old>
REVERB_APP_ID=<paste from old>
REVERB_APP_KEY=<paste from old>
REVERB_APP_SECRET=<paste from old>

# Third-party live keys
MOOLRE_API_USER=<paste from old>
MOOLRE_PUBLIC_KEY=<paste from old>
MOOLRE_SECRET_KEY=<paste from old>
MOOLRE_ACCOUNT_NUMBER=<paste from old>
MOOLRE_WEBHOOK_SECRET=<paste from old>
PAYSTACK_PUBLIC_KEY=<paste from old>
PAYSTACK_SECRET_KEY=<paste from old>
PAYSTACK_WEBHOOK_SECRET=<paste from old>
IMAGEKIT_PUBLIC_KEY=<paste from old>
IMAGEKIT_PRIVATE_KEY=<paste from old>
ARKESEL_API_KEY=<paste from old>
ARKESEL_SENDER_ID=<paste from old>
HUBTEL_CLIENT_ID=<paste from old>
HUBTEL_CLIENT_SECRET=<paste from old>
SENTRY_LARAVEL_DSN=<paste from old>
RESEND_API_KEY=<paste from old>

# Cross-service URLs
FITSCAN_URL=https://fitscan.snadstudio.com   # if fitscan moves WITH prod (our case)
FITSCAN_API_KEY=<paste from old>
FITSCAN_ADMIN_API_KEY=<paste from old>
```

Same drill for `/home/fitscan/app-production/.env` - paste `FITSCAN_ADMIN_API_KEY`, `ANTHROPIC_API_KEY` from the old box.

Re-cache:

```bash
su - deploy -c "cd /var/www/nidlo/warp-production && php artisan config:cache"
sudo systemctl restart fitscan-production fitscan-production-worker
```

### Step 3 - Migrate Postgres data (T+30 min, ~15 min depending on DB size)

On the OLD box:

```bash
# Lock writes by stopping PHP-FPM briefly (Reverb stays up, but DB writes pause)
sudo systemctl stop php8.4-fpm

# Dump
sudo -u postgres pg_dump -Fc -d nidlo > /tmp/nidlo-cutover-$(date +%Y%m%d-%H%M%S).dump

# Copy to new server
scp /tmp/nidlo-cutover-*.dump deploy@<new-prod-ip>:/tmp/
```

On the NEW prod box:

```bash
# Drop the empty DB the bootstrap created, restore from dump
sudo -u postgres dropdb nidlo
sudo -u postgres createdb -O nidlo nidlo
sudo -u postgres pg_restore -d nidlo /tmp/nidlo-cutover-*.dump

# Re-run any migrations that landed since the dump (none expected during cutover)
su - deploy -c "cd /var/www/nidlo/warp-production && php artisan migrate --force"
```

### Step 4 - Migrate fitscan local uploads (T+45 min, ~5 min)

If fitscan stores local files (default `STORAGE_BACKEND=local`):

```bash
# On OLD box → NEW box
rsync -avz --progress /home/fitscan/app-production/data/ \
  fitscan@<new-prod-ip>:/home/fitscan/app-production/data/
```

If `STORAGE_BACKEND=b2` (Backblaze) - skip, files are off-server already.

### Step 5 - DNS flip (T+50 min, instant + 60s propagation)

At your DNS provider, update:

| Hostname | Old IP | New IP |
|---|---|---|
| `warp.snadstudio.com` | `<old-prod-ip>` | `<new-prod-ip>` |
| `fitscan.snadstudio.com` | `<old-prod-ip>` | `<new-prod-ip>` |
| `nidlo.snadstudio.com` | (unchanged - Vercel) | (unchanged) |

Verify:

```bash
dig +short A warp.snadstudio.com    # should return <new-prod-ip>
dig +short A fitscan.snadstudio.com # should return <new-prod-ip>
```

### Step 6 - Re-issue TLS certs on the new box (T+55 min, ~3 min)

DNS must resolve to the new IP for Let's Encrypt validation:

```bash
# On new prod box
apt-get install -y certbot python3-certbot-nginx
certbot --nginx -d warp.snadstudio.com    --non-interactive --agree-tos -m ops@nidlo.app --redirect
certbot --nginx -d fitscan.snadstudio.com --non-interactive --agree-tos -m ops@nidlo.app --redirect

# Swap APP_URL http → https + re-cache
sed -i 's|^APP_URL=http://|APP_URL=https://|' /var/www/nidlo/warp-production/.env
su - deploy -c "cd /var/www/nidlo/warp-production && php artisan config:cache"
sudo systemctl restart php8.4-fpm
```

### Step 7 - Restart everything on the new box (T+58 min, ~30 sec)

```bash
sudo systemctl restart php8.4-fpm nginx fitscan-production fitscan-production-worker
sudo supervisorctl restart nidlo-reverb-production
```

### Step 8 - Verify (T+60 min, ~5 min)

Smoke test from your laptop:

```bash
# Each should return HTTP 200
curl -sI https://warp.snadstudio.com/up
curl -sI https://fitscan.snadstudio.com/api/v1/health
curl -sI https://nidlo.snadstudio.com

# Reverb WebSocket should return HTTP 101 (upgrade)
curl -sv -X GET \
  -H "Connection: Upgrade" -H "Upgrade: websocket" \
  -H "Sec-WebSocket-Version: 13" \
  -H "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==" \
  --max-time 3 \
  "https://warp.snadstudio.com/app/$(grep REVERB_APP_KEY /var/www/nidlo/warp-production/.env | cut -d= -f2)" \
  2>&1 | grep "HTTP/1.1 101"
```

Manual smoke from the frontend (`https://nidlo.snadstudio.com`):
- [ ] Log in (proves Sanctum cookie auth + session table)
- [ ] View `/dashboard` (proves GraphQL reaches new warp + DB has user data)
- [ ] View `/orders` (proves orders table migrated)
- [ ] Open a designer profile (proves `designer_profiles` migrated)
- [ ] Live notification or message arrives (proves Reverb WebSocket reconnects with the SAME `REVERB_APP_KEY` - if you regenerated the key in Step 2, this will FAIL)

### Step 9 - Update GitHub Actions secrets (T+65 min, ~3 min)

Update at `github.com/Nidlo/warp/settings/secrets/actions`:

| Secret | New value |
|---|---|
| `PRODUCTION_HOST` | `<new-prod-ip>` |
| `PRODUCTION_USER` | `deploy` (unchanged) |
| `PRODUCTION_SSH_KEY` | (unchanged - same `~/.ssh/nidlo_deploy`) |
| `PRODUCTION_BACKEND_PATH` | `/var/www/nidlo/warp-production` (unchanged) |

`STAGING_*` secrets stay pointing at the OLD box (which is now staging-only).

### Step 10 - Update Better Stack monitor URLs (T+70 min, ~2 min)

The monitor URLs themselves shouldn't change (we monitor hostnames, not IPs). But verify each `*-production` monitor flips back to green after Step 8. Unmute the monitors.

### Step 11 - Update Netdata in Cloudflare Tunnel (T+72 min, ~5 min)

You now have TWO Netdata instances. Each needs its own tunnel hostname:

```bash
# On new prod box
cloudflared tunnel route dns nidlo-netdata netdata-prod.snadstudio.com

# On old (staging-only) box - rename the tunnel
cloudflared tunnel route dns nidlo-netdata-stage netdata-stage.snadstudio.com
```

Update [observability.md](./observability.md) URLs if the hostnames differ from what's documented.

---

## Post-cutover verification (T+1 hour to T+24 hours)

For 24 hours after cutover:
- [ ] Tail Sentry hourly - any spike in errors?
- [ ] Watch Better Stack - any flap on the production monitors?
- [ ] Netdata: production CPU/RAM compared to expected baseline. Disk filling fast = something looping or logs piling.
- [ ] First daily backup ran successfully (`/var/backups/nidlo/` on new box)
- [ ] Old box: production endpoints SHOULD now 404 or hit staging-DB data. Verify nobody's still reaching old prod by accident.

---

## Rollback procedure (if cutover fails between Steps 5 and 8)

If the new server is broken and DNS has already flipped:

1. **Re-point DNS back to old IP** (`warp.snadstudio.com` → `<old-prod-ip>`, same for fitscan).
2. Wait 60s for TTL.
3. On the OLD box, restart everything: `sudo systemctl restart php8.4-fpm nginx fitscan-production fitscan-production-worker; sudo supervisorctl restart nidlo-reverb-production`.
4. Sanity check: `curl -sI https://warp.snadstudio.com/up` → 200.

Production lost any writes that happened on the new box between Step 8 and rollback. Those are lost; can't merge two divergent DBs cleanly. Plan accordingly: keep manual writes minimal during the verification window.

---

## Decommission checklist (T+7 days, when you trust the new setup)

After a week of clean operations on the new server:

- [ ] Snapshot one final `pg_dump` of the OLD box's `nidlo` (production) data, stash off-VPS (S3 / Backblaze / local).
- [ ] On the OLD box, DROP the production-tier units: `supervisorctl stop nidlo-reverb-production; systemctl disable --now fitscan-production fitscan-production-worker`.
- [ ] Drop the old `/var/www/nidlo/warp-production/` directory (or just `chmod 000` to "soft delete" for another week).
- [ ] Drop the old `nidlo` DB on the OLD box: `sudo -u postgres dropdb nidlo`. Staging DB (`nidlo_staging`) stays.
- [ ] Remove production hostnames from nginx config on the OLD box.
- [ ] Update [observability.md](./observability.md) to reflect that the OLD box no longer hosts production.
- [ ] Update [scripts/bootstrap/README.md](../scripts/bootstrap/README.md) topology diagram.

---

## What this migration explicitly does NOT cover

- **Splitting fitscan onto its OWN third VPS** - separate runbook. Would only be needed if PyTorch / MediaPipe RAM contention with warp becomes a problem. Not expected at beta scale.
- **Database read-replica setup** - out of scope. Single Postgres on the production box for now.
- **Cross-region failover** - out of scope. Single-region (Contabo EU).
- **Blue/green deploy** - out of scope. The Phase H deploy from `deploy.yml` is a single-server SSH-and-restart.

If any of those become needed, write a separate runbook for each.
