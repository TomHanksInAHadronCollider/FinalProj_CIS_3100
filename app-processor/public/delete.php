<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// POST delete.php (id=<uuid>)  permanently delete the asset row and its stored file.
Http::requireMethod('POST');
$id = Http::uuidParam();
$pdo = Database::connect();
$stmt = $pdo->prepare("DELETE FROM assets WHERE id = :id AND status <> 'PROCESSING' RETURNING storage_uri");
$stmt->execute(['id' => $id]);
$row = $stmt->fetch();
if (!$row) {
    $exists = $pdo->prepare('SELECT 1 FROM assets WHERE id = :id');
    $exists->execute(['id' => $id]);
    $exists->fetchColumn()
        ? Http::error(409, 'Asset is being processed; try again shortly.')
        : Http::error(404, 'Asset not found.');
}
if ($row['storage_uri']) {
    Storage::get()->delete($row['storage_uri']);
}
Http::json(['id' => $id, 'deleted' => true]);
