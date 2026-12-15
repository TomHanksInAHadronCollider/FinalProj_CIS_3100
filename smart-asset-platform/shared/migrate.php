<?php
declare(strict_types=1);

// Run by docker/entrypoint.sh before Apache or the poller starts.
require_once __DIR__ . '/bootstrap.php';

$schema = getenv('SCHEMA_PATH') ?: dirname(__DIR__) . '/init.sql';
Database::migrate($schema);
fwrite(STDERR, "[migrate] schema ready\n");
