<?php
declare(strict_types=1);
require_once is_dir(__DIR__ . '/../shared') ? __DIR__ . '/../shared/bootstrap.php' : __DIR__ . '/../../shared/bootstrap.php';

try {
    Database::connect()->query('SELECT 1');
    Http::json(['status' => 'ok', 'service' => 'app-processor', 'mode' => Config::envMode(), 'ai' => Config::aiProvider()]);
} catch (Throwable) {
    Http::error(503, 'database unavailable');
}
