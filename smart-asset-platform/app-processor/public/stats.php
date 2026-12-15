<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// GET stats.php  usage metering: processed assets per service and what they would bill.
Http::requireMethod('GET');
$usage = [];
$rows = Database::connect()->query("SELECT service, count(*)::int AS processed FROM assets
                                    WHERE status = 'COMPLETED' GROUP BY service ORDER BY service");
foreach ($rows as $r) {
    $price = Catalog::SERVICES[$r['service']]['unit_price_usd'] ?? 0;
    $usage[] = ['service' => $r['service'], 'processed' => (int) $r['processed'],
        'billable_usd' => round($r['processed'] * $price, 2)];
}
Http::json(['usage' => $usage, 'total_usd' => round(array_sum(array_column($usage, 'billable_usd')), 2)]);
