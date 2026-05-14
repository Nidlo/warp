# Nidlo stress-test harness

End-to-end load + throughput tests for the Nidlo staging environment. Mimics the real user journey — anon browsing → phone OTP → order creation → body-scan upload → payment initiation — and reports p95 latency, error rate, and per-scenario throughput.

**Never** runs against production. There's a hard safety check in [`k6/common/config.js`](k6/common/config.js) that refuses to start if `BASE_URL` resolves to a non-staging Nidlo hostname.

## Why this exists

So we catch perf regressions on every commit before they reach real users. Add it to the post-deploy CI gate (run the `smoke` profile) and run `load` manually before any tagged release.

## What it tests

| # | Scenario      | What gets exercised                                                |
|---|---------------|--------------------------------------------------------------------|
| 1 | discovery     | Anon GraphQL: `designers`, `specializations`, `countries`          |
| 2 | auth          | `requestOtp` mutation (verifies the OTP rate-limiter holds)        |
| 3 | order         | `createOrder` mutation (logged-in path, DB writes)                 |
| 4 | bodyscan      | `POST /api/v1/measure` to fitscan (auth + multipart parsing)       |
| 5 | payment       | `initiatePayment` mutation (Moolre fallback → Paystack test-tier)  |

See [`DIAGRAM.md`](DIAGRAM.md) for the visual flow + scenario→endpoint matrix.

## What it does NOT test (yet)

- **Reverb WebSocket** subscriptions — separate harness, v2.
- **Browser-level Next.js loads** — needs Playwright, separate tool.
- **Production endpoints** — guarded out, never. Stress staging only.
- **Real OTP delivery via Arkesel** — `requestOtp` only; `verifyOtp` needs a test SMS intercept that doesn't exist yet.

## Quick start

```bash
# 1. Install k6 + generate the body-scan fixture (one-time)
./scripts/install-k6.sh

# 2. Seed staging with test users + an order, get the auth tokens
./scripts/seed-staging.sh
# → writes .env.staging with SANCTUM_TOKEN, STAGING_DESIGNER_ID, STAGING_ORDER_ID, FITSCAN_API_KEY

# 3. Run the smoke profile (30 seconds, light load)
./scripts/run.sh smoke

# 4. Or the load profile (5min 30s, ramps to 50 VUs)
./scripts/run.sh load
```

## Output

Each run drops a JSON summary in `k6/results/`. The filename includes a UTC timestamp so multiple runs accumulate for trending.

```bash
# Latest summary
ls -t k6/results/*.json | head -1

# p95 of the last smoke run
jq '.metrics.http_req_duration.values["p(95)"]' k6/results/smoke-*.json | tail -1

# Delta between two runs
A=k6/results/smoke-20260520T100000Z.json
B=k6/results/smoke-20260521T100000Z.json
jq -s '.[1].metrics.http_req_duration.values["p(95)"] - .[0].metrics.http_req_duration.values["p(95)"]' "$A" "$B"
```

## Thresholds (the pass/fail gates)

All defined in [`k6/common/config.js`](k6/common/config.js) and applied to every profile:

| Metric                                          | Limit       | Why |
|-------------------------------------------------|-------------|-----|
| `http_req_duration` p95                         | < 800 ms    | UX baseline — feels snappy below this |
| `http_req_failed` rate                          | < 1%        | Real users would see failures above this |
| `http_req_duration{scenario:discovery}` p95     | < 400 ms    | Anon reads are cached / cheap |
| `http_req_duration{scenario:auth}` p95          | < 1200 ms   | SMS-throttle + DB write |
| `http_req_duration{scenario:order}` p95         | < 1500 ms   | Writes + cascading observers |
| `http_req_duration{scenario:bodyscan}` p95      | < 5000 ms   | Upload + auth check (not measurement itself) |
| `http_req_duration{scenario:payment}` p95       | < 2000 ms   | Includes fallback to Paystack |

If any threshold is violated, k6 exits with code 99 → CI fails the gate.

## Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `SANCTUM_TOKEN env var is required` at start | seed-staging.sh hasn't run, OR `.env.staging` is stale | Re-run `./scripts/seed-staging.sh` |
| All scenarios get HTTP 401 | Sanctum token expired/revoked on staging | Re-run seed; the old token in `users_personal_access_tokens` may have been wiped |
| bodyscan fails with `Could not decode uploaded image` | Fixture JPEG corrupt | Re-run `./scripts/install-k6.sh` to regenerate |
| `Refusing to target production hostname` | Someone exported `NIDLO_ENV=production` or edited config.js | Revert. This harness must not hit prod. |
| Discovery scenario returns empty `designers` list | Staging DB has no designers | `seed-staging.sh` creates one; ensure it ran successfully |
| Wildly higher latency than expected | Contabo staging is small (Phase D of runbook). Don't compare with prod numbers. | Move staging to a prod-shaped box first (deploy runbook §E) |
| `429 Too Many Requests` from auth scenario | Hitting the BE-H7 per-phone limiter — that's a PASS, not a fail | Check: phone rotation in `data.js` should include 8+ entries |

## Adding new scenarios

1. Drop a new file in [`k6/scenarios/`](k6/scenarios/) following the pattern of the existing five — `export default function` is the entry point.
2. Add it to both profiles (`smoke.js` and `load.js`) — copy a scenario block, swap the `exec:` name + VU count.
3. Add a per-scenario threshold to `THRESHOLDS` in `common/config.js` with a one-line rationale.
4. Update [`DIAGRAM.md`](DIAGRAM.md)'s scenario→endpoint matrix.

## v2 backlog (intentionally out of scope here)

- **Reverb / WebSocket scenarios** — connect, subscribe to private channels, verify broadcast delivery under load.
- **Browser-level UI tests** — Playwright load, separate harness.
- **k6 cloud** — scheduled runs + dashboards in Grafana Cloud (free tier).
- **Spike / soak / stress profiles** — `spike.js` (sudden 200 VUs for 30s), `soak.js` (50 VUs for 2 hours), `stress.js` (ramp until thresholds break).
- **`verifyOtp` coverage** — requires a warp test-mode that bypasses Arkesel SMS for a designated test phone.
- **CI integration** — GitHub Actions workflow that runs `smoke` on every deploy to staging, fails the deploy if thresholds breach.

## Files

```
stress-tests/
├── README.md                  ← you are here
├── DIAGRAM.md                 ← visual flow + scenario matrix
├── .gitignore                 ← excludes results/ + .env.staging
├── k6/
│   ├── common/
│   │   ├── config.js          ← hosts, env switches, thresholds, prod-guard
│   │   ├── auth.js            ← Sanctum bearer + CSRF helpers
│   │   ├── checks.js          ← shared check helpers
│   │   └── data.js            ← test fixtures (phones, specializations, etc.)
│   ├── scenarios/
│   │   ├── 01-discovery.js    ← anon GraphQL reads
│   │   ├── 02-auth.js         ← requestOtp
│   │   ├── 03-order.js        ← createOrder
│   │   ├── 04-bodyscan.js     ← multipart upload to fitscan
│   │   └── 05-payment.js      ← initiatePayment
│   ├── profiles/
│   │   ├── smoke.js           ← 5 VUs × 30s — CI gate
│   │   └── load.js            ← ramp 0→50 VUs, hold 4m, drain 30s
│   └── fixtures/
│       └── body-scan-sample.jpg ← generated by install-k6.sh (not in git)
└── scripts/
    ├── install-k6.sh          ← installs k6 + generates fixture
    ├── seed-staging.sh        ← provisions test user/designer/order, mints Sanctum token
    └── run.sh                 ← wrapper: ./scripts/run.sh smoke|load
```
