<?php
/**
 * A person's day: today's calls, open tasks and alerts. The person's own login.
 *
 *   IC_DATA_EMAIL=… IC_DATA_PASSWORD=… php examples/my_day.php
 *
 * Caller numbers are shown as their last four digits. The debug and string forms of a brief show
 * only its id and time, so this script prints the fields it means to show and logs nothing.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\WrongLoginError;

$ic = new Client(email: getenv('IC_DATA_EMAIL'), password: getenv('IC_DATA_PASSWORD'));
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
