// Profile: smoke
// Purpose: post-deploy sanity check. Light load, all five scenarios,
// runs in 30 seconds. Use this as the CI gate after staging deploys.
//
// Run:  ./scripts/run.sh smoke

import { THRESHOLDS } from '../common/config.js';
import discovery from '../scenarios/01-discovery.js';
import auth      from '../scenarios/02-auth.js';
import order     from '../scenarios/03-order.js';
import bodyscan  from '../scenarios/04-bodyscan.js';
import payment   from '../scenarios/05-payment.js';

export const options = {
  scenarios: {
    discovery: {
      executor: 'constant-vus',
      vus: 3,
      duration: '30s',
      exec: 'discovery',
      tags: { scenario: 'discovery' },
    },
    auth: {
      executor: 'constant-vus',
      vus: 1,
      duration: '30s',
      exec: 'auth',
      tags: { scenario: 'auth' },
    },
    order: {
      executor: 'constant-vus',
      vus: 1,
      duration: '30s',
      exec: 'order',
      tags: { scenario: 'order' },
    },
    bodyscan: {
      executor: 'constant-vus',
      vus: 1,
      duration: '30s',
      exec: 'bodyscan',
      tags: { scenario: 'bodyscan' },
    },
    payment: {
      executor: 'constant-vus',
      vus: 1,
      duration: '30s',
      exec: 'payment',
      tags: { scenario: 'payment' },
    },
  },
  thresholds: THRESHOLDS,
};

// k6 needs named exports matching the `exec` field in each scenario.
export { discovery, auth, order, bodyscan, payment };
