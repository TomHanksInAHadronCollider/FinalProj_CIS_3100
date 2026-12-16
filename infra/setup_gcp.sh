#!/usr/bin/env bash
# One-shot (and re-runnable) Google Cloud setup for the Smart Asset Platform.
# PHP edition. Run from the repository root in Google Cloud Shell:
#
#   gcloud config set project YOUR_PROJECT_ID
#   bash infra/setup_gcp.sh
#
# Creates: APIs, Artifact Registry, GCS bucket, Cloud SQL (Postgres 16 +
# pgvector), DB password in Secret Manager, least-privilege service accounts,
# Pub/Sub topic + dead-letter topic + GCS notification, the first Cloud Build
# deploy of both Cloud Run services, and the authenticated push subscription.
set -euo pipefail

PROJECT_ID="${PROJECT_ID:-$(gcloud config get-value project 2>/dev/null)}"
REGION="${REGION:-us-central1}"
REPO="smart-asset-repo"
SQL_INSTANCE="smart-asset-db"
DB_NAME="smart_assets"
DB_USER="app_user"
BUCKET="${PROJECT_ID}-smart-assets"
TOPIC="asset-upload-topic"
DLQ_TOPIC="asset-upload-dlq"
SUB="asset-worker-sub"

if [[ -z "${PROJECT_ID}" ]]; then
  echo "No project set. Run: gcloud config set project YOUR_PROJECT_ID" >&2
  exit 1
fi
gcloud config set project "${PROJECT_ID}" >/dev/null
PROJECT_NUMBER="$(gcloud projects describe "${PROJECT_ID}" --format='value(projectNumber)')"

WEB_SA="asset-web-sa@${PROJECT_ID}.iam.gserviceaccount.com"
PIPE_SA="asset-pipeline-sa@${PROJECT_ID}.iam.gserviceaccount.com"
PUSH_SA="asset-pubsub-push@${PROJECT_ID}.iam.gserviceaccount.com"
DEPLOY_SA="cloudbuild-deployer@${PROJECT_ID}.iam.gserviceaccount.com"
PUBSUB_AGENT="service-${PROJECT_NUMBER}@gcp-sa-pubsub.iam.gserviceaccount.com"

step() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
quiet() { "$@" >/dev/null; }
# New Google-managed service agents can take a minute or two to exist after
# first use; retry instead of failing on "Service account ... does not exist".
retry() {
  local n=1
  until "$@"; do
    if (( n >= 8 )); then return 1; fi
    echo "  (Google service account still being created; retrying in 20s, attempt $((n + 1))/8)"
    sleep 20
    n=$((n + 1))
  done
}
proj_role() {
  quiet gcloud projects add-iam-policy-binding "${PROJECT_ID}" \
    --member="serviceAccount:$1" --role="$2" --condition=None --quiet
}

step "Project ${PROJECT_ID} (${PROJECT_NUMBER}), region ${REGION}"

step "Enabling APIs (1-2 minutes)"
gcloud services enable \
  run.googleapis.com cloudbuild.googleapis.com artifactregistry.googleapis.com \
  sqladmin.googleapis.com pubsub.googleapis.com storage.googleapis.com \
  aiplatform.googleapis.com secretmanager.googleapis.com iam.googleapis.com \
  iamcredentials.googleapis.com

step "Artifact Registry repository: ${REPO}"
gcloud artifacts repositories describe "${REPO}" --location="${REGION}" >/dev/null 2>&1 || \
  gcloud artifacts repositories create "${REPO}" --repository-format=docker \
    --location="${REGION}" --description="Smart Asset Platform images"

step "Storage bucket: gs://${BUCKET} (private)"
gcloud storage buckets describe "gs://${BUCKET}" >/dev/null 2>&1 || \
  gcloud storage buckets create "gs://${BUCKET}" --location="${REGION}" \
    --uniform-bucket-level-access --public-access-prevention

step "Cloud SQL instance: ${SQL_INSTANCE} (first run takes ~10 minutes)"
if ! gcloud sql instances describe "${SQL_INSTANCE}" >/dev/null 2>&1; then
  gcloud sql instances create "${SQL_INSTANCE}" \
    --database-version=POSTGRES_16 --edition=ENTERPRISE --tier=db-f1-micro \
    --region="${REGION}" --storage-size=10GB --storage-auto-increase
fi
gcloud sql databases describe "${DB_NAME}" --instance="${SQL_INSTANCE}" >/dev/null 2>&1 || \
  gcloud sql databases create "${DB_NAME}" --instance="${SQL_INSTANCE}"

step "Database user + password in Secret Manager (generated, never printed)"
if ! gcloud secrets describe db-password >/dev/null 2>&1; then
  DB_PASS="$(openssl rand -base64 48 | tr -dc 'A-Za-z0-9' | head -c 32)"
  printf '%s' "${DB_PASS}" | gcloud secrets create db-password --data-file=- --replication-policy=automatic
  unset DB_PASS
fi
if ! gcloud sql users list --instance="${SQL_INSTANCE}" --format='value(name)' | grep -qx "${DB_USER}"; then
  gcloud sql users create "${DB_USER}" --instance="${SQL_INSTANCE}" \
    --password="$(gcloud secrets versions access latest --secret=db-password)"
fi

step "Service accounts (one identity per workload)"
create_sa() {
  gcloud iam service-accounts describe "$1@${PROJECT_ID}.iam.gserviceaccount.com" >/dev/null 2>&1 || \
    gcloud iam service-accounts create "$1" --display-name="$2"
}
create_sa asset-web-sa        "Smart Asset web tier (app-processor)"
create_sa asset-pipeline-sa   "Smart Asset AI pipeline (ai-worker)"
create_sa asset-pubsub-push   "Pub/Sub push identity that may invoke ai-worker"
create_sa cloudbuild-deployer "Cloud Build CI/CD deployer"
sleep 15  # let new service accounts propagate before binding roles

step "IAM: least-privilege bindings"
# app-processor: write/read/delete objects in ONE bucket, connect to SQL, call Vertex for search embeddings
quiet gcloud storage buckets add-iam-policy-binding "gs://${BUCKET}" --member="serviceAccount:${WEB_SA}" --role=roles/storage.objectUser
proj_role "${WEB_SA}" roles/cloudsql.client
proj_role "${WEB_SA}" roles/aiplatform.user
# ai-worker: read-only on the bucket, connect to SQL, call Vertex AI
quiet gcloud storage buckets add-iam-policy-binding "gs://${BUCKET}" --member="serviceAccount:${PIPE_SA}" --role=roles/storage.objectViewer
proj_role "${PIPE_SA}" roles/cloudsql.client
proj_role "${PIPE_SA}" roles/aiplatform.user
# both may read exactly one secret
for sa in "${WEB_SA}" "${PIPE_SA}"; do
  quiet gcloud secrets add-iam-policy-binding db-password --member="serviceAccount:${sa}" --role=roles/secretmanager.secretAccessor
done
# CI/CD deployer: push images to one repo, deploy Cloud Run, act as the two runtime SAs only
proj_role "${DEPLOY_SA}" roles/run.admin
proj_role "${DEPLOY_SA}" roles/logging.logWriter
quiet gcloud artifacts repositories add-iam-policy-binding "${REPO}" --location="${REGION}" \
  --member="serviceAccount:${DEPLOY_SA}" --role=roles/artifactregistry.writer
for sa in "${WEB_SA}" "${PIPE_SA}"; do
  quiet gcloud iam service-accounts add-iam-policy-binding "${sa}" \
    --member="serviceAccount:${DEPLOY_SA}" --role=roles/iam.serviceAccountUser
done
gcloud storage buckets describe "gs://${PROJECT_ID}_cloudbuild" >/dev/null 2>&1 || \
  gcloud storage buckets create "gs://${PROJECT_ID}_cloudbuild" --location="${REGION}" --uniform-bucket-level-access
quiet gcloud storage buckets add-iam-policy-binding "gs://${PROJECT_ID}_cloudbuild" \
  --member="serviceAccount:${DEPLOY_SA}" --role=roles/storage.objectViewer

step "Pub/Sub: topic, dead-letter topic, GCS -> Pub/Sub notification"
gcloud pubsub topics describe "${TOPIC}" >/dev/null 2>&1 || gcloud pubsub topics create "${TOPIC}"
gcloud pubsub topics describe "${DLQ_TOPIC}" >/dev/null 2>&1 || gcloud pubsub topics create "${DLQ_TOPIC}"
gcloud pubsub subscriptions describe "${DLQ_TOPIC}-hold" >/dev/null 2>&1 || \
  gcloud pubsub subscriptions create "${DLQ_TOPIC}-hold" --topic="${DLQ_TOPIC}" --message-retention-duration=7d
GCS_AGENT="$(gcloud storage service-agent --project="${PROJECT_ID}")"
# The storage service agent is only created on first use, so create the
# notification FIRST (that creates the agent), then make sure it can publish.
has_notification() {
  gcloud storage buckets notifications list "gs://${BUCKET}" --format='value(topic)' 2>/dev/null | grep -q "/topics/${TOPIC}$"
}
# Create once; never retry blindly (a create can succeed and still report an
# error, and every retry would add a duplicate notification).
if ! has_notification; then
  gcloud storage buckets notifications create "gs://${BUCKET}" --topic="${TOPIC}" \
    --event-types=OBJECT_FINALIZE --payload-format=json --object-prefix=uploads/ \
    || has_notification \
    || { echo "Could not create the bucket notification; re-run this script in a minute." >&2; exit 1; }
fi
# Creating the notification already grants this when it succeeds, so a failure
# here (agent not yet visible to IAM) is not fatal.
retry quiet gcloud pubsub topics add-iam-policy-binding "${TOPIC}" --member="serviceAccount:${GCS_AGENT}" --role=roles/pubsub.publisher \
  || echo "  (skipped: the bucket notification already has publish access)"

step "First build + deploy through Cloud Build (5-10 minutes)"
gcloud builds submit --config cloudbuild.yaml \
  --service-account="projects/${PROJECT_ID}/serviceAccounts/${DEPLOY_SA}" \
  --gcs-source-staging-dir="gs://${PROJECT_ID}_cloudbuild/source" \
  --substitutions="_REGION=${REGION}"

step "Authenticated push subscription -> ai-worker"
gcloud beta services identity create --service=pubsub.googleapis.com >/dev/null 2>&1 || true
WORKER_URL="$(gcloud run services describe ai-worker --region="${REGION}" --format='value(status.url)')"
quiet gcloud run services add-iam-policy-binding ai-worker --region="${REGION}" \
  --member="serviceAccount:${PUSH_SA}" --role=roles/run.invoker
retry quiet gcloud iam service-accounts add-iam-policy-binding "${PUSH_SA}" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/iam.serviceAccountTokenCreator
retry quiet gcloud pubsub topics add-iam-policy-binding "${DLQ_TOPIC}" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.publisher
if gcloud pubsub subscriptions describe "${SUB}" >/dev/null 2>&1; then
  gcloud pubsub subscriptions update "${SUB}" --push-endpoint="${WORKER_URL}/worker.php" \
    --push-auth-service-account="${PUSH_SA}" --push-auth-token-audience="${WORKER_URL}"
else
  gcloud pubsub subscriptions create "${SUB}" --topic="${TOPIC}" \
    --push-endpoint="${WORKER_URL}/worker.php" \
    --push-auth-service-account="${PUSH_SA}" --push-auth-token-audience="${WORKER_URL}" \
    --ack-deadline=600 --min-retry-delay=10s --max-retry-delay=600s \
    --dead-letter-topic="${DLQ_TOPIC}" --max-delivery-attempts=5
fi
retry quiet gcloud pubsub subscriptions add-iam-policy-binding "${SUB}" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.subscriber

APP_URL="$(gcloud run services describe app-processor --region="${REGION}" --format='value(status.url)')"
step "Done"
echo "Live app (submit this URL):  ${APP_URL}"
echo "ai-worker (private):         ${WORKER_URL}"
echo "Next: connect GitHub in Cloud Build > Triggers so pushes to main redeploy (README, 'CI/CD')."
