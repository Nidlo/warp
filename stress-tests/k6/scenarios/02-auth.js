// Scenario 2 - phone OTP request flow.
//
// We test `requestOtp` only - NOT `verifyOtp`. Reasoning:
//   - requestOtp is the rate-limited endpoint (3/hr/phone via the BE-H7
//     limiter). Hammering it tells us the per-phone backstop is working.
//   - verifyOtp needs the actual OTP code from SMS (or test-mode SMS
//     intercept), which doesn't exist in staging today. Adding it is a
//     warp change tracked separately.
//
// The test rotates through a small pool of staging phones (data.js) so
// we exercise the limiter on multiple keys, not just one.

import { check, sleep } from 'k6';
import { gqlPost } from '../common/auth.js';
import { TEST_PHONES, pick } from '../common/data.js';
import { scenarioTag } from '../common/config.js';

const MUT_REQUEST_OTP = `
  mutation RequestOtp($phone: String!) {
    requestOtp(phone: $phone) {
      success
      retryAfterSeconds
    }
  }
`;

export default function auth() {
  const phone = pick(TEST_PHONES);
  const res = gqlPost(MUT_REQUEST_OTP, { phone });

  // Acceptable outcomes:
  //   - HTTP 200 + success=true                  → fresh request
  //   - HTTP 200 + success=false + retryAfter>0 → rate-limited (BE-H7)
  //   - HTTP 429 (throttle directive hit)        → IP-level limiter
  // All three are EXPECTED behavior. We only flag HTTP 5xx as failures.
  check(res, {
    'auth.requestOtp: not 5xx': (r) => r.status < 500,
  }, { scenario: 'auth' });

  // Tiny sleep so we don't melt the limiter in one VU - real users wait
  // for the SMS to arrive (~5-10s).
  sleep(0.5);
}
