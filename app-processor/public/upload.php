<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

/*
 * POST upload.php  (multipart: asset=<file>, service=<service id>)
 *
 * Never waits for AI: validate -> store -> record PENDING -> 202 Accepted.
 * Cloud: the GCS write itself fires OBJECT_FINALIZE -> Pub/Sub -> ai-worker.
 * Local: local_poller.php picks up the PENDING row.
 */
Http::requireMethod('POST');
Http::rateLimit('upload', Config::uploadsPerMinute());

$pdo = Database::connect();
$service = (string) ($_POST['service'] ?? 'media-insights');

// A body larger than post_max_size arrives with $_FILES and $_POST empty.
if (empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    Http::error(413, 'File is larger than ' . Config::maxUploadMb() . ' MB.');
}
if (!isset(Catalog::SERVICES[$service])) {
    Http::error(400, "Unknown service '{$service}'.");
}
$file = $_FILES['asset'] ?? null;
if (!$file || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
    Http::error(400, 'No file uploaded (form field "asset").');
}

function reject(PDO $pdo, string $filename, int $size, string $service, ?string $mime, string $reason, int $status): never
{
    // Record refused uploads too, so the dashboard shows what happened.
    $stmt = $pdo->prepare("INSERT INTO assets (filename, size_bytes, service, mime_type, status, error)
                           VALUES (:f, :s, :svc, :m, 'REJECTED', :e) RETURNING id");
    $stmt->execute(['f' => StoragePaths::safeFilename($filename), 's' => $size, 'svc' => $service,
        'm' => $mime, 'e' => $reason]);
    Http::error($status, $reason, ['asset_id' => $stmt->fetchColumn()]);
}

$filename = (string) ($file['name'] ?? 'upload');
if (in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
    reject($pdo, $filename, 0, $service, null, 'File is larger than ' . Config::maxUploadMb() . ' MB.', 413);
}
if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
    Http::error(400, 'The upload did not complete. Please try again.');
}

$size = (int) filesize($file['tmp_name']);
if ($size === 0) {
    Http::error(400, 'The file is empty.');
}
if ($size > Config::maxUploadBytes()) {
    reject($pdo, $filename, $size, $service, null, 'File is larger than ' . Config::maxUploadMb() . ' MB.', 413);
}

$bytes = (string) file_get_contents($file['tmp_name']);
['mime' => $mime, 'kind' => $kind] = Media::detect($bytes, $filename);
if ($kind === null) {
    reject($pdo, $filename, $size, $service, $mime,
        'Unsupported file type (' . ($mime ?? 'unknown') . '). Supported: ' . Media::summary() . '.', 415);
}
if (!Catalog::accepts($service, $kind)) {
    $svc = Catalog::SERVICES[$service];
    reject($pdo, $filename, $size, $service, $mime,
        "{$svc['name']} accepts " . implode(', ', $svc['kinds']) . " files, not {$kind}.", 422);
}

// 1. Record the asset first, so the worker always finds a row for the event.
$stmt = $pdo->prepare("INSERT INTO assets (filename, mime_type, kind, size_bytes, service, status)
                       VALUES (:f, :m, :k, :s, :svc, 'UPLOADING') RETURNING id");
$stmt->execute(['f' => StoragePaths::safeFilename($filename), 'm' => $mime, 'k' => $kind, 's' => $size, 'svc' => $service]);
$id = (string) $stmt->fetchColumn();

// 2. Store the file (local volume or GCS).
try {
    $uri = Storage::get()->save(StoragePaths::objectKey($id, $filename), $bytes, $mime);
} catch (Throwable $e) {
    error_log("Storage write failed for {$id}: " . $e->getMessage());
    $pdo->prepare("UPDATE assets SET status = 'FAILED', error = 'Storage write failed.' WHERE id = :id")
        ->execute(['id' => $id]);
    Http::error(503, 'Storage is temporarily unavailable. Please try again.', [], ['Retry-After' => '10']);
}

// 3. Queue it. In the cloud the worker may already have claimed it from the
//    GCS event, so only move UPLOADING -> PENDING, never overwrite a later state.
$pdo->prepare("UPDATE assets SET storage_uri = :u WHERE id = :id")->execute(['u' => $uri, 'id' => $id]);
$pdo->prepare("UPDATE assets SET status = 'PENDING' WHERE id = :id AND status = 'UPLOADING'")->execute(['id' => $id]);

error_log("Accepted asset {$id} ({$kind}, {$service}, {$size} bytes)");
Http::json(['id' => $id, 'status' => 'PENDING', 'kind' => $kind, 'service' => $service], 202);
