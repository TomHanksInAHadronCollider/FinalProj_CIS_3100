<?php
declare(strict_types=1);

/**
 * Storage switched by ENV_MODE. Object layout is the same everywhere:
 *   uploads/<asset-uuid>/<safe-filename>
 * In the cloud, writing that object fires a GCS OBJECT_FINALIZE notification
 * to Pub/Sub, which is what wakes ai-worker. The web app never calls the worker.
 */
interface AssetStorage
{
    public function save(string $key, string $data, string $mime): string; // returns storage URI
    public function read(string $uri): string;
    public function delete(string $uri): void;
    public function retrigger(string $uri): void; // ask for processing again
}

final class StoragePaths
{
    public static function safeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $base), '._');
        return substr($clean !== '' ? $clean : 'file', 0, 120);
    }

    public static function objectKey(string $assetId, string $filename): string
    {
        return "uploads/{$assetId}/" . self::safeFilename($filename);
    }

    public static function assetIdFromKey(string $key): ?string
    {
        $parts = explode('/', $key);
        if (count($parts) >= 3 && $parts[0] === 'uploads'
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $parts[1])) {
            return strtolower($parts[1]);
        }
        return null;
    }
}

final class LocalStorage implements AssetStorage
{
    public function __construct(private string $root) {}

    private function path(string $uri): string
    {
        $path = str_starts_with($uri, 'file://') ? substr($uri, 7) : $uri;
        if (!str_starts_with($path, $this->root . '/')) {
            throw new RuntimeException('Path outside the upload directory.');
        }
        return $path;
    }

    public function save(string $key, string $data, string $mime): string
    {
        $path = $this->root . '/' . substr($key, strlen('uploads/'));
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0770, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Could not create upload directory.');
        }
        if (file_put_contents($path, $data) === false) {
            throw new RuntimeException('Could not write file.');
        }
        return $path;
    }

    public function read(string $uri): string
    {
        $path = $this->path($uri);
        if (!is_file($path)) {
            throw new StorageNotFound("File not found: {$path}");
        }
        return (string) file_get_contents($path);
    }

    public function delete(string $uri): void
    {
        $path = $this->path($uri);
        @unlink($path);
        @rmdir(dirname($path));
    }

    public function retrigger(string $uri): void
    {
        // Local mode: the PENDING row in the database is the trigger.
    }
}

final class GcsStorage implements AssetStorage
{
    private $bucket;

    public function __construct(private string $bucketName)
    {
        $client = new \Google\Cloud\Storage\StorageClient(['projectId' => Config::gcpProject()]);
        $this->bucket = $client->bucket($bucketName);
    }

    private function objectName(string $uri): string
    {
        $prefix = "gs://{$this->bucketName}/";
        if (!str_starts_with($uri, $prefix)) {
            throw new RuntimeException("Object {$uri} is not in bucket {$this->bucketName}.");
        }
        return substr($uri, strlen($prefix));
    }

    public function save(string $key, string $data, string $mime): string
    {
        $this->bucket->upload($data, ['name' => $key, 'metadata' => ['contentType' => $mime]]);
        return "gs://{$this->bucketName}/{$key}";
    }

    public function read(string $uri): string
    {
        try {
            return $this->bucket->object($this->objectName($uri))->downloadAsString();
        } catch (\Google\Cloud\Core\Exception\NotFoundException $e) {
            throw new StorageNotFound($e->getMessage());
        }
    }

    public function delete(string $uri): void
    {
        try {
            $this->bucket->object($this->objectName($uri))->delete();
        } catch (\Google\Cloud\Core\Exception\NotFoundException) {
            // already gone
        }
    }

    public function retrigger(string $uri): void
    {
        // Copying the object onto itself makes GCS emit a fresh OBJECT_FINALIZE event.
        $name = $this->objectName($uri);
        $this->bucket->object($name)->copy($this->bucket, ['name' => $name]);
    }
}

final class StorageNotFound extends RuntimeException {}

final class Storage
{
    private static ?AssetStorage $instance = null;

    public static function get(): AssetStorage
    {
        if (self::$instance === null) {
            if (Config::isCloud()) {
                $bucket = Config::bucket();
                if (!$bucket) {
                    throw new RuntimeException('GCS_BUCKET_NAME must be set when ENV_MODE=CLOUD.');
                }
                self::$instance = new GcsStorage($bucket);
            } else {
                self::$instance = new LocalStorage(Config::uploadDir());
            }
        }
        return self::$instance;
    }
}
