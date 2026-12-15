<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// GET asset.php?id=<uuid>  full detail for the modal, including the stored AI JSON.
Http::requireMethod('GET');
$id = Http::uuidParam();
$stmt = Database::connect()->prepare('SELECT ' . Http::LIST_COLUMNS . ', transcript, extracted_metadata,
        (text_embedding IS NOT NULL) AS has_text_embedding,
        (multimodal_embedding IS NOT NULL) AS has_multimodal_embedding
    FROM assets WHERE id = :id');
$stmt->execute(['id' => $id]);
$row = $stmt->fetch();
if (!$row) {
    Http::error(404, 'Asset not found.');
}
Http::json(Http::asset($row));
