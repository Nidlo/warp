// Profile: load
// Purpose: typical load characterization. Ramp 0 → 50 VUs over 1 min,
// hold for 4 min, ramp down over 30s. Run manually (not in CI — it's
// expensive in fitscan GPU time + Moolre/Paystack test-tier quota).
//
// Run:  ./scripts/run.sh load
//
// Distribution mirrors realistic prod traffic mix:
//   - 70% of VUs on discovery (anon browsing)
//   - 15% on auth (OTP requests)
//   - 5% on order creation
//   - 5% on body scan
//   - 5% on payment initiation
//
// Adjust the per-scenario `vus` numbers below to match where you want
// to apply pressure.

import { THRESHOLDS } from '../common/config.js';
import discovery from '../scenarios/01-discovery.js';
import auth      from '../scenarios/02-auth.js';
import order     from '../scenarios/03-order.js';
import bodyscan  from '../scenarios/04-bodyscan.js';
import payment   from '../scenarios/05-payment.js';

const STAGES = [
  { duration: '1m', target: 50 },    // ramp up
  { duration: '4m', target: 50 },    // hold
  { duration: '30s', target: 0 },    // ramp down
];

export const options = {
  scenarios: {
    discovery: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: STAGES.map(s => ({ ...s, target: Math.floor(s.target * 0.70) })),
      exec: 'discovery',
      tags: { scenario: 'discovery' },
    },
    auth: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: STAGES.map(s => ({ ...s, target: Math.floor(s.target * 0.15) })),
      exec: 'auth',
      tags: { scenario: 'auth' },
    },
    order: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: STAGES.map(s => ({ ...s, target: Math.max(1, Math.floor(s.target * 0.05)) })),
      exec: 'order',
      tags: { scenario: 'order' },
    },
    bodyscan: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: STAGES.map(s => ({ ...s, target: Math.max(1, Math.floor(s.target * 0.05)) })),
      exec: 'bodyscan',
      tags: { scenario: 'bodyscan' },
    },
    payment: {
      executor: 'ramping-vus',
      startVUs: 0,
      stages: STAGES.map(s => ({ ...s, target: Math.max(1, Math.floor(s.target * 0.05)) })),
      exec: 'payment',
      tags: { scenario: 'payment' },
    },
  },
  thresholds: THRESHOLDS,

  // Make summary output noisier so we see per-scenario percentiles
  // without having to dump the JSON.
  summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
};

export { discovery, auth, order, bodyscan, payment };
