// Scenario 5 - initiatePayment mutation.
//
// Hits warp's GraphQL initiatePayment. In staging:
//   - MOOLRE_* env vars are set to test placeholders, so MoolreService
//     will fail the upstream call → warp falls back to Paystack
//     (PaymentGatewayManager) → Paystack returns a test auth URL.
//   - We measure the FULL fallback path: that's the slow case in prod
//     when Moolre is degraded, so it's the worst-case latency we care
//     about.
//
// Requires:
//   - SANCTUM_TOKEN (a logged-in user)
//   - A pre-existing order ID. Seed-staging.sh creates one and prints it;
//     export STAGING_ORDER_ID before running.

import { check } from 'k6';
import { gqlPost } from '../common/auth.js';
import { SANCTUM_TOKEN } from '../common/config.js';

if (!SANCTUM_TOKEN) {
  throw new Error('SANCTUM_TOKEN env var is required for scenario 05-payment.');
}

const ORDER_ID = __ENV.STAGING_ORDER_ID || '';
if (!ORDER_ID) {
  throw new Error(
    'STAGING_ORDER_ID env var is required for scenario 05-payment. ' +
    'seed-staging.sh prints one - export it before running.'
  );
}

const MUT_INITIATE_PAYMENT = `
  mutation InitiatePayment($input: InitiatePaymentInput!) {
    initiatePayment(input: $input) {
      provider
      requiresOtp
      authorizationUrl
      reference
    }
  }
`;

export default function initiatePayment() {
  const res = gqlPost(MUT_INITIATE_PAYMENT, {
    input: {
      orderId: ORDER_ID,
      type: 'deposit',
      method: 'momo_mtn',
      callbackUrl: 'https://staging.nidlo.app/orders/' + ORDER_ID + '/pay/callback',
      phone: '+233200000000',  // test number, no real MoMo prompt sent in staging
    },
  });

  check(res, {
    'payment.initiate: HTTP 200':              (r) => r.status === 200,
    'payment.initiate: provider returned':     (r) => {
      try {
        const data = r.json().data;
        return data && data.initiatePayment && data.initiatePayment.provider;
      } catch (e) { return false; }
    },
    'payment.initiate: no GraphQL errors':     (r) => {
      try {
        const errs = r.json().errors;
        return !errs || errs.length === 0;
      } catch (e) { return false; }
    },
  }, { scenario: 'payment' });
}
