<?php
declare(strict_types=1);
require_once __DIR__ . '/AssetProcessor.php';

/*
 * Local stand-in for Pub/Sub (ENV_MODE=LOCAL). docker-compose runs this
 * instead of Apache:  command: ["php", "/var/www/html/local_poller.php"]
 * It claims PENDING assets from Postgres and runs the same AssetProcessor
 * that worker.php uses in the cloud.
 */
$interval = Config::pollIntervalSeconds();
fwrite(STDERR, "[poller] started, ENV_MODE=" . Config::envMode() . ", AI=" . Config::aiProvider() . ", every {$interval}s\n");

while (true) {
    try {
        $processor = new AssetProcessor(Database::connect());
        $row = $processor->claimNext();
        if ($row === null) {
            sleep($interval);
            continue;
        }
        $outcome = $processor->process($row);
        fwrite(STDERR, "[poller] asset {$row['id']} -> {$outcome}\n");
    } catch (Throwable $e) {
        // Never let the poller die: reconnect on the next loop.
        fwrite(STDERR, '[poller] error: ' . $e->getMessage() . "\n");
        Database::reset();
        sleep($interval);
    }
}
