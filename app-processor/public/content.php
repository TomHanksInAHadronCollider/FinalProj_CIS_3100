<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// GET content.php?id=<uuid>  streams the original file (image preview, audio player, PDF).
Http::requireMethod('GET');
$id = Http::uuidParam();
$stmt = Database::connect()->prepare('SELECT storage_uri, mime_type, filename FROM assets WHERE id = :id');
$stmt->execute(['id' => $id]);
$row = $stmt->fetch();
if (!$row || !$row['storage_uri']) {
    Http::error(404, 'No stored file for this asset.');
}
try {
    $bytes = Storage::get()->read($row['storage_uri']);
} catch (StorageNotFound) {
    Http::error(404, 'File no longer exists.');
}
header('Content-Type: ' . ($row['mime_type'] ?: 'application/octet-stream'));
header('Content-Length: ' . strlen($bytes));
header('Content-Disposition: inline; filename="' . $row['filename'] . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
echo $bytes;
