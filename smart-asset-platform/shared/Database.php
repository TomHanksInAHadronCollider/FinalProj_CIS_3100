<?php
declare(strict_types=1);

/**
 * PDO wrapper that works for both local Docker (TCP to postgres-db) and
 * Cloud Run (Cloud SQL unix socket at /cloudsql/PROJECT:REGION:INSTANCE).
 */
final class Database
{
    private static ?PDO $instance = null;
    private const MIGRATION_LOCK = 727100;

    public static function dsn(): string
    {
        $host = Config::dbHost();
        $db = Config::dbName();
        // A host starting with "/" is a unix-socket directory: libpq takes no port.
        return str_starts_with($host, '/')
            ? "pgsql:host={$host};dbname={$db}"
            : "pgsql:host={$host};port=" . Config::dbPort() . ";dbname={$db}";
    }

    public static function connect(): PDO
    {
        if (self::$instance !== null) {
            return self::$instance;
        }
        try {
            self::$instance = new PDO(self::dsn(), Config::dbUser(), Config::dbPass(), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 10,
            ]);
            return self::$instance;
        } catch (PDOException $e) {
            // Log the detail, never echo it: it can contain connection info.
            error_log('Database connection failed: ' . $e->getMessage());
            throw new RuntimeException('Could not connect to the database.');
        }
    }

    /** Forget the cached connection (used by the long-running poller after errors). */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /** Apply init.sql idempotently, retrying while the database starts up. */
    public static function migrate(string $sqlFile, int $retries = 30): void
    {
        $sql = file_get_contents($sqlFile);
        if ($sql === false) {
            throw new RuntimeException("Schema file not found: {$sqlFile}");
        }
        for ($attempt = 1; $attempt <= $retries; $attempt++) {
            try {
                // Emulated prepares allow a multi-statement script in one exec().
                $pdo = new PDO(self::dsn(), Config::dbUser(), Config::dbPass(), [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_EMULATE_PREPARES => true,
                    PDO::ATTR_TIMEOUT => 10,
                ]);
                $pdo->exec('SELECT pg_advisory_lock(' . self::MIGRATION_LOCK . ')');
                try {
                    $pdo->exec($sql);
                } finally {
                    $pdo->exec('SELECT pg_advisory_unlock(' . self::MIGRATION_LOCK . ')');
                }
                return;
            } catch (PDOException $e) {
                error_log("Database not ready (attempt {$attempt}/{$retries}): " . $e->getMessage());
                if ($attempt === $retries) {
                    throw new RuntimeException('Schema migration failed: ' . $e->getMessage());
                }
                sleep(2);
            }
        }
    }

    /** pgvector text format: [0.1,0.2,...] */
    public static function vector(?array $values): ?string
    {
        if ($values === null) {
            return null;
        }
        return '[' . implode(',', array_map(static fn($v) => sprintf('%.7g', (float) $v), $values)) . ']';
    }
}
