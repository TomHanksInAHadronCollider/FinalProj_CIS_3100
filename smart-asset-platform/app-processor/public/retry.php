<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// POST retry.php (id=<uuid>)  re-queue a FAILED asset. In the cloud this re-fires the GCS event.
Http::requireMethod('POST');
$id = Http::uuidParam();
$pdo = Database::connect();
$stmt = $pdo->prepare("UPDATE assets SET status = 'PENDING', attempts = 0, error = NULL, next_attempt_at = NULL
                       WHERE id = :id AND status = 'FAILED' AND storage_uri IS NOT NULL RETURNING storage_uri");
$stmt->execute(['id' => $id]);
$uri = $stmt->fetchColumn();
if (!$uri) {
    Http::error(409, 'Only failed assets with a stored file can be retried.');
}
Storage::get()->retrigger($uri);
Http::json(['id' => $id, 'status' => 'PENDING'], 202);
