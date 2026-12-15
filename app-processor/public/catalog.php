<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

// GET catalog.php  services, plans and upload limits for the UI.
Http::requireMethod('GET');
$services = [];
foreach (Catalog::SERVICES as $id => $svc) {
    $services[] = ['id' => $id] + $svc;
}
Http::json([
    'services' => $services,
    'plans' => Catalog::PLANS,
    'supported_types' => Media::summary(),
    'max_upload_mb' => Config::maxUploadMb(),
]);
