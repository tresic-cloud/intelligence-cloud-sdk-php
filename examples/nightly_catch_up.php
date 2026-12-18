<?php
/**
 * Once-a-day catch-up: webhook deliveries are dropped after three attempts, so re-read the last
 * 48 hours (calls are processed after they end) and handle any id you have not seen. It sees
 * only calls on the lines mapped to this integration user: map every line the location captures.
 * Uses the integration user's own API key.
 *
 *   IC_USER_API_KEY=… php examples/nightly_catch_up.php
 *   (or, deprecated, IC_USER_EMAIL=… IC_USER_PASSWORD=…)
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Client;

// The frontline user's own API key; email and password are the deprecated fallback (retired 31 March 2027).
$key = (string) getenv('IC_USER_API_KEY');
$email = (string) getenv('IC_USER_EMAIL');
$password = (string) getenv('IC_USER_PASSWORD');
if ($key === '' && ($email === '' || $password === '')) {
    fwrite(STDERR, "Set IC_USER_API_KEY (a frontline user's own API key)\n");
    exit(1);
}
$ic = $key !== ''
    ? new Client(apiKey: $key)
    : new Client(email: $email, password: $password);

$to = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$from = $to->modify('-48 hours');

$processed = []; // load the call ids you already handled from your own store
$missed = 0;
foreach ($ic->intelligence->iterCalls(dateFrom: $from, dateTo: $to) as $call) {
    if (!isset($processed[$call['id']])) {
        $missed++;
        // process($call);
    }
}
echo "{$missed} calls caught up\n";
