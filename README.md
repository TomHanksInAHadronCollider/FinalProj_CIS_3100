# Smart Asset Platform: multimodal asset management (PHP · jQuery · Bootstrap · Google Cloud)

CIS3100 Final Project. Users upload media assets (images, PDFs, audio) to a Bootstrap 5 + jQuery dashboard. Two containerized PHP 8.3 microservices on Cloud Run store each file and process it asynchronously with Gemini on Vertex AI: visual tagging for images, summaries for PDFs, transcription for audio. Results are saved as structured JSON plus pgvector embeddings in Cloud SQL, so assets can be found by meaning, by appearance, and by example image.

**Extra credit:** *ListingLens for Real Estate*, a themed, priced product line on the same pipeline: Listing Copywriter, Listing Photo QA, Disclosure & Inspection Digest, and Showing Notes. See [Extra credit](#extra-credit-listinglens-for-real-estate).

---

## Architecture

```mermaid
flowchart LR
    U[Bootstrap + jQuery dashboard] -->|POST upload.php<br/>returns 202 at once| AP[app-processor<br/>PHP/Apache on Cloud Run, public]
    AP -->|uploads/&lt;id&gt;/file| GCS[(Cloud Storage<br/>private bucket)]
    AP -->|row: PENDING| SQL[(Cloud SQL Postgres 16<br/>+ pgvector HNSW)]
    GCS -->|OBJECT_FINALIZE| PS[[Pub/Sub<br/>asset-upload-topic]]
    PS -->|authenticated push| W[ai-worker<br/>worker.php on Cloud Run, private]
    PS -.->|after 5 failed deliveries| DLQ[[dead-letter topic]]
    W -->|Gemini 3.5 Flash + embeddings| V[Vertex AI]
    W -->|JSON + 768-d + 1408-d vectors| SQL
    AP -->|search.php: cosine similarity| SQL
```

| Piece | Role | Identity (least privilege) |
|---|---|---|
| `app-processor` | Dashboard (`index.php`), `upload.php`, `status.php`, `search.php`, rate limiting | `asset-web-sa`: object user on **one** bucket, Cloud SQL client, Vertex AI user, read **one** secret |
| `ai-worker` | `public/worker.php` (Pub/Sub push) · `local_poller.php` (local) · `AssetProcessor.php` | `asset-pipeline-sa`: object viewer on one bucket, Cloud SQL client, Vertex AI user, read one secret |
| Pub/Sub push | Calls the private worker | `asset-pubsub-push`: `run.invoker` on `ai-worker` only |
| Cloud Build | CI/CD | `cloudbuild-deployer`: push to one registry repo, deploy Cloud Run, act as the two runtime accounts only |

**One codebase, two modes (`ENV_MODE`):**

| | `LOCAL` (docker-compose) | `CLOUD` (Cloud Run) |
|---|---|---|
| Files | Shared volume `/var/www/html/storage/uploads` | GCS bucket `PROJECT-smart-assets` |
| Trigger | `local_poller.php` claims rows with `FOR UPDATE SKIP LOCKED` | GCS → Pub/Sub → push to `worker.php` |
| Database | `postgres-db` container (`pgvector/pgvector:pg16`) | Cloud SQL via unix socket `/cloudsql/...` |
| AI | `mock` (free, offline) or `vertex` via `docker-compose.vertex.yml` | Vertex AI |

---

## Rubric map

| Rubric item | Where |
|---|---|
| **Multi-stage builds (10)** | `*/Dockerfile`: stage 1 `composer:2` installs `vendor/`; stage 2 `php:8.3-apache` gets only `vendor/` + app code. Composer, git, zip and the libpq headers are not in the final image |
| **Non-root (5)** | `appuser` (UID 1000), `USER appuser`, Apache on port 8080 so no root is needed to bind; upload dir pre-owned so the named volume inherits permissions |
| **docker-compose (10)** | `docker-compose.yml`: `postgres-db` healthcheck + `depends_on: service_healthy`, named bridge network, shared volume with `:delegated`/`:cached`, `shm_size: 2gb`, `init.sql` auto-load, worker runs `local_poller.php` |
| **Zero synchronous blocking (10)** | `upload.php` returns **202** as soon as the file is stored; Gemini only ever runs in the worker; the dashboard polls `status.php` with jQuery |
| **Cloud Run (10)** | `cloudbuild.yaml` deploys both services, scale-to-zero |
| **Pub/Sub (5)** | GCS `OBJECT_FINALIZE` → topic → **authenticated** push subscription; `503` = retry with exponential backoff, dead-letter topic after 5 attempts; the atomic claim makes duplicate deliveries harmless |
| **Native Vertex AI SDK (10)** | `shared/AI.php`: `google/cloud-ai-platform` `PredictionServiceClient::generateContent()` for Gemini and `::predict()` for `gemini-embedding-001` (768-d) and `multimodalembedding@001` (1408-d) |
| **JSON → Cloud SQL (10)** | A response schema per service (`shared/Catalog.php`) is enforced through `GenerationConfig::setResponseSchema`. `AI::parseJson` + `AI::normalize` handle stray fences, chatter and bad types. The full payload goes in `extracted_metadata JSONB`, key fields in columns, and status is a `CHECK`-constrained state machine |
| **Zero hardcoded secrets + IAM (10)** | DB password generated into **Secret Manager** and injected with `--set-secrets`; local creds only in a gitignored `.env`; one service account per workload |
| **CI/CD on main (5)** | `cloudbuild.yaml` + Cloud Build trigger on `^main$` |
| **Resilience (10)** | Real type sniffed from bytes (415), wrong file for the service (422), too large (413), per-client rate limit in Postgres (429 + `Retry-After`), Vertex 429/5xx retried with jittered backoff then re-queued, permanent errors recorded, Retry button; refused uploads are logged as `REJECTED` rows |
| **Dashboard (5)** | Status count cards, live table, detail modal with preview, extracted fields, transcript and raw JSON |
| **Advanced vectors** | `vector(768)` + `vector(1408)`, **HNSW** cosine indexes, text search, text-to-image search, image-to-anything search |

---

## Run locally (no GCP account needed)

Requirements: Docker Desktop (or Docker Engine + Compose v2).

```bash
cp .env.example .env
docker compose up --build
# open http://localhost:8080
```

End-to-end check with the sample files (needs `php` and `curl` on your machine, or run it inside the container):

```bash
bash scripts/smoke_test.sh
```

Local mode uses the **mock** AI by default: free, deterministic output in the same JSON shapes, so the whole pipeline can be tested. To call real Gemini locally, see `docker-compose.vertex.yml`.

Unit tests (plain PHP, nothing to install):

```bash
php tests/run_tests.php
```

**Optional: pin dependencies.** The image build runs `composer install`. To commit a `composer.lock` for repeatable builds (recommended):

```bash
docker run --rm -v "$(pwd):/app" -w /app composer:2 update --no-dev --ignore-platform-reqs
git add composer.lock
```

---

## Deploy to Google Cloud

You need a GCP project with billing enabled. Run everything in **Cloud Shell** (the `>_` icon in console.cloud.google.com).

```bash
git clone https://github.com/YOUR_USER/smart-asset-platform.git
cd smart-asset-platform
gcloud config set project YOUR_PROJECT_ID
bash infra/setup_gcp.sh
```

The script is safe to re-run. It enables the APIs and creates the Artifact Registry repo, the private bucket, Cloud SQL (Postgres 16, `db-f1-micro`, about 10 minutes), a generated DB password in Secret Manager, the four service accounts and their role bindings, the Pub/Sub topic + dead-letter topic + bucket notification. Then it runs the first Cloud Build deploy and creates the authenticated push subscription to `worker.php`. **It prints the live URL at the end.** That URL is submission item (b).

The schema (`init.sql`, including `CREATE EXTENSION vector` and the HNSW indexes) is applied by each container at startup (`shared/migrate.php`, under a Postgres advisory lock).

### CI/CD: deploy on every merge to main

1. Console → **Cloud Build → Triggers → Connect repository** → GitHub → authorize → choose your repo.
2. **Create trigger:** event *Push to a branch*, branch `^main$`, configuration *Cloud Build configuration file* → `cloudbuild.yaml`, service account `cloudbuild-deployer@YOUR_PROJECT_ID.iam.gserviceaccount.com`.
3. Push any commit to `main` and watch it build, push to Artifact Registry and redeploy both services.

### Costs

Cloud SQL is the only always-on cost (a `db-f1-micro` instance runs roughly $10/month; check the Cloud SQL pricing page). Cloud Run scales to zero. After grading, `bash infra/teardown_gcp.sh` deletes everything billable.

---

## Extra credit: ListingLens for Real Estate

A vertical product on the same pipeline for real-estate agents and brokerages, who already pay for listing photography, copywriting and transaction coordination.

| Service | Input | Output | Price |
|---|---|---|---|
| **Listing Copywriter** | Property photo | Headline, 90–150-word MLS paragraph, features, alt text, hashtags, **Fair Housing check** | $0.15 / asset |
| **Listing Photo QA** | Property photo | Quality score 1–10, issues (lighting, tilt, clutter…), recommended edits, **privacy flags** (faces, plates, house numbers), hero-shot pick | $0.10 / asset |
| **Disclosure & Inspection Digest** | Inspection report / disclosure PDF | Issues with category + severity (LOW/MEDIUM/HIGH) + recommendation, questions for the seller, overall risk | $0.75 / asset |
| **Showing Notes** | Showing / open-house voice memo | Transcript, buyer sentiment, interest score, objections, liked features, follow-up tasks | $0.25 / asset |

Commercialization in the code:

- **Catalog-driven**: a new service is one entry in `shared/Catalog.php` (prompt, JSON schema, accepted file kinds, price). The upload form, validation and worker pick it up automatically.
- **Plans** on `services.php`: Starter $0, Agent Pro $29/month, Brokerage $249/month.
- **Usage metering**: `stats.php` counts completed assets per service and computes billable amounts.
- **Trust & compliance**: Fair Housing Act guardrails in the copywriter prompt with a pass/fail field, privacy flags in photo QA, and "consult a licensed professional" for high-severity inspection issues.
- **Cross-listing search**: "find every listing with a kitchen like this photo" uses the 1408-d multimodal index.

---

## Endpoints

| Endpoint | Purpose |
|---|---|
| `POST upload.php` (`asset`, `service`) | **202** `{id, status:"PENDING"}`; 413 / 415 / 422 / 429 on bad input |
| `GET status.php[?status=&service=]` | Asset list (no vectors) + counts per status, polled every 3 s |
| `GET asset.php?id=` | Detail incl. `extracted_metadata` |
| `GET content.php?id=` | Original file (preview / audio player / PDF) |
| `POST retry.php` (`id`) | Re-queue a FAILED asset (re-fires the GCS event in the cloud) |
| `POST delete.php` (`id`) | Delete row + file |
| `POST search.php` (`q`, `mode=text\|multimodal`) or (`query_image`) | 768-d semantic, 1408-d text-to-image, or image-to-anything search |
| `GET catalog.php`, `GET stats.php`, `GET healthz.php` | Catalog + plans, usage metering, health |
| `POST worker.php` (ai-worker, private) | Pub/Sub push endpoint |

---

## Repository layout

```
├── init.sql                    schema: assets, vector(768)/vector(1408), HNSW, rate_limits
├── composer.json               google/cloud-ai-platform, google/cloud-storage
├── shared/                     Config, Database (PDO TCP|socket), Storage (local|GCS), Media, Catalog, AI, Http
├── app-processor/
│   ├── Dockerfile
│   └── public/                 index.php, services.php, upload.php, status.php, search.php, ... assets/app.js
├── ai-worker/
│   ├── Dockerfile
│   ├── AssetProcessor.php      shared processing logic
│   ├── local_poller.php        local stand-in for Pub/Sub
│   └── public/worker.php       Pub/Sub push endpoint
├── docker/                     apache.conf (port 8080), php.ini, entrypoint.sh
├── docker-compose.yml          local stack
├── docker-compose.vertex.yml   optional: real Vertex AI locally
├── cloudbuild.yaml             CI/CD: build → Artifact Registry → Cloud Run
├── infra/                      setup_gcp.sh, teardown_gcp.sh
├── scripts/smoke_test.sh       end-to-end check
├── samples/                    PNG, PDF, WAV, TXT test files
└── tests/run_tests.php         unit tests
```

---

## Changes from the getting-started thread

The design follows the November 12 getting-started thread (same stack, file names and phases). These parts were changed because the thread's versions are now outdated, broken or weaker against the rubric:

| Thread | This build | Why |
|---|---|---|
| `gemini-2.5-flash`, `text-embedding-004` | `gemini-3.5-flash` (`global`), `gemini-embedding-001` at 768-d | Older models have been retired by Google; model names are environment variables |
| Gemini reads `gs://` via `FileData` | File bytes sent inline (`Blob`, ≤ 20 MB) | Works the same in LOCAL and CLOUD mode with no extra service-agent permissions |
| One `asset-pipeline-sa` with project-wide `storage.objectAdmin` + `pubsub.subscriber` | Separate web / worker / push / deployer accounts, bucket- and secret-scoped roles | Least privilege (rubric: IAM governance) |
| DB password in compose / `DB_PASS` defaults to `localpassword` | `.env` locally, **Secret Manager** in the cloud, no default password | Rubric: zero hardcoded secrets |
| Push subscription `--ack-deadline=60`, no auth audience, no dead-letter | 600 s ack deadline, OIDC push identity, exponential retry, dead-letter topic | Audio/PDF analysis can exceed 60 s; poison messages must not loop forever |
| Worker returns 200 for everything | 204 for done/permanent failure, **503 for rate limits** so Pub/Sub retries | Transient Vertex 429s are retried instead of lost |
| `UPDATE ... SET status='PROCESSING'` without a condition | Atomic claim (`WHERE status IN (...)`), stale-lock recovery | Duplicate Pub/Sub deliveries can't double-process |
| `mime_content_type` + 5 MIME types | `finfo` byte sniffing, 12 types, service/type matching, size limit | Resilience rubric item |
| Broken CDN/API URLs (`https://jsdelivr.net`, `://googleapis.com`) | Working jsDelivr URLs for Bootstrap 5.3.9 / jQuery 3.7.1, correct Vertex endpoints | They would not load |
| Schema only via `docker-entrypoint-initdb.d` | Same `init.sql` also applied by each container at startup | Cloud SQL never runs init scripts |

---

## Troubleshooting

| Symptom | Fix |
|---|---|
| Container exits right away | `docker compose logs app-processor ai-worker`. Make sure `.env` exists. On Windows keep LF line endings (`.gitattributes` enforces this for `entrypoint.sh`). |
| `Could not connect to the database` | Services must use `DB_HOST=postgres-db` (the compose service name), not `localhost`. |
| `relation "assets" does not exist` / schema edits ignored | Postgres runs `init.sql` only on first boot: `docker compose down -v`, then `up --build`. |
| Status stays PENDING (cloud) | `gcloud pubsub subscriptions describe asset-worker-sub`; worker logs: `gcloud run services logs read ai-worker --region us-central1`. A 403 there means the push account lacks `run.invoker`: re-run the setup script. |
| `403 Permission denied` / credentials errors | Locally with `AI_PROVIDER=vertex`, the key path in `docker-compose.vertex.yml` must exist. In the cloud, check each service runs as its own service account. |
| Vertex `NOT_FOUND` for the model | Model names change; set `_GEMINI_MODEL` in `cloudbuild.yaml` to a current Gemini model from Vertex AI Model Garden. |
| Asset `FAILED: Gave up after 5 attempts` | Vertex quota stayed exhausted; click **Retry** in the detail modal later. |

trigger test