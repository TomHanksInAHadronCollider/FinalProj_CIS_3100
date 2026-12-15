#!/usr/bin/env bash
# End-to-end smoke test against a running instance (local or Cloud Run).
#   bash scripts/smoke_test.sh                                  # http://localhost:8080
#   bash scripts/smoke_test.sh https://app-processor-xxxx.run.app
set -euo pipefail
BASE="${1:-http://localhost:8080}"
S="$(cd "$(dirname "$0")/.." && pwd)/samples"

echo "health:"; curl -fsS "${BASE}/healthz.php"; echo

up() { curl -sS -w "  -> HTTP %{http_code}\n" -F "asset=@$1" -F "service=$2" "${BASE}/upload.php"; }
echo "uploads (expect 202):"
up "${S}/sunny-kitchen-window.png"   media-insights
up "${S}/home-inspection-report.pdf" disclosure-digest
up "${S}/open-house-voice-memo.wav"  showing-notes
up "${S}/sunny-kitchen-window.png"   listing-copywriter
echo "expected rejections (415 unsupported type, 422 wrong file for the service):"
up "${S}/notes.txt"                  media-insights || true
up "${S}/home-inspection-report.pdf" photo-qa || true

echo "waiting for the worker..."
for _ in $(seq 1 60); do
  pending=$(curl -fsS "${BASE}/status.php" | php -r '$c=json_decode(stream_get_contents(STDIN),true)["counts"]; echo ($c["PENDING"]??0)+($c["PROCESSING"]??0)+($c["UPLOADING"]??0);')
  [[ "${pending}" == "0" ]] && break
  sleep 3
done
curl -fsS "${BASE}/status.php" | php -r 'echo json_encode(json_decode(stream_get_contents(STDIN),true)["counts"]),"\n";'

show() { php -r 'foreach (json_decode(stream_get_contents(STDIN),true)["results"] as $r) printf("  %.3f  %-20s %s\n", $r["similarity"], $r["service"], $r["title"]);'; }
echo "semantic search 'roof leak inspection':"
curl -fsS -F "q=roof leak inspection" -F "mode=text" "${BASE}/search.php" | show
echo "search by image:"
curl -fsS -F "query_image=@${S}/sunny-kitchen-window.png" "${BASE}/search.php" | show
echo "usage metering:"; curl -fsS "${BASE}/stats.php"; echo
