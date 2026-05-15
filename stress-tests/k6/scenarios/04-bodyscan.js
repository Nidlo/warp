// Scenario 4 - body-scan upload to fitscan.
//
// POST /api/v1/measure with a multipart body: image + height_cm.
//
// Important: stress testing the real measurement pipeline would back up
// fitscan instantly (each scan takes 20-30s of PyTorch). We're NOT
// testing measurement quality here - we're testing the auth + form
// parsing + queue-intake path. Most calls will return 422 ("invalid
// image" or "not a pose"), which is fine - auth passed and the form
// was accepted.
//
// To actually test end-to-end measurement throughput, run a separate
// long-burn test with `--vus 2 --duration 30m` and accept the latency
// will be dominated by ML inference.

import http from 'k6/http';
import { check } from 'k6';
import { BASE, fitscanHeaders, FITSCAN_API_KEY, scenarioTag } from '../common/config.js';

// Bodyscan can be opted out via SKIP_BODYSCAN=true. This is the right
// move when running from outside the staging VPS - Fitscan binds to
// loopback (FITSCAN_URL=http://127.0.0.1:8000 on warp) and isn't
// reachable from the public internet. To include this scenario, run k6
// FROM the staging box itself or expose Fitscan via a public subdomain.
const SKIP_BODYSCAN = __ENV.SKIP_BODYSCAN === 'true' || !FITSCAN_API_KEY;

// Load the test image once at module init - k6 caches the file globally
// across VUs so we don't re-read per-request. Path is relative to where
// k6 is invoked from (project root) - scripts/run.sh handles cwd.
const SAMPLE_IMAGE = SKIP_BODYSCAN ? null : open('./k6/fixtures/body-scan-sample.jpg', 'b');

export default function bodyscan() {
  if (SKIP_BODYSCAN) {
    // Silent no-op. Metrics will show 0 iterations for the bodyscan
    // scenario; threshold for {scenario:bodyscan} won't trigger.
    return;
  }

  const payload = {
    image: http.file(SAMPLE_IMAGE, 'body-scan-sample.jpg', 'image/jpeg'),
    height_cm: '175',
  };

  const res = http.post(`${BASE.fitscan}/api/v1/measure`, payload, {
    headers: fitscanHeaders(),
    ...scenarioTag('bodyscan'),
    timeout: '30s',
  });

  // Acceptable: 200 (real measurement returned - unlikely with the
  // stand-in image), or 422 (auth passed, image rejected as not-a-pose
  // / not-decodable). Treat 401/403/429/5xx as failures.
  check(res, {
    'bodyscan: auth passed (not 401)': (r) => r.status !== 401 && r.status !== 403,
    'bodyscan: not rate-limited (not 429)': (r) => r.status !== 429,
    'bodyscan: not server error': (r) => r.status < 500,
  }, { scenario: 'bodyscan' });
}
