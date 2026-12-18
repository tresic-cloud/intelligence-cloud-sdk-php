<?php
/**
 * Signed webhooks for one location, with an admin API key: create (or find) the location's After Call
 * webhook, send a test, switch to a new signing secret, read the delivery log and resend failed
 * deliveries. Then check a captured request the way a receiver does, with Webhooks::verify.
 *
 * Dry run by default: it reads and prints, and changes nothing. Pass --apply to create the webhook,
 * send the test, create a new secret (--new-secret) and resend failed deliveries (--resend).
 *
 *   IC_API_KEY=… IC_LOCATION_ID=… IC_WEBHOOK_URL=https://hooks.example.com/ic/after-call/<token> \
 *     php examples/signed_webhooks.php --apply
 *
 * The secret is printed by its last 4 characters only. Put the whole value straight into your secret
 * store (here: written to the file named by IC_SECRET_FILE, mode 0600), never into logs or tickets.
 * The webhook routes are rolling out: until they are available on your platform they answer 404.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\NotFoundError;
use IntelligenceCloud\Exception\RateLimitError;
use IntelligenceCloud\Exception\WebhookSignatureError;
use IntelligenceCloud\Webhook\Webhooks;

$apply = in_array('--apply', $argv, true);
$locationId = (string) getenv('IC_LOCATION_ID');
$url = (string) getenv('IC_WEBHOOK_URL');
if ($locationId === '' || !str_starts_with($url, 'https://')) {
    fwrite(STDERR, "Set IC_LOCATION_ID and IC_WEBHOOK_URL (https).\n");
    exit(2);
}

/** Keep the whole secret out of the terminal: write it to a private file, print the last 4 only. */
function keep(string $secret): void
{
    $file = (string) getenv('IC_SECRET_FILE');
    if ($file !== '') {
        file_put_contents($file, $secret, LOCK_EX);
        chmod($file, 0600);
    }
    echo '  secret ...' . substr($secret, -4) . ($file !== '' ? " written to $file\n" : " (set IC_SECRET_FILE to keep it)\n");
}

$ic = new Client(); // IC_API_KEY from the environment

// 1. The location's After Call webhook: find it, or create it.
try {
    $hooks = $ic->webhooks->listLocationWebhooks($locationId)['data'] ?? [];
} catch (NotFoundError) {
    fwrite(STDERR, "The webhook routes are not available on this platform yet (or the location is not yours).\n");
    exit(1);
}
$hook = null;
foreach ($hooks as $h) {
    if (in_array('end_of_call_summary', $h['events'] ?? [], true)) {
        $hook = $h;
    }
}
if ($hook === null) {
    if (!$apply) {
        echo "Would create an After Call webhook at the location. Run with --apply.\n";
        exit(0);
    }
    try {
        $hook = $ic->webhooks->createLocationWebhook($locationId, ['url' => $url, 'events' => ['end_of_call_summary']])['data'];
    } catch (ConflictError) {
        fwrite(STDERR, "The location got an After Call webhook meanwhile; run again.\n");
        exit(1);
    }
    echo "Created webhook {$hook['id']}\n";
    keep((string) $hook['signing_secret']); // returned once, on create
}
$webhookId = (string) $hook['id'];
echo "Webhook $webhookId: " . ($hook['enabled'] ? 'on' : 'paused') . ', secret ...' . $hook['signing_secret_last4'] . "\n";

// 2. A test send, signed like a real event.
if ($apply) {
    $test = $ic->webhooks->testWebhook($webhookId)['data'];
    echo "Test send: {$test['status']}, HTTP " . ($test['http_status'] ?? '-') . ", {$test['duration_ms']} ms"
        . ($test['error_class'] !== null ? ", {$test['error_class']}" : '') . "\n";
}

// 3. Switch to a new secret. The old one keeps signing for 24 hours: give your receiver both meanwhile.
foreach ($ic->webhooks->listWebhookSigningSecrets($webhookId)['data'] ?? [] as $s) {
    echo "  secret {$s['id']} ...{$s['last4']}, expires " . ($s['expires_at'] ?? 'never') . "\n";
}
if ($apply && in_array('--new-secret', $argv, true)) {
    try {
        $new = $ic->webhooks->createWebhookSigningSecret($webhookId)['data'];
        keep((string) $new['signing_secret']);
        if (isset($new['previous'])) {
            echo "  the previous secret ...{$new['previous']['last4']} signs until {$new['previous']['expires_at']}\n";
        }
    } catch (RateLimitError $e) {
        echo '  too many new secrets this hour; try again in ' . (int) ($e->retryAfter ?? 3600) . " s\n";
    }
}

// 4. The delivery log: failed deliveries, newest first, and a resend of each (same webhook-id and body).
foreach ($ic->webhooks->iterWebhookDeliveries($webhookId, ['status' => 'failed']) as $d) {
    echo "Delivery {$d['id']} (call {$d['subject_id']}): {$d['attempt_count']} attempts, last "
        . ($d['last_error_class'] ?? 'HTTP ' . $d['last_http_status']) . "\n";
    if ($apply && in_array('--resend', $argv, true) && !$d['body_cleared']) {
        try {
            $ic->webhooks->resendWebhookDelivery($webhookId, $d['id']);
            echo "  resent\n";
        } catch (ConflictError) {
            echo "  not resent: still waiting, or the webhook is off\n";
        } catch (RateLimitError) {
            echo "  not resent: 30 resends an hour per webhook\n";
            break;
        }
    }
}

// 5. What your receiver does with each request: verify the raw body first, then parse. A request
// captured to files (IC_CAPTURED_BODY, IC_CAPTURED_HEADERS as JSON) can be checked here.
$bodyFile = (string) getenv('IC_CAPTURED_BODY');
$headersFile = (string) getenv('IC_CAPTURED_HEADERS');
$secretFile = (string) getenv('IC_SECRET_FILE');
if ($bodyFile !== '' && $headersFile !== '' && $secretFile !== '') {
    $body = (string) file_get_contents($bodyFile);
    $headers = json_decode((string) file_get_contents($headersFile), true, 4, JSON_THROW_ON_ERROR);
    try {
        // A captured request is older than 5 minutes: widen the tolerance for this check only.
        $id = Webhooks::verify($body, $headers, (string) file_get_contents($secretFile), tolerance: 7 * 24 * 3600);
        echo "Captured request verifies; webhook-id $id\n";
    } catch (WebhookSignatureError $e) {
        echo "Captured request refused: {$e->reason}\n";
    }
}
