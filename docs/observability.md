# Nidlo observability stack

The "how do I know what's happening on the server without SSHing in?" reference.

Updated 2026-05-15. Owner: Snad.

---

## TL;DR - which tool answers which question

| You want to know... | Tool | Where to look |
|---|---|---|
| Did a request crash with a stack trace? | **Sentry** | sentry.io → Nidlo project, filtered by `environment` |
| Is the site up RIGHT NOW from outside? | **Better Stack Uptime** | betterstack.com dashboard |
| Server CPU / RAM / disk / network history | **Netdata Agent** | `https://netdata-prod.snadstudio.com` (Cloudflare-tunnel-protected) |
| Per-endpoint latency (p50/p95/p99) | **Sentry Performance** | sentry.io → Performance tab |
| App logs (Laravel / fitscan stdout / journalctl) | **Better Stack Logs** | betterstack.com → Logs |
| Did the scheduler / Celery beat tick this minute? | **Healthchecks.io** | healthchecks.io dashboard |
| How many users finished onboarding this week? | **Mixpanel** + **GA4** | mixpanel.com / analytics.google.com |
| What's our error rate trend? | **Sentry** → Issues → Trends | sentry.io |

---

## The full stack (all free, $0/month)

### Already wired

| # | Tool | Free-tier limit | Status |
|---|---|---|---|
| 1 | Sentry (errors) | 5k errors/month per project | Wired in warp + fitscan |
| 2 | Mixpanel | unlimited for our scale | Wired in weft |
| 3 | GA4 | unlimited (sampled past 10M events) | Wired in weft |
| 4 | Vercel deploy logs | Last 30 days | Built into Vercel hosting |

### To install (default-yes in bootstrap scripts for production)

| # | Tool | Free-tier limit | Notes |
|---|---|---|---|
| 5 | Netdata Agent | Single-node free forever | Self-hosted on each VPS, ~150 MB RAM |
| 6 | Cloudflare Tunnel (`cloudflared`) | Unlimited free | Secure access to Netdata without exposing port 19999 |
| 7 | Better Stack Uptime | 10 monitors, 3-min check | External HTTP probes |
| 8 | Better Stack Logs (vector agent) | 1 GB/day, 7-day retention | Pipes journald + Laravel logs |
| 9 | Healthchecks.io | 20 checks free | One ping per scheduled task |
| 10 | Sentry Performance | Included in Sentry free | Toggle inside Sentry, free for our scale |

### Deferred (don't install yet)

| Tool | Why not now |
|---|---|
| Dokploy | Would replace 80% of bootstrap-warp.sh / bootstrap-fitscan.sh. Wait until manual deploys hurt. |
| Grafana Cloud + Prometheus | Netdata covers it at our scale |
| Datadog / New Relic / ELK | Paid past free tier, overkill for private beta |
| Self-hosted Sentry | 3GB RAM minimum - keep Sentry hosted while we have headroom |

---

## Per-tool setup state

### 1. Sentry

- **Account**: `sentry.io/organizations/nidlo`
- **Projects**: `warp` (PHP), `fitscan` (Python), `weft` (Next.js)
- **DSN env var**: `SENTRY_LARAVEL_DSN`, `SENTRY_DSN`, `NEXT_PUBLIC_SENTRY_DSN`
- **Environment tag**: comes from `APP_ENV` in each `.env` file (`production` / `staging`)
- **Performance enabled?** Toggle in Sentry → Settings → Projects → `warp` → Performance. Set `traces_sample_rate=0.1` (10% of requests) for warp; `0.05` for fitscan; `0.0` on staging (don't burn the quota).
- **Alerts**: configured to route Critical errors → Slack `#nidlo-incidents` channel (set up in Sentry's Alerts UI, no code change).

### 2. Netdata Agent

- **Install**: handled by `bootstrap-warp.sh` step 15 + `bootstrap-fitscan.sh` step 16 (gated by `INSTALL_NETDATA=yes`, default yes for production).
- **Bind**: `127.0.0.1:19999` (NOT exposed publicly).
- **Access**: via Cloudflare Tunnel (next item). DO NOT open port 19999 in UFW.
- **What it monitors out of the box**: CPU per core, memory + swap, disk I/O + space, network I/O per interface, every systemd unit, postgres, redis, nginx, php-fpm.
- **Retention**: 7 days at full resolution, 30 days downsampled (configurable in `/etc/netdata/netdata.conf`).
- **Dashboards**: open `https://netdata-prod.snadstudio.com` (after Cloudflare Tunnel setup).

### 3. Cloudflare Tunnel (`cloudflared`)

- **Install**: handled by bootstrap scripts.
- **One-time human step**: `cloudflared tunnel login` (opens browser to authorize the tunnel against the Cloudflare account that owns `snadstudio.com`). Documented in the handoff.txt that each bootstrap script generates.
- **Routing**: tunnel exposes `127.0.0.1:19999` (Netdata) as `https://netdata-prod.snadstudio.com` (or `-stage` for staging).
- **Access control**: enable Cloudflare Access on the hostname so only your email can view Netdata. Free.
- **Why not just SSH-tunnel?** SSH-tunnels work fine but every team member who needs to look at metrics has to SSH first. Cloudflare Access lets you (and any future teammate) view in browser with email-gated SSO.

### 4. Better Stack Uptime

- **Account**: `betterstack.com` - sign up with `ops@nidlo.app` or your personal email; team members invited later.
- **Free tier**: 10 monitors, 3-minute check interval, alerts via email + Slack/Discord webhook.
- **Monitors to create** (use 6 of the 10):

| Name | URL | Expected status |
|---|---|---|
| warp-production | `https://warp.snadstudio.com/up` | 200 |
| warp-staging | `https://warp-stage.snadstudio.com/up` | 200 |
| fitscan-production | `https://fitscan.snadstudio.com/api/v1/health` | 200 |
| fitscan-staging | `https://fitscan-stage.snadstudio.com/api/v1/health` | 200 |
| weft-production | `https://nidlo.snadstudio.com` | 200 |
| reverb-production | `https://warp.snadstudio.com/app/<REVERB_APP_KEY>` (with WebSocket upgrade headers) | 101 |

- **Alerts**: Slack `#nidlo-incidents` + email. Threshold: 2 consecutive failures (avoids flapping).

### 5. Better Stack Logs

- **Install**: handled by bootstrap scripts (Vector agent). Gated by `INSTALL_LOG_AGENT=yes` (default yes for production, no for staging - staging logs less critical).
- **Pipes**: journald (`fitscan-production`, `fitscan-production-worker`, `nginx`, `php8.4-fpm`, `nidlo-reverb-production`) + Laravel log file (`/var/www/nidlo/warp-production/storage/logs/laravel.log`).
- **Free tier**: 1 GB/day, 7-day retention. Our scale: ~200 MB/day estimated.
- **Search**: regex + structured field filters in the Better Stack browser UI.
- **Alerts on log patterns**: e.g. "alert if `[error]` appears > 5 times in 1 min". Configured in Better Stack UI.

### 6. Healthchecks.io

- **Account**: `healthchecks.io`, free tier 20 checks.
- **Use cases**:
  - Laravel scheduler (`schedule:run` every minute) pings a URL each run.
  - Celery beat in fitscan (every 5 min for ML cache refresh) pings a URL.
  - Daily backup cron pings a URL.
  - Anything that should run on a schedule.
- **Setup**: create a check in healthchecks.io, get a UUID URL, add `curl -fsS --retry 3 https://hc-ping.com/<uuid>` to the cron / scheduler step. If it doesn't ping in for >2x the period, healthchecks.io emails + Slack-pings you.

---

## Where each dashboard lives

```
┌─────────────────────────────────────────────────────────────────────┐
│ Real human's daily check (login once per day):                      │
│   1. https://nidlo.snadstudio.com  ── eyeball it loads              │
│   2. betterstack.com               ── all monitors green?           │
│   3. sentry.io                     ── any new red errors today?     │
│                                                                     │
│ When something seems off:                                           │
│   4. https://netdata-prod.snadstudio.com  ── CPU/RAM spike?         │
│   5. betterstack.com → Logs                ── what was logged?      │
└─────────────────────────────────────────────────────────────────────┘
```

---

## Alert routing

```
                                ┌─────────────────┐
   Production error  ──────►   │  Slack          │
   Uptime monitor down  ──►    │  #nidlo-        │  ──► your phone
   Log pattern match  ────►    │  incidents      │      (Slack mobile)
   Healthchecks miss  ────►    └─────────────────┘
                                ┌─────────────────┐
   Sentry alert  ──────────►   │  Email          │  ──► your inbox
                                │  ops@nidlo.app  │
                                └─────────────────┘
```

All alert thresholds default to "alert me, then I decide what to do". No auto-remediation.

---

## Cost ceiling

This entire stack is **$0/month** at our scale. The breakpoints where each tool would push us into paid:

| Tool | Free-tier breakpoint | First paid tier |
|---|---|---|
| Sentry | 5k errors/mo | $26/mo for 50k errors |
| Better Stack | 10 monitors, 1GB logs/day | $25/mo for 100 monitors, 30GB logs |
| Netdata | Single-node forever-free | $0 - only goes paid for multi-node fleet management |
| Cloudflare Tunnel | Unlimited free | $0 - only Zero Trust at scale is paid |
| Healthchecks.io | 20 checks free | $5/mo for 1k checks |

For our private-beta scale (~50 designers, ~500 clients), we're at <10% of every limit. Not a concern until we 10x.

---

## Adding a new tool

When you want to wire a new monitoring tool:

1. Decide what question it answers that NONE of the above answer (the table at the top should rule out duplicates).
2. Check free-tier ceiling vs. our projected usage in 12 months - don't pick a tool that'll force us into paid within a year.
3. Add a new row to the stack table above.
4. If it needs server-side install, add a step to `bootstrap-warp.sh` and/or `bootstrap-fitscan.sh` (gated by `INSTALL_<TOOL>=yes` env var). Default-yes for production, default-no for staging unless it's also useful there.
5. Update [server-split-migration.md](./server-split-migration.md) if the tool needs migration steps when we split servers.

---

## See also

- [deploy-runbook.md](./deploy-runbook.md) - Phase I (Observability) walks through the install steps in order.
- [server-split-migration.md](./server-split-migration.md) - what happens to each tool when we move from co-tenant to split-host.
- [scripts/bootstrap/README.md](../scripts/bootstrap/README.md) - bootstrap scripts run on a fresh VPS to set most of this up automatically.
