<?php
declare(strict_types=1);
require_once __DIR__ . '/../AssetProcessor.php';

try {
    Database::connect()->query('SELECT 1');
    Http::json(['status' => 'ok', 'service' => 'ai-worker', 'mode' => Config::envMode(), 'ai' => Config::aiProvider()]);
} catch (Throwable) {
    Http::error(503, 'database unavailable');
}
