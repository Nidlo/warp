// Auth helpers. Two modes:
//
//   1. Sanctum personal access token (Bearer) — preferred for stress tests.
//      Skips the OTP dance entirely. Token issued by scripts/seed-staging.sh.
//      Pass via env: SANCTUM_TOKEN=...
//
//   2. SPA cookie + CSRF (mimics the browser exactly). Heavier; use only
//      when you want to load-test the Sanctum cookie path specifically.
//      Currently we don't — but the helper is here for v2.

import http from 'k6/http';
import { check } from 'k6';
import { BASE, gqlHeaders, scenarioTag } from './config.js';

// Browser-style: GET /sanctum/csrf-cookie, then send X-XSRF-TOKEN on
// the next request. Useful for testing the full Sanctum SPA flow.
// Returns the parsed XSRF token (URL-decoded) so callers can attach it
// to subsequent requests.
export function fetchCsrfToken() {
  const res = http.get(`${BASE.api}/sanctum/csrf-cookie`, scenarioTag('auth'));
  check(res, { 'csrf cookie fetched': (r) => r.status === 204 || r.status === 200 });

  const jar = http.cookieJar();
  const cookies = jar.cookiesForURL(BASE.api);
  const xsrf = cookies['XSRF-TOKEN'] && cookies['XSRF-TOKEN'][0];
  // Sanctum URL-encodes the cookie; we have to decode for the header.
  return xsrf ? decodeURIComponent(xsrf) : null;
}

// Bearer-token GraphQL POST. The 03/05 scenarios use this.
export function gqlPost(query, variables = {}) {
  return http.post(
    `${BASE.api}/graphql`,
    JSON.stringify({ query, variables }),
    { headers: gqlHeaders() }
  );
}
