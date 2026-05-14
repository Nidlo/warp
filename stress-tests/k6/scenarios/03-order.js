// Scenario 3 — createOrder mutation.
//
// Requires a logged-in user (Sanctum bearer token). The token is issued
// by scripts/seed-staging.sh and passed via env SANCTUM_TOKEN.
//
// Prerequisites enforced at module-load time so a missing token fails
// fast at run start, not mid-VU:

import { check } from 'k6';
import { gqlPost } from '../common/auth.js';
import { SANCTUM_TOKEN } from '../common/config.js';
import { ORDER_BLUEPRINT, futureDeadline } from '../common/data.js';

if (!SANCTUM_TOKEN) {
  throw new Error(
    'SANCTUM_TOKEN env var is required for scenario 03-order. ' +
    'Run ./scripts/seed-staging.sh first, then re-run with SANCTUM_TOKEN=... in your env.'
  );
}

// Designer ID — passed in via env. seed-staging.sh prints one designer
// ID alongside the bearer token; export it before running.
const DESIGNER_ID = __ENV.STAGING_DESIGNER_ID || '';
if (!DESIGNER_ID) {
  throw new Error(
    'STAGING_DESIGNER_ID env var is required for scenario 03-order. ' +
    'seed-staging.sh prints one — export it before running.'
  );
}

const MUT_CREATE_ORDER = `
  mutation CreateOrder($input: CreateOrderInput!) {
    createOrder(input: $input) {
      id
      status
      designerId
    }
  }
`;

export default function createOrder() {
  const res = gqlPost(MUT_CREATE_ORDER, {
    input: {
      designerId: DESIGNER_ID,
      blueprint: ORDER_BLUEPRINT,
      budgetMin: 50000,   // 500 GHS in pesewas
      budgetMax: 150000,  // 1500 GHS in pesewas
      deadline: futureDeadline(),
      notes: 'k6 stress-test order — auto-generated, ignore.',
    },
  });

  check(res, {
    'order.create: HTTP 200':       (r) => r.status === 200,
    'order.create: order ID returned': (r) => {
      try { return r.json().data && r.json().data.createOrder && r.json().data.createOrder.id; }
      catch (e) { return false; }
    },
  }, { scenario: 'order' });
}
