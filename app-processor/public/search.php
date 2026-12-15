<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

/*
 * POST search.php
 *   q=<text>&mode=text        768-d semantic search over summaries, tags, transcripts
 *   q=<text>&mode=multimodal  1408-d text-to-image search (find photos by how they look)
 *   query_image=<jpeg|png>    1408-d image-to-anything search (cross-modal)
 * pgvector cosine distance (<=>) served by the HNSW indexes.
 */
Http::requireMethod('POST');
Http::rateLimit('search', Config::searchesPerMinute());

$ai = AI::get();
$limit = max(1, min(50, (int) ($_POST['limit'] ?? 10)));
$service = (string) ($_POST['service'] ?? '');

try {
    if (!empty($_FILES['query_image']['tmp_name']) && is_uploaded_file($_FILES['query_image']['tmp_name'])) {
        if (filesize($_FILES['query_image']['tmp_name']) > Config::maxUploadBytes()) {
            Http::error(413, 'Query image is larger than ' . Config::maxUploadMb() . ' MB.');
        }
        $bytes = (string) file_get_contents($_FILES['query_image']['tmp_name']);
        ['mime' => $mime, 'kind' => $kind] = Media::detect($bytes);
        $vector = $kind === 'image' ? $ai->embedImage($bytes, $mime) : null;
        if ($vector === null) {
            Http::error(415, 'Search by image needs a JPEG or PNG image.');
        }
        [$column, $mode, $query] = ['multimodal_embedding', 'image', $_FILES['query_image']['name']];
    } else {
        $query = trim((string) ($_POST['q'] ?? ''));
        if ($query === '' || mb_strlen($query) > 500) {
            Http::error(400, 'Enter a search phrase (up to 500 characters) or choose an image.');
        }
        $mode = ($_POST['mode'] ?? 'text') === 'multimodal' ? 'multimodal' : 'text';
        if ($mode === 'text') {
            [$column, $vector] = ['text_embedding', $ai->embedText($query, true)];
        } else {
            [$column, $vector] = ['multimodal_embedding', $ai->embedMultimodalText(mb_substr($query, 0, 200))];
        }
    }
} catch (TransientAIError $e) {
    error_log('Search embedding failed: ' . $e->getMessage());
    Http::error(503, 'The AI service is busy. Please try again in a moment.', [], ['Retry-After' => '10']);
} catch (PermanentAIError $e) {
    Http::error(400, $e->getMessage());
}

$pdo = Database::connect();
$pdo->exec('SET hnsw.ef_search = 64');
$sql = 'SELECT ' . Http::LIST_COLUMNS . ", 1 - ({$column} <=> CAST(:v1 AS vector)) AS similarity
        FROM assets
        WHERE status = 'COMPLETED' AND {$column} IS NOT NULL"
    . ($service !== '' ? ' AND service = :service' : '')
    . " ORDER BY {$column} <=> CAST(:v2 AS vector) LIMIT :lim";
$stmt = $pdo->prepare($sql);
$vec = Database::vector($vector);
$stmt->bindValue(':v1', $vec);
$stmt->bindValue(':v2', $vec);
$stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
if ($service !== '') {
    $stmt->bindValue(':service', $service);
}
$stmt->execute();

Http::json(['query' => $query, 'mode' => $mode, 'results' => array_map([Http::class, 'asset'], $stmt->fetchAll())]);
