<?php
/**
 * A plain PHP endpoint for the After Call webhook.
 *
 * Serve it over HTTPS on a long, unguessable path, https://hooks.example.com/ic/after-call/<token>,
 * and set it with $ic->intelligence->setAfterCallWebhook($locationId, $url). The token comes from the
 * environment (at least 32 characters; make one with: php -r "echo bin2hex(random_bytes(32));").
 *
 *   IC_WEBHOOK_TOKEN=… IC_QUEUE_DSN=sqlite:/var/lib/ic/after-call.sqlite (in the PHP-FPM pool environment)
 *
 * In order: parse -> if seen, answer 2xx -> load what is stored under upsertKey (the call id) -> if the
 * incoming event is older (isOlder): remember, answer 2xx, do not store -> else upsert -> remember ->
 * answer 2xx. If the write fails, answer 5xx and do NOT remember: the sender's retry is then processed.
 *
 * - A later delivery for the same call can carry newer data. It replaces the stored entry and re-opens
 *   it; only an exact re-delivery (same call, same content) is skipped, by the Deduplicator.
 * - Deliveries can arrive out of order (a failed v1 is retried after v2 was stored): the table keeps each
 *   call's event timestamp, and a delivery older than the stored one is remembered and acknowledged
 *   without overwriting newer data. Ordering relies on the event's timestamp; when two deliveries carry
 *   the same timestamp, the later arrival wins.
 * - The call is stored before the delivery is acknowledged. Your worker reads the open entries and
 *   confirms each call with getCall() before writing anywhere (the event is only a notification).
 * - Signatures: once your test send (testWebhook) arrives with webhook-id, webhook-timestamp and
 *   webhook-signature headers, set IC_WEBHOOK_SECRET to the webhook's whsec_ secret. From then on every
 *   request is checked with Webhooks::verify and refused with 401 when it fails. Keep the path token too,
 *   and keep it out of logs: redact this path in your web server, proxy and APM.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Exception\WebhookSignatureError;
use IntelligenceCloud\Webhook\AfterCallEvent;
use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\PdoDedupStore;
use IntelligenceCloud\Webhook\Webhooks;

$token = (string) getenv('IC_WEBHOOK_TOKEN');
if (strlen($token) < 32) {
    error_log('IC_WEBHOOK_TOKEN must be at least 32 characters.');
    http_response_code(500);
    exit;
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals('/ic/after-call/' . $token, $path)) { // constant time
    http_response_code(404);
    exit;
}

$body = (string) file_get_contents('php://input', false, null, 0, Webhooks::MAX_EVENT_BYTES + 1);
$secret = (string) getenv('IC_WEBHOOK_SECRET');
try {
    if ($secret !== '') {
        Webhooks::verify($body, getallheaders(), $secret); // the raw body, before any JSON decoding
    }
    $event = Webhooks::parseAfterCallEvent($body);
} catch (WebhookSignatureError $e) {
    error_log('After Call webhook refused: ' . $e->reason); // never the body or the secret
    http_response_code(401);
    exit;
} catch (PayloadTooLargeError) {
    http_response_code(413);
    exit;
} catch (WebhookPayloadError) {
    http_response_code(400);
    exit;
}
if (!$event instanceof AfterCallEvent || $event->isTest) {
    http_response_code(204); // an event type this receiver does not handle, or the test send
    exit;
}

$pdo = new PDO((string) getenv('IC_QUEUE_DSN'));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Run once at deploy time, not on every request:
//   (new PdoDedupStore($pdo, 'ic_webhook_deliveries'))->createTable();
//   $pdo->exec('CREATE TABLE IF NOT EXISTS ic_calls (call_id VARCHAR(128) PRIMARY KEY, received_at VARCHAR(32) NOT NULL, event_time VARCHAR(40) NOT NULL, done INTEGER NOT NULL DEFAULT 0)');
$dedup = new Deduplicator(new PdoDedupStore($pdo, 'ic_webhook_deliveries')); // shared by every worker

try {
    if ($dedup->seen($event)) {            // an exact re-delivery we already stored
        http_response_code(204);
        exit;
    }
    $key = Deduplicator::upsertKey($event);
    $stored = $pdo->prepare('SELECT event_time FROM ic_calls WHERE call_id = ?');
    $stored->execute([$key]);
    $storedTime = $stored->fetchColumn();           // what you stored for this call, or false
    if ($storedTime !== false && Deduplicator::isOlder($event, (string) $storedTime)) {
        $dedup->remember($event);                    // an older delivery arriving late: keep the newer data
        http_response_code(204);
        exit;
    }
    // The durable write, keyed on the call id: a newer delivery replaces the entry and re-opens it.
    $pdo->prepare(
        'INSERT INTO ic_calls (call_id, received_at, event_time, done) VALUES (?, ?, ?, 0) '
        . 'ON CONFLICT(call_id) DO UPDATE SET done = 0, received_at = excluded.received_at, event_time = excluded.event_time',
    )->execute([$key, gmdate('Y-m-d\TH:i:s\Z'), $event->timestamp]);
    $dedup->remember($event);              // only after the write succeeded
} catch (Throwable) {
    http_response_code(503);               // not remembered: the sender's retry is processed
    exit;
}

http_response_code(204);
