<?php
declare(strict_types=1);
require_once __DIR__ . '/../AssetProcessor.php';

/*
 * Pub/Sub push endpoint (ENV_MODE=CLOUD).
 * Cloud Run runs this service with --no-allow-unauthenticated: only the push
 * subscription's service account holds roles/run.invoker, so nobody else can call it.
 *
 * Response codes are the contract with Pub/Sub:
 *   2xx = ack (done, skipped, or permanently FAILED and recorded on the row)
 *   503 = nack: Pub/Sub redelivers with exponential backoff, and after
 *         5 deliveries moves the message to the dead-letter topic.
 */
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit;
}

$envelope = json_decode((string) file_get_contents('php://input'), true);
$message = is_array($envelope) ? ($envelope['message'] ?? []) : [];
$attrs = $message['attributes'] ?? [];
$eventType = $attrs['eventType'] ?? null;
$objectId = $attrs['objectId'] ?? null;
if (!$objectId && !empty($message['data'])) {
    $event = json_decode((string) base64_decode((string) $message['data'], true), true);
    $objectId = is_array($event) ? ($event['name'] ?? null) : null;
}

if ($eventType !== null && $eventType !== 'OBJECT_FINALIZE') {
    http_response_code(204); // deletes/metadata updates: nothing to do
    exit;
}
$assetId = $objectId ? StoragePaths::assetIdFromKey((string) $objectId) : null;
if ($assetId === null) {
    error_log('Ignoring event for object ' . json_encode($objectId));
    http_response_code(204); // malformed or foreign object: ack so it isn't redelivered forever
    exit;
}

$started = microtime(true);
try {
    $outcome = (new AssetProcessor(Database::connect()))->processAsset($assetId);
} catch (Throwable $e) {
    error_log("Worker error for {$assetId}: " . $e->getMessage());
    $outcome = AssetProcessor::RETRY; // e.g. database briefly unreachable
}
error_log(sprintf('Asset %s -> %s in %.1fs (message %s)', $assetId, $outcome,
    microtime(true) - $started, $message['messageId'] ?? '?'));

http_response_code($outcome === AssetProcessor::RETRY ? 503 : 204);
