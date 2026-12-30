<?php
/**
 * A plain PHP endpoint for the First Alert webhook. It receives test requests only: the alerts that fire are not sent to it.
 *
 * Serve it over HTTPS on a long, unguessable path, https://hooks.example.com/ic/alerts/<token>, and set
 * it with $admin->intelligence->setFirstAlertWebhook($locationId, $url). The token comes from the
 * environment (at least 32 characters; make one with: php -r "echo bin2hex(random_bytes(32));").
 *
 * The First Alert payload is not final: Webhooks::parseFirstAlertEvent reads the alert id (letters,
 * digits, "-" and "_", at most 128 characters) and, when present, the rule, location, call and time;
 * `raw` holds the whole payload. This endpoint takes the alert id, stores it, answers 204, and then
 * fetches the alert and its call with the own API key of a user who is in every alert group.
 *
 * In order: parse -> if seen, answer 2xx -> store -> remember -> answer 2xx. If the write fails, answer
 * 5xx and do not remember.
 *
 *   IC_ALERT_WEBHOOK_TOKEN=… IC_QUEUE_DSN=… IC_USER_API_KEY=… (in the PHP-FPM pool environment;
 *   deprecated fallback: IC_USER_EMAIL=… IC_USER_PASSWORD=…)
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\PdoDedupStore;
use IntelligenceCloud\Webhook\Webhooks;

$token = (string) getenv('IC_ALERT_WEBHOOK_TOKEN');
if (strlen($token) < 32) {
    error_log('IC_ALERT_WEBHOOK_TOKEN must be at least 32 characters.');
    http_response_code(500);
    exit;
}

$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hash_equals('/ic/alerts/' . $token, $path)) { // constant time
    http_response_code(404);
    exit;
}

$body = (string) file_get_contents('php://input', false, null, 0, Webhooks::MAX_EVENT_BYTES + 1);
try {
    $event = Webhooks::parseFirstAlertEvent($body);
} catch (PayloadTooLargeError) {
    http_response_code(413);
    exit;
} catch (WebhookPayloadError) {
    http_response_code(400);
    exit;
}

$pdo = new PDO((string) getenv('IC_QUEUE_DSN'));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// Run once at deploy time:
//   (new PdoDedupStore($pdo, 'ic_alert_deliveries'))->createTable();
//   $pdo->exec('CREATE TABLE IF NOT EXISTS ic_alerts (alert_id VARCHAR(128) PRIMARY KEY, received_at VARCHAR(32) NOT NULL)');
$dedup = new Deduplicator(new PdoDedupStore($pdo, 'ic_alert_deliveries'));

try {
    if ($dedup->seen($event)) {
        http_response_code(204);
        exit;
    }
    $pdo->prepare('INSERT INTO ic_alerts (alert_id, received_at) VALUES (?, ?) ON CONFLICT(alert_id) DO UPDATE SET received_at = excluded.received_at')
        ->execute([Deduplicator::upsertKey($event), gmdate('Y-m-d\TH:i:s\Z')]);
    $dedup->remember($event);
} catch (Throwable) {
    http_response_code(503);
    exit;
}

http_response_code(204);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request(); // answer now, work afterwards
}

// The frontline user's own API key; email and password are the deprecated fallback (retired 31 March 2027).
$key = (string) getenv('IC_USER_API_KEY');
$email = (string) getenv('IC_USER_EMAIL');
$password = (string) getenv('IC_USER_PASSWORD');
if ($key === '' && ($email === '' || $password === '')) {
    error_log("Set IC_USER_API_KEY (a frontline user's own API key)"); // the answer was already sent
    exit;
}
$ic = $key !== ''
    ? new Client(apiKey: $key)
    : new Client(email: $email, password: $password);
$alert = $ic->intelligence->getAlert($event->alertId, withCall: true); // null when this login can't see it
if ($alert === null) {
    exit;
}
// Hand the alert id and a link behind your sign-in to your paging, chat or ticketing tool.
// Never log the summary, names or numbers.
