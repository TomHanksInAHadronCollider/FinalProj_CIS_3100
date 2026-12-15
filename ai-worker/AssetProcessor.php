<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/shared') ? __DIR__ . '/shared/bootstrap.php' : __DIR__ . '/../shared/bootstrap.php';

/**
 * Processes one asset: claim it, run Gemini, embed, save.
 *
 * Shared by both entry points:
 *   public/worker.php  - Cloud Run, Pub/Sub push (ENV_MODE=CLOUD)
 *   local_poller.php   - docker-compose, polls the DB queue (ENV_MODE=LOCAL)
 *
 * Every exit path leaves the row in a clear state (COMPLETED, PENDING for a
 * scheduled retry, or FAILED with a reason), and the claim is one atomic
 * UPDATE, so Pub/Sub's at-least-once redeliveries are harmless.
 */
final class AssetProcessor
{
    public const DONE = 'done';
    public const SKIPPED = 'skipped';   // already handled, in progress, or unknown
    public const RETRY = 'retry';       // transient error: try again later
    public const FAILED = 'failed';     // permanent error, recorded on the row

    private const STALE_LOCK = '15 minutes';

    public function __construct(private PDO $pdo) {}

    /** Cloud path: claim the asset named in the GCS event. */
    public function processAsset(string $assetId): string
    {
        $stmt = $this->pdo->prepare("
            UPDATE assets
               SET status = 'PROCESSING', locked_at = now(), attempts = attempts + 1, error = NULL
             WHERE id = :id
               AND (status IN ('UPLOADING', 'PENDING')
                    OR (status = 'PROCESSING' AND locked_at < now() - interval '" . self::STALE_LOCK . "'))
         RETURNING *");
        $stmt->execute(['id' => $assetId]);
        $row = $stmt->fetch();
        if (!$row) {
            error_log("Asset {$assetId} not claimable (done, in progress, or unknown): skipping");
            return self::SKIPPED;
        }
        return $this->process($row);
    }

    /** Local path: claim the oldest due PENDING asset. FOR UPDATE SKIP LOCKED lets many pollers run safely. */
    public function claimNext(): ?array
    {
        $row = $this->pdo->query("
            UPDATE assets
               SET status = 'PROCESSING', locked_at = now(), attempts = attempts + 1, error = NULL
             WHERE id = (
                    SELECT id FROM assets
                     WHERE (status = 'PENDING' AND (next_attempt_at IS NULL OR next_attempt_at <= now()))
                        OR (status = 'PROCESSING' AND locked_at < now() - interval '" . self::STALE_LOCK . "')
                     ORDER BY created_at
                     FOR UPDATE SKIP LOCKED
                     LIMIT 1)
         RETURNING *")->fetch();
        return $row ?: null;
    }

    public function process(array $row): string
    {
        $id = $row['id'];
        error_log("Processing asset {$id} ({$row['filename']}, service={$row['service']}, attempt {$row['attempts']})");

        try {
            $bytes = Storage::get()->read((string) $row['storage_uri']);
        } catch (StorageNotFound) {
            return $this->fail($id, 'Uploaded file is missing from storage.');
        } catch (Throwable $e) {
            return $this->retryLater($row, 'Could not read file: ' . $e->getMessage());
        }

        ['mime' => $mime, 'kind' => $kind] = Media::detect($bytes, $row['filename']);
        if ($kind === null) {
            return $this->fail($id, 'Unsupported file type (' . ($mime ?? 'unknown') . ').');
        }
        if (!Catalog::accepts($row['service'], $kind)) {
            return $this->fail($id, "Service {$row['service']} does not accept {$kind} files.");
        }

        $ai = AI::get();
        try {
            $result = AI::normalize($ai->analyze(Catalog::task($row['service'], $kind), $bytes, $mime, $row['filename'], $kind), $row['filename']);
            $textVector = $ai->embedText(AI::embeddingText($result));
            $mmVector = null;
            try {
                if ($kind === 'image') {
                    $mmVector = $ai->embedImage($bytes, $mime);
                }
                $mmVector ??= $ai->embedMultimodalText(AI::shortCaption($result));
            } catch (PermanentAIError $e) {
                // Cross-modal search is an extra: keep the asset, skip that vector.
                error_log("Asset {$id}: multimodal embedding skipped: " . $e->getMessage());
            }
        } catch (TransientAIError $e) {
            return $this->retryLater($row, $e->getMessage());
        } catch (PermanentAIError $e) {
            return $this->fail($id, $e->getMessage());
        } catch (Throwable $e) {
            error_log("Asset {$id} unexpected error: " . $e);
            return $this->retryLater($row, 'Unexpected error: ' . $e->getMessage());
        }

        $this->pdo->prepare("
            UPDATE assets
               SET status = 'COMPLETED', kind = :kind, mime_type = :mime,
                   title = :title, summary = :summary, tags = CAST(:tags AS jsonb), transcript = :transcript,
                   extracted_metadata = CAST(:meta AS jsonb), model_version = :model,
                   text_embedding = CAST(:tvec AS vector), multimodal_embedding = CAST(:mvec AS vector),
                   error = NULL, locked_at = NULL, next_attempt_at = NULL, processed_at = now()
             WHERE id = :id")->execute([
            'id' => $id, 'kind' => $kind, 'mime' => $mime,
            'title' => $result['title'], 'summary' => $result['summary'],
            'tags' => json_encode($result['tags'], JSON_UNESCAPED_UNICODE),
            'transcript' => $result['transcript'] ?? null,
            'meta' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'model' => $ai->modelVersion(),
            'tvec' => Database::vector($textVector), 'mvec' => Database::vector($mmVector),
        ]);
        error_log("Asset {$id} COMPLETED");
        return self::DONE;
    }

    private function fail(string $id, string $message): string
    {
        error_log("Asset {$id} FAILED: {$message}");
        $this->pdo->prepare("UPDATE assets SET status = 'FAILED', error = :e, locked_at = NULL WHERE id = :id")
            ->execute(['e' => mb_substr($message, 0, 2000), 'id' => $id]);
        return self::FAILED;
    }

    private function retryLater(array $row, string $message): string
    {
        $attempts = (int) $row['attempts'];
        if ($attempts >= Config::maxAttempts()) {
            return $this->fail($row['id'], "Gave up after {$attempts} attempts: {$message}");
        }
        $delay = min(600, 15 * 2 ** ($attempts - 1)); // 15s, 30s, 60s, 120s ...
        error_log("Asset {$row['id']} transient error (attempt {$attempts}), retry in {$delay}s: {$message}");
        $this->pdo->prepare("
            UPDATE assets SET status = 'PENDING', locked_at = NULL, error = :e,
                   next_attempt_at = now() + make_interval(secs => :d)
             WHERE id = :id")->execute(['e' => mb_substr("Retrying: {$message}", 0, 2000), 'd' => $delay, 'id' => $row['id']]);
        return self::RETRY;
    }
}
