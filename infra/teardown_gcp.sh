#!/usr/bin/env bash
# Delete the billable resources after grading (Cloud SQL is the main cost).
# Run ONLY after your project has been graded. This permanently deletes data.
set -euo pipefail
PROJECT_ID="${PROJECT_ID:-$(gcloud config get-value project 2>/dev/null)}"
REGION="${REGION:-us-central1}"
read -r -p "Permanently delete Smart Asset resources in ${PROJECT_ID}? Type DELETE: " ok
[[ "${ok}" == "DELETE" ]] || { echo "Cancelled."; exit 1; }

gcloud run services delete app-processor --region="${REGION}" --quiet || true
gcloud run services delete ai-worker --region="${REGION}" --quiet || true
gcloud pubsub subscriptions delete asset-worker-sub --quiet || true
gcloud pubsub subscriptions delete asset-upload-dlq-hold --quiet || true
gcloud pubsub topics delete asset-upload-topic --quiet || true
gcloud pubsub topics delete asset-upload-dlq --quiet || true
gcloud sql instances delete smart-asset-db --quiet || true
gcloud storage rm -r "gs://${PROJECT_ID}-smart-assets" --quiet || true
gcloud artifacts repositories delete smart-asset-repo --location="${REGION}" --quiet || true
gcloud secrets delete db-password --quiet || true
echo "Done. Service accounts were kept (they cost nothing)."
