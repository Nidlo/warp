# Nidlo stress-test harness — flow diagram

## Top-level architecture

```text
                ┌──────────────────────────────────────┐
                │  k6 runner (your laptop / CI)        │
                │  - reads .env.staging (token + key)  │
                │  - loads profile (smoke or load)     │
                │  - dispatches 5 scenarios in parallel│
                └──────────────────┬───────────────────┘
                                   │ HTTPS
        ┌──────────────────────────┼──────────────────────────┐
        │                          │                          │
        ▼                          ▼                          ▼
┌───────────────────┐   ┌─────────────────────┐   ┌─────────────────────┐
│ api.staging       │   │ fitscan.staging     │   │ staging.nidlo.app   │
│ .nidlo.app        │   │ .nidlo.app          │   │ (Vercel — NOT       │
│                   │   │                     │   │  load-tested by     │
│ warp / Laravel    │   │ FastAPI + uvicorn   │   │  this harness)      │
│ Lighthouse GQL    │   │ /api/v1/measure     │   │                     │
└─────────┬─────────┘   └──────────┬──────────┘   └─────────────────────┘
          │                        │
   ┌──────┴───────┐                │
   ▼              ▼                ▼
┌────────┐  ┌──────────┐    ┌─────────────────┐
│ Postgres│ │ Redis    │    │ Postgres        │
│ nidlo_  │ │ (cache + │    │ fitscan         │
│ staging │ │ sessions)│    │ (api keys +     │
└────────┘  └──────────┘    │  measurements)  │
                            └─────────────────┘
```

## Scenario → endpoint matrix

| # | Scenario      | Method   | Endpoint                          | Auth                  | Stresses |
|---|---------------|----------|-----------------------------------|-----------------------|----------|
| 1 | discovery     | POST     | `/graphql` (anon queries)         | none                  | DB read perf, GraphQL parse, cache effectiveness |
| 2 | auth          | POST     | `/graphql` (requestOtp)           | none                  | OTP rate-limiter (BE-H7), Redis throttle store |
| 3 | order         | POST     | `/graphql` (createOrder)          | Sanctum Bearer        | DB writes, Eloquent observers, audit logging |
| 4 | bodyscan      | POST     | `/api/v1/measure` (multipart)     | `X-API-Key`           | Upload bandwidth, fitscan auth + queue intake |
| 5 | payment       | POST     | `/graphql` (initiatePayment)      | Sanctum Bearer        | External provider fallback path (Moolre → Paystack) |

## Smoke profile — per-scenario VUs over time

```text
VUs
 3 │ ████████████████  discovery
 2 │
 1 │ ████████████████  auth
   │ ████████████████  order
   │ ████████████████  bodyscan
   │ ████████████████  payment
 0 └────────────────────► time
   0s              30s
```

Total: 7 concurrent VUs for 30 seconds. Cheap. Run after every staging deploy.

## Load profile — ramping over 5min 30s

```text
VUs (total across all scenarios)
50 │              ████████████████
   │           ███
   │        ███
25 │     ███                       ███
   │  ██                              ██
   │██                                  ██
 0 └─────────────────────────────────────► time
   0s   1m              5m            5m30s
   └─ramp─┘└─────hold─────┘└─drain─┘
```

Distribution at peak:
- 35 VUs on discovery (70%)
- 7 VUs on auth (15%)
- 2 VUs on order (5%)
- 2 VUs on bodyscan (5%)
- 2 VUs on payment (5%)

## Result interpretation cheat-sheet

| Metric                           | Where to look       | Green | Yellow      | Red    |
|----------------------------------|---------------------|-------|-------------|--------|
| `http_req_duration` p95          | Overall summary     | <800ms| 800-1500ms  | >1500ms|
| `http_req_failed` rate           | Overall summary     | <0.5% | 0.5-1%      | >1%    |
| `http_req_duration{scenario:bodyscan}` p95 | Tagged trend | <5s   | 5-8s        | >8s    |
| `iterations` per scenario        | Per-scenario summary| Match expected throughput | Lower | Much lower |
| `vus_max` reached                | Overall summary     | Hit target | Below target | Far below |

If any threshold from `k6/common/config.js` is violated, the run exits with code 99 (k6's threshold-failure code). CI can gate on that.
