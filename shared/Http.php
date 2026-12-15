<?php
declare(strict_types=1);

/** Small helpers shared by the JSON endpoints. */
final class Http
{
    public static function json(mixed $data, int $status = 200, array $headers = []): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        foreach ($headers as $k => $v) {
            header("{$k}: {$v}");
        }
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }

    public static function error(int $status, string $message, array $extra = [], array $headers = []): never
    {
        self::json(['error' => $message] + $extra, $status, $headers);
    }

    public static function requireMethod(string ...$methods): void
    {
        if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
            self::error(405, 'Method not allowed.', [], ['Allow' => implode(', ', $methods)]);
        }
    }

    /** First hop of X-Forwarded-For (set by Cloud Run's front end), else the socket address. */
    public static function clientIp(): string
    {
        $fwd = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if ($fwd !== '') {
            return trim(explode(',', $fwd)[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    /**
     * Fixed one-minute window per client, stored in Postgres so the limit holds
     * across every Cloud Run instance. Responds 429 + Retry-After when exceeded.
     */
    public static function rateLimit(string $name, int $perMinute): void
    {
        $pdo = Database::connect();
        $stmt = $pdo->prepare(
            "INSERT INTO rate_limits (bucket, window_start, hits)
             VALUES (:b, date_trunc('minute', now()), 1)
             ON CONFLICT (bucket, window_start) DO UPDATE SET hits = rate_limits.hits + 1
             RETURNING hits, CEIL(EXTRACT(EPOCH FROM (date_trunc('minute', now()) + interval '1 minute' - now())))::int AS retry_after"
        );
        $stmt->execute(['b' => $name . ':' . self::clientIp()]);
        $row = $stmt->fetch();
        if (mt_rand(1, 100) === 1) {
            $pdo->exec("DELETE FROM rate_limits WHERE window_start < now() - interval '10 minutes'");
        }
        if ((int) $row['hits'] > $perMinute) {
            $wait = max(1, (int) $row['retry_after']);
            self::error(429, "Too many requests. Try again in {$wait}s.", [], ['Retry-After' => (string) $wait]);
        }
    }

    public static function uuidParam(string $name = 'id'): string
    {
        $id = $_GET[$name] ?? $_POST[$name] ?? '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $id)) {
            self::error(400, 'A valid asset id is required.');
        }
        return strtolower((string) $id);
    }

    /** Decode JSONB columns and cast numbers for clean JSON output. */
    public static function asset(array $row): array
    {
        foreach (['tags', 'extracted_metadata'] as $k) {
            if (array_key_exists($k, $row) && is_string($row[$k])) {
                $row[$k] = json_decode($row[$k], true);
            }
        }
        foreach (['size_bytes', 'attempts'] as $k) {
            if (isset($row[$k])) $row[$k] = (int) $row[$k];
        }
        foreach (['similarity'] as $k) {
            if (isset($row[$k])) $row[$k] = round((float) $row[$k], 4);
        }
        foreach (['has_text_embedding', 'has_multimodal_embedding'] as $k) {
            if (isset($row[$k])) $row[$k] = in_array($row[$k], [true, 't', 1, '1'], true);
        }
        return $row;
    }

    /** Columns safe for list views: never ship the big vectors to the browser. */
    public const LIST_COLUMNS = "id, filename, mime_type, kind, size_bytes, service, status, attempts, error,
        title, summary, tags, model_version, created_at, updated_at, processed_at";
}
