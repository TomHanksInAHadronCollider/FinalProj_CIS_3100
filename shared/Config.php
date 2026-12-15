<?php
declare(strict_types=1);

/**
 * All configuration comes from environment variables: nothing secret is in code.
 *
 * ENV_MODE=LOCAL  files on the shared Docker volume, Postgres container,
 *                 ai-worker runs local_poller.php against the DB queue.
 * ENV_MODE=CLOUD  files in Cloud Storage, Cloud SQL over the Cloud Run unix
 *                 socket, uploads trigger GCS -> Pub/Sub -> worker.php.
 */
final class Config
{
    private static function env(string $name, ?string $default = null): ?string
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? $default : $v;
    }

    private static function int(string $name, int $default): int
    {
        $v = self::env($name);
        return ($v !== null && is_numeric($v)) ? (int) $v : $default;
    }

    public static function envMode(): string { return strtoupper(self::env('ENV_MODE', 'LOCAL')); }
    public static function isCloud(): bool { return self::envMode() === 'CLOUD'; }

    /** "vertex" (real Gemini) or "mock" (offline, free). Defaults to vertex in the cloud. */
    public static function aiProvider(): string
    {
        return strtolower(self::env('AI_PROVIDER', self::isCloud() ? 'vertex' : 'mock'));
    }

    public static function gcpProject(): ?string { return self::env('GCP_PROJECT_ID', self::env('GOOGLE_CLOUD_PROJECT')); }
    public static function geminiLocation(): string { return self::env('GEMINI_LOCATION', 'global'); }
    public static function embedLocation(): string { return self::env('EMBED_LOCATION', 'us-central1'); }
    public static function geminiModel(): string { return self::env('GEMINI_MODEL', 'gemini-3.5-flash'); }
    public static function textEmbedModel(): string { return self::env('TEXT_EMBED_MODEL', 'gemini-embedding-001'); }
    public static function mmEmbedModel(): string { return self::env('MM_EMBED_MODEL', 'multimodalembedding@001'); }

    public static function bucket(): ?string { return self::env('GCS_BUCKET_NAME'); }
    public static function uploadDir(): string { return rtrim(self::env('UPLOAD_DIR', '/var/www/html/storage/uploads'), '/'); }

    public static function dbHost(): string { return self::env('DB_HOST', 'postgres-db'); }
    public static function dbPort(): string { return self::env('DB_PORT', '5432'); }
    public static function dbName(): string { return self::env('DB_NAME', 'smart_assets'); }
    public static function dbUser(): string { return self::env('DB_USER', 'app_user'); }
    public static function dbPass(): ?string { return self::env('DB_PASS'); }

    public static function maxUploadMb(): int { return self::int('MAX_UPLOAD_MB', 20); }
    public static function maxUploadBytes(): int { return self::maxUploadMb() * 1024 * 1024; }
    public static function uploadsPerMinute(): int { return self::int('UPLOAD_RATE_PER_MIN', 20); }
    public static function searchesPerMinute(): int { return self::int('SEARCH_RATE_PER_MIN', 60); }
    public static function maxAttempts(): int { return self::int('MAX_ATTEMPTS', 5); }
    public static function pollIntervalSeconds(): int { return self::int('POLL_INTERVAL_S', 2); }
}
