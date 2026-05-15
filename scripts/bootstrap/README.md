# Bootstrap installers

Idempotent installer scripts that take a **fresh Ubuntu 24.04 server** to a
state where Nidlo's deploy pipeline (GitHub Actions → SSH) can take over.

| Script | What it provisions |
|---|---|
| `bootstrap-warp.sh`    | Laravel API (PHP 8.4 + Postgres 16 + Redis + Reverb + nginx + supervisor) |
| `bootstrap-fitscan.sh` | Python ML service (Python 3.11 + Postgres 16 + pgvector + Redis + Celery + uvicorn + optional nginx) |

Both scripts are designed to be **safely re-runnable** - every step is grep-guarded
so a re-run after a half-failure picks up where you left off.

---

## Quick start

You need:

- A fresh Ubuntu 24.04 VPS (Contabo, Hetzner, etc. - any provider works)
- Root SSH access
- Your local SSH **public** key handy (paste-ready)
- 5-10 minutes per script

```bash
# 1. SSH in as root
ssh root@<server-ip>

# 2. Install git + clone warp (or scp the scripts up - your call)
apt-get update && apt-get install -y git
git clone https://github.com/Nidlo/warp.git /tmp/warp
cd /tmp/warp/scripts/bootstrap

# 3. Run the installer for whichever stack this server hosts
sudo bash bootstrap-warp.sh
#   ...or...
sudo bash bootstrap-fitscan.sh
```

Each script:

1. Asks a handful of questions (env, hostname, your pubkey).
2. Pauses **once** mid-run for you to paste the generated GitHub deploy key
   into `Settings → Deploy keys` on the relevant repo.
3. Hands off with a checklist at `/root/handoff.txt` (warp) or
   `/root/handoff-fitscan.txt` (fitscan).

---

## Topology

The bootstrap scripts support two supported deployment shapes. The scripts
are identical in both; what differs is how many VPS instances you run them on.

### Shape A - co-tenant (current; default for early stage)

```
                          ┌────────────────┐
                          │   weft (Vercel)│
                          └────────┬───────┘
                                   │ HTTPS
                                   ▼
                       ┌──────────────────────────────────┐
                       │  Single Contabo VPS              │
                       │                                  │
                       │  warp-production    (PHP-FPM)    │
                       │  warp-staging       (PHP-FPM)    │
                       │  fitscan-production (uvicorn)    │
                       │  fitscan-staging    (uvicorn)    │
                       │  postgres (nidlo + nidlo_staging)│
                       │  redis    (shared)               │
                       │  reverb-prod + reverb-stage      │
                       └──────────────────────────────────┘
```

Pros: one server to manage, lower cost. Cons: staging tests can starve
production resources. Acceptable for private beta.

### Shape B - split-host (target topology when you outgrow Shape A)

```
                          ┌────────────────┐
                          │   weft (Vercel)│
                          └────────┬───────┘
                                   │ HTTPS
                              ┌────┴────┐
                              ▼         ▼
              ┌──────────────────┐  ┌──────────────────┐
              │ STAGING VPS      │  │ PRODUCTION VPS   │
              │ (current Contabo)│  │ (new Contabo)    │
              │                  │  │                  │
              │ warp-staging     │  │ warp-production  │
              │ fitscan-staging  │  │ fitscan-prod     │
              │ postgres+redis   │  │ postgres+redis   │
              │ reverb-stage     │  │ reverb-prod      │
              └──────────────────┘  └──────────────────┘
```

Pros: isolation, independent restarts, separate fault domains. Cons: double the
servers to patch + monitor.

**Migration path Shape A → Shape B**: see
[`backend/docs/server-split-migration.md`](../../docs/server-split-migration.md).
The bootstrap scripts work identically in both shapes - Shape B is just
"run the same bootstrap script on a second VPS with `APP_ENV=production`".

### Shape C - fitscan on a third VPS (deferred)

If PyTorch/MediaPipe RAM contention with PHP-FPM becomes a problem at scale,
fitscan can move onto its own VPS. The bootstrap scripts already support this:
run `bootstrap-fitscan.sh` standalone (without `bootstrap-warp.sh`) on the
third VPS. The warp `.env` then points `FITSCAN_URL` at the fitscan host.

We're not planning to do this for the private-beta launch. Document is here
so the option stays open.

---

## What the scripts DO

### `bootstrap-warp.sh`

| Step | What |
|------|------|
| 1    | Sanity (root + Ubuntu 24.04 + 80/443 free) |
| 2    | apt: PHP 8.4 + Postgres 16 + Redis + Nginx + Supervisor + Composer + system libs |
| 3    | UFW: 22 / 80 / 443 |
| 4    | `deploy` user + your pubkey in `~/.ssh/authorized_keys` |
| 5    | Per-repo deploy key: ed25519 + `Host github-warp` SSH alias + **paused for human** to paste at github.com/Nidlo/warp/settings/keys/new |
| 6    | Clone Nidlo/warp at the chosen branch (production or staging) |
| 7    | `composer install --no-dev --no-scripts` |
| 8    | Postgres role `nidlo` + db (`nidlo` or `nidlo_staging`); password saved to `/root/.nidlo-db-creds` |
| 9    | Write `.env` with DB + Redis + freshly-generated **Reverb keys** (APP_ID/KEY/SECRET) |
| 10   | `php artisan key:generate`, `package:discover`, `migrate --force`, caches |
| 11   | Supervisor program `nidlo-reverb-{env}` for `php artisan reverb:start` |
| 12   | Nginx vhost (HTTP only - TLS deferred to certbot in handoff) + Reverb WSS proxy snippet |
| 13   | `/etc/sudoers.d/deploy` with narrow NOPASSWD for `systemctl restart php8.4-fpm`, `reload nginx`, and `supervisorctl restart nidlo-reverb-...` |
| 14   | `/root/handoff.txt` checklist |

### `bootstrap-fitscan.sh`

| Step | What |
|------|------|
| 1    | Sanity (root + Ubuntu 24.04) |
| 2    | apt: Python 3.11 + Postgres 16 + pgvector + Redis + system libs (libgl1, libglib2.0-0, ffmpeg, ...) + nginx (if public-facing) |
| 3    | UFW: 22 (+ 80/443 if public-facing) |
| 4    | `fitscan` user + your pubkey in `~/.ssh/authorized_keys` |
| 5    | Per-repo deploy key + `Host github-fitscan` alias + **paused for human** to paste at github.com/Nidlo/fitscan/settings/keys/new |
| 6    | Clone Nidlo/fitscan at the chosen branch |
| 7    | venv at `app-{env}/venv` + `pip install` with the **chumpy `--no-build-isolation` dance** |
| 8    | Postgres role `fitscan` + db + `CREATE EXTENSION vector` |
| 9    | Write `.env` with DB + Redis + freshly-generated **`FITSCAN_ADMIN_API_KEY`** (also stashed in `/root/.fitscan-admin-key`) |
| 10   | `alembic upgrade head` - **only on a freshly-created DB**. If the DB pre-existed, migrations are skipped and you run them manually. |
| 11   | systemd units: `fitscan-{env}` (uvicorn API) + `fitscan-{env}-worker` (Celery) - enabled & started |
| 12   | Optional Nginx vhost (skipped if `PUBLIC_FACING=no`) - HTTP only, TLS deferred |
| 13   | `/etc/sudoers.d/fitscan` with narrow NOPASSWD for `systemctl restart fitscan-...` |
| 14   | Healthcheck poll (up to 60s - fitscan cold-start is slow) |
| 15   | `/root/handoff-fitscan.txt` checklist |

---

## Observability (what gets installed alongside the app)

Beyond installing the app itself, the bootstrap scripts also wire the
monitoring stack so you don't have to SSH into the server to know what's
happening.

### Default-yes for production (override with env vars)

| Tool | Purpose | Bootstrap env var | Default (prod) | Default (staging) |
|---|---|---|---|---|
| **Netdata Agent** | Real-time CPU/RAM/disk/network/service X-ray. Browser dashboard. | `INSTALL_NETDATA` | `yes` | `no` |
| **Cloudflare Tunnel (`cloudflared`)** | Secure browser access to Netdata without exposing port 19999. | `INSTALL_CLOUDFLARED` | `yes` | `no` |
| **Better Stack Logs agent (`vector`)** | Pipes journald + Laravel logs to Better Stack for browser search. | `INSTALL_LOG_AGENT` | `yes` | `no` |
| **Healthchecks.io ping in Laravel scheduler** | Alerts if the scheduler stops ticking. | (no env var - handoff documents the URL paste) | manual | manual |

Override at install time:

```bash
sudo \
  APP_ENV=production \
  INSTALL_NETDATA=no \
  INSTALL_CLOUDFLARED=no \
  INSTALL_LOG_AGENT=no \
  bash bootstrap-warp.sh
```

The handoff.txt that the script writes lists the post-install human
steps for each (Cloudflare Tunnel `cloudflared tunnel login`, Better Stack
account creation + monitor setup, etc.).

Full reference: [`backend/docs/observability.md`](../../docs/observability.md).

---

## What the scripts do NOT do

These are out of scope on purpose - they need human judgment, external
state, or license-gated downloads. The handoff file lists each one with
copy-paste-ready commands.

- **DNS A records** - you point them at your registrar.
- **Let's Encrypt cert issuance** - DNS must propagate first; the handoff
  has the one-liner.
- **Service API keys** (Moolre, Paystack, ImageKit, Resend, Sentry, Anthropic)
  - you paste into `.env` after install.
- **SMPL-X / HMR2 model file downloads** (fitscan only) - license-gated;
  see `fitscan/docs/server-setup.md` for the manual walkthrough.
- **Cross-server wiring** - minting fitscan's per-env API key for warp is
  documented in fitscan's handoff; warp's handoff documents where to
  paste it.
- **Frontend (Vercel) env var configuration** - warp's handoff prints the
  exact `NEXT_PUBLIC_REVERB_*` block to paste into Vercel.

---

## Unattended / re-provisioning mode

Both scripts honour env-var overrides for every prompt. Set `UNATTENDED=1`
to skip the "Press Enter when done" pause around the GitHub deploy key
(implies you've added it out-of-band).

```bash
sudo \
  APP_ENV=production \
  DOMAIN=api.nidlo.app \
  LE_EMAIL=ops@nidlo.app \
  DEPLOY_PUBKEY="ssh-ed25519 AAAA..." \
  UNATTENDED=1 \
  bash bootstrap-warp.sh
```

Same idea for fitscan:

```bash
sudo \
  APP_ENV=production \
  PUBLIC_FACING=yes \
  DOMAIN=fitscan.nidlo.app \
  LE_EMAIL=ops@nidlo.app \
  DEPLOY_PUBKEY="ssh-ed25519 AAAA..." \
  UNATTENDED=1 \
  bash bootstrap-fitscan.sh
```

---

## Idempotency model

Every step uses one of these patterns:

- **Existence check** before creating: `id user` before `adduser`, `pg_roles`
  before `CREATE ROLE`, `[ -f file ]` before writing config, etc.
- **`grep -q` on package state**: `dpkg -l <pkg>` before `apt install`,
  `ufw status | grep -qE` before `ufw allow`.
- **`log_skip "..."` output**: when a step is detected as already-done, you'll
  see a yellow `↷ <thing> (already done - skipping)` line and the script
  moves on.

You can re-run either script as many times as you want. The 2nd-onwards run
typically finishes in under 30 seconds because nearly every step is a no-op.

The one thing **NOT** auto-replayed: if you delete `.env` and re-run, the
script will write a fresh `.env` with **new Reverb / admin keys**. If you
care about key continuity, back `.env` up before deleting.

---

## File layout

```
scripts/bootstrap/
├── README.md                # this file
├── bootstrap-warp.sh        # Laravel installer (~470 lines)
├── bootstrap-fitscan.sh     # Python installer (~430 lines)
└── lib/
    ├── common.sh            # logging, apt/ufw/postgres/systemd helpers
    └── prompts.sh           # interactive prompts with env-var overrides
```

`lib/common.sh` and `lib/prompts.sh` are shared between both bootstrap
scripts. If you add a third installer (e.g. `bootstrap-weft.sh` for an
on-prem frontend), source these too.

---

## Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `dpkg --configure -a` stuck | Previous apt run interrupted | `mv /var/lib/dpkg/updates /var/lib/dpkg/updates.bak; mkdir /var/lib/dpkg/updates; dpkg --configure -a` |
| `composer install` fails on `routes/ai.php` | `abort_if(app()->isProduction(), ...)` runs at file load | The script uses `--no-scripts` to bypass. If you re-run composer manually, use the same flag. |
| Reverb starts on port 8080 instead of $REVERB_BIND_PORT | `REVERB_HOST/PORT` are frontend-visible; the bind port is `REVERB_SERVER_HOST/PORT` | The script writes both. If you edited `.env` by hand, double-check both pairs are set. |
| `alembic upgrade head` fails with `DuplicateTable` | DB already had the schema, no `alembic_version` row | One-shot: `alembic stamp head` then re-run upgrade. The script avoids this by skipping migrations on a pre-existing DB. |
| sudoers `restart php8.4-fpm` denied | sudoers matches paths literally; `/bin/systemctl` ≠ `/usr/bin/systemctl` | The script writes `/usr/bin/systemctl ...` explicitly. If you edit by hand, match the path your shell finds via `which systemctl`. |
| `/var/www/nidlo` permissions block nginx | Created with mode 700 due to root umask | The script sets `chmod 755 /var/www/nidlo` near the end. |
| `curl ifconfig.me` in handoff returns IPv6 | Default curl prefers IPv6 | The script uses `curl -s4` (force IPv4). If empty, fall back to `ip -4 addr` on the box. |

---

## When NOT to use these

- **You already have a running server.** These are idempotent but they
  rewrite nginx vhosts and supervisor configs. Read them through first
  to make sure no manual customizations get steamrolled.
- **You're running tests / development.** These are server-provisioning
  scripts. For local dev, see `backend/README.md` and `fitscan/README.md`.
- **Non-Ubuntu distros.** PPAs and apt package names assume Ubuntu 24.04
  noble. The script warns and continues if you're on something else, but
  expect at least one apt install to fail and require manual translation.

---

## See also

- `backend/docs/deploy-runbook.md` - the long-form runbook these scripts
  automate. Use it as a reference for *why* each step exists.
- `fitscan/docs/server-setup.md` - fitscan-specific env vars and the
  SMPL/HMR2 model walkthrough.
- `backend/.github/workflows/deploy.yml` - what runs *after* bootstrap
  (every push to `staging`/`production` triggers an SSH deploy that
  assumes the layout this script creates).
