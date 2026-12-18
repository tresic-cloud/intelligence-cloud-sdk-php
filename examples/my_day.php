<?php
/**
 * A person's day: today's calls, open tasks and alerts. Uses the person's own API key, which they
 * create on the API Keys page of the web app.
 *
 *   IC_USER_API_KEY=… php examples/my_day.php
 *   (or, deprecated, IC_USER_EMAIL=… IC_USER_PASSWORD=…)
 *
 * Caller numbers are shown as their last four digits. The debug and string forms of a brief show
 * only its id and time, so this script prints the fields it means to show and logs nothing.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\WrongLoginError;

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
$conv = $ic->conversations;
try {
    $me = $conv->me();
} catch (WrongLoginError $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$teams = array_map(fn ($t) => $t->name, array_filter($me->teams, fn ($t) => $t->kind === 'team'));
echo "Signed in as {$me->name}; teams: " . implode(', ', $teams) . "\n";

$calls = $conv->calls(limit: 20);   // today, newest first
echo "\nCalls today: " . count($calls) . "\n";
foreach ($calls as $b) {
    $when = $b->when ? $b->when->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('H:i') : '--:--';
    printf("  %s  %-9s %-8s %s\n", $when, $b->direction ?? '', $b->callerNumber ?? '', $b->sentiment ?? '');
}

$tasks = $conv->openTasks();
echo "\nOpen tasks: " . count($tasks) . "\n";
foreach (array_slice($tasks, 0, 10) as $t) {
    printf("  %-10s  %s\n", $t->dueDate ?? 'no date', $t->title);
}

$alerts = $conv->alerts(limit: 20);
echo "\nAlerts today: " . count($alerts) . "\n";
foreach ($alerts as $a) {
    echo '  ' . implode(', ', $a->alerts) . '  call ' . $conv->reference($a)->id . "\n";
}
