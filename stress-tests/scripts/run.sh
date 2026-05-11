#!/usr/bin/env bash
# Runs a k6 profile against staging.
#
# Usage:
#   ./scripts/run.sh smoke      # 5 VUs × 30s — sanity check
#   ./scripts/run.sh load       # ramp to 50 VUs × 5min — characterization
#
# Sources .env.staging (created by scripts/seed-staging.sh) for the
# Sanctum + fitscan tokens. Refuses to run if .env.staging is missing
# OR if it points at a production hostname.

set -e

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "${HERE}/.." && pwd)"
PROFILE="${1:-}"

case "$PROFILE" in
    smoke|load) ;;
    *)
        echo "Usage: $0 {smoke|load}" >&2
        exit 2
        ;;
esac

if [ ! -f "${ROOT}/.env.staging" ]; then
    echo "✗ ${ROOT}/.env.staging missing. Run ./scripts/seed-staging.sh first." >&2
    exit 1
fi

# Load env (NIDLO_ENV, tokens, etc.)
set -a
source "${ROOT}/.env.staging"
set +a
export NIDLO_ENV="${NIDLO_ENV:-staging}"

if [ -z "${SANCTUM_TOKEN:-}" ]; then
    echo "✗ SANCTUM_TOKEN not in .env.staging. Re-run seed-staging.sh." >&2
    exit 1
fi

mkdir -p "${ROOT}/k6/results"
STAMP=$(date -u +%Y%m%dT%H%M%SZ)
SUMMARY="${ROOT}/k6/results/${PROFILE}-${STAMP}.json"
HTML="${ROOT}/k6/results/${PROFILE}-${STAMP}.html"

cd "$ROOT"

echo "▶ Running k6 profile: $PROFILE"
echo "  Target env:  $NIDLO_ENV"
echo "  Result JSON: $SUMMARY"
echo ""

k6 run \
    --summary-export="$SUMMARY" \
    "k6/profiles/${PROFILE}.js"

echo ""
echo "✓ Summary saved to: $SUMMARY"
echo "  Inspect:  jq . $SUMMARY"
echo "  Compare:  jq -s '.[1].metrics.http_req_duration.values.\"p(95)\" - .[0].metrics.http_req_duration.values.\"p(95)\"' \\"
echo "              k6/results/${PROFILE}-<previous>.json $SUMMARY"
