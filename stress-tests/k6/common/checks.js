// Shared k6 check helpers. Centralizes assertion patterns so the
// scenarios stay terse.

import { check } from 'k6';

// Standard "did this HTTP call succeed?" check. Returns true/false so
// callers can short-circuit follow-up calls when the parent failed.
export function expectStatus(res, expected, name) {
  const ok = check(res, {
    [`${name}: status ${expected}`]: (r) => r.status === expected,
  });
  return ok;
}

// GraphQL responses can be 200 but carry an `errors` array. Treat that as
// a soft failure separate from HTTP. Useful for catching auth/permission
// regressions that don't show as HTTP 4xx.
export function expectGqlOk(res, name) {
  let body;
  try {
    body = res.json();
  } catch (e) {
    return check(res, {
      [`${name}: parseable JSON`]: () => false,
    });
  }
  return check(res, {
    [`${name}: HTTP 200`]: () => res.status === 200,
    [`${name}: no GraphQL errors`]: () => !body || !body.errors || body.errors.length === 0,
  });
}

// For 401s we EXPECT (e.g. negative auth checks in the discovery scenario
// where some queries are auth-only).
export function expectAuthRejection(res, name) {
  return check(res, {
    [`${name}: rejected with 401`]: (r) => r.status === 401 || r.status === 403,
  });
}
