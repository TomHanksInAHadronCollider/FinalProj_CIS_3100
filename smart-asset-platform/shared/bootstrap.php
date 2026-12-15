<?php
declare(strict_types=1);

/*
 * Loads Composer's autoloader (present inside the Docker images) and the
 * shared classes. Every entry point requires this file first.
 *
 * Container layout:  /var/www/html/{vendor,shared,public,...}
 * Repository layout: smart-asset-platform/{shared,app-processor/public,...}
 */
$appRoot = dirname(__DIR__);
if (is_file($appRoot . '/vendor/autoload.php')) {
    require_once $appRoot . '/vendor/autoload.php';
}

require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Storage.php';
require_once __DIR__ . '/Media.php';
require_once __DIR__ . '/Catalog.php';
require_once __DIR__ . '/AI.php';
require_once __DIR__ . '/Http.php';

ini_set('log_errors', '1');
ini_set('display_errors', '0');
