<?php
/**
 * Read conversation data with a frontline user's own API key.
 *
 *   IC_USER_API_KEY=… php examples/search_calls.php +15555550142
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
    ? new Client(apiKey: $key, userAgent: 'riverbend-bi-sync/1.0')
    : new Client(email: $email, password: $password, userAgent: 'riverbend-bi-sync/1.0');
$intel = $ic->intelligence;
$intel->requireFrontline(); // admin logins and admin keys get empty lists: fail fast

$page = $intel->searchCalls(phone: $argv[1] ?? '+15555550142', dateFrom: new DateTimeImmutable('-30 days'), limit: 10);
// Print counts and ids only: stdout ends up in cron mail and log collectors.
echo "{$page->total} calls\n";

foreach ($page as $call) {
    echo "call {$call['id']}\n";
}

if ($page->items !== []) {
    $id = $page->items[0]['id'];
    echo count($intel->getCall($id)['tasks'] ?? []) . " tasks on call {$id}\n";
    echo count($intel->getTranscript($id)) . " transcript lines on call {$id}\n";
    $rec = $intel->getRecordingUrl($id); // signed link, valid 120 minutes: never log it
    echo $rec === null ? "no recording\n" : "recording available\n";
}

$n = 0;
foreach ($intel->iterCalls(sentiment: 'negative', dateFrom: new DateTimeImmutable('monday this week')) as $call) {
    $n++;
}
echo "{$n} negative calls this week\n";
