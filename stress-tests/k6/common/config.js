// Base configuration: hosts, env switches, default thresholds.
// All scenario + profile scripts import from here so we have one place
// to swap staging→prod (we won't ever target prod from this harness; see
// the safety guard below).

const ENV = __ENV.NIDLO_ENV || 'staging';

// Every URL is overridable per-env via env vars so the harness works
// against the current transitional hostnames (warp-stage.snadstudio.com)
// AND the future nidlo.app hostnames without code changes. The defaults
// below reflect the FUTURE state; override via .env.staging while the
// snadstudio.com domain is still in use.
const HOSTS = {
  staging: {
    api: __ENV.STAGING_API_URL || 'https://api.staging.nidlo.app',
    fitscan: __ENV.STAGING_FITSCAN_URL || 'https://fitscan.staging.nidlo.app',
    frontend: __ENV.STAGING_FRONTEND_URL || 'https://staging.nidlo.app',
  },
  local: {
    api: __ENV.LOCAL_API_URL || 'http://localhost:8000',
    fitscan: __ENV.LOCAL_FITSCAN_URL || 'http://localhost:8001',
    frontend: __ENV.LOCAL_FRONTEND_URL || 'http://localhost:3000',
  },
};

if (!HOSTS[ENV]) {
  throw new Error(`Unknown NIDLO_ENV=${ENV}. Use 'staging' or 'local'.`);
}

// Hard safety: refuse to ever target production hostnames. The whole point
// of this harness is to NOT load-test production. If someone exports
// NIDLO_ENV=production by mistake, fail fast.
const PROD_HOSTNAMES = ['api.nidlo.app', 'fitscan.nidlo.app', 'nidlo.app'];
for (const host of Object.values(HOSTS[ENV])) {
  for (const prod of PROD_HOSTNAMES) {
    if (host.includes(prod) && !host.includes('staging')) {
      throw new Error(
        `Refusing to target production hostname '${host}'. Stress tests run against staging only.`
      );
    }
  }
}

export const BASE = HOSTS[ENV];

// Auth: a Sanctum personal access token issued by scripts/seed-staging.sh
// against the staging warp box. Passed in via env var so it never lands
// in git history.
export const SANCTUM_TOKEN = __ENV.SANCTUM_TOKEN || '';
export const FITSCAN_API_KEY = __ENV.FITSCAN_API_KEY || '';

// Default thresholds - re-used across profiles. Profiles can override with
// stricter values; CI gating happens at the profile level.
//
// Each threshold has a one-line rationale:
export const THRESHOLDS = {
  // p95 latency budget for HTTP. 800ms keeps the UX feeling snappy.
  'http_req_duration': ['p(95)<800'],

  // Error budget. Anything above 1% means real users would see failures.
  'http_req_failed':   ['rate<0.01'],

  // Per-scenario tags let us drill into where latency lives.
  'http_req_duration{scenario:discovery}': ['p(95)<400'],   // anon GraphQL reads are cheap
  'http_req_duration{scenario:auth}':      ['p(95)<1200'],  // SMS-throttle + DB
  'http_req_duration{scenario:order}':     ['p(95)<1500'],  // writes + cascading effects
  'http_req_duration{scenario:bodyscan}':  ['p(95)<5000'],  // multipart upload + auth check
  'http_req_duration{scenario:payment}':   ['p(95)<2000'],  // hits Moolre/Paystack in dev mode
};

// Shared headers - JSON for GraphQL, Bearer if we have a token.
export function gqlHeaders() {
  const h = {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  };
  if (SANCTUM_TOKEN) {
    h['Authorization'] = `Bearer ${SANCTUM_TOKEN}`;
  }
  return h;
}

export function fitscanHeaders() {
  const h = {};
  if (FITSCAN_API_KEY) {
    h['X-API-Key'] = FITSCAN_API_KEY;
  }
  return h;
}

// Tag helper - every request gets a `scenario` tag so per-scenario thresholds
// + result-set filters work in the k6 summary.
export const scenarioTag = (name) => ({ tags: { scenario: name } });
