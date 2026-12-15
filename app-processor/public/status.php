<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

/*
 * GET status.php[?status=COMPLETED&service=photo-qa&limit=50]
 * Lightweight list for the dashboard's 3-second jQuery polling: metadata
 * columns only (no vectors), plus counts per status for the summary cards.
 */
Http::requireMethod('GET');
$pdo = Database::connect();

$where = [];
$params = [];
if (!empty($_GET['status'])) {
    $where[] = 'status = :status';
    $params['status'] = strtoupper((string) $_GET['status']);
}
if (!empty($_GET['service'])) {
    $where[] = 'service = :service';
    $params['service'] = (string) $_GET['service'];
}
$limit = max(1, min(200, (int) ($_GET['limit'] ?? 50)));

$sql = 'SELECT ' . Http::LIST_COLUMNS . ' FROM assets'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
    . ' ORDER BY created_at DESC LIMIT ' . $limit;
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$assets = array_map([Http::class, 'asset'], $stmt->fetchAll());

$counts = [];
foreach ($pdo->query('SELECT status, count(*)::int AS n FROM assets GROUP BY status') as $row) {
    $counts[$row['status']] = (int) $row['n'];
}

Http::json(['assets' => $assets, 'counts' => $counts, 'mode' => Config::envMode(), 'ai' => Config::aiProvider()]);
