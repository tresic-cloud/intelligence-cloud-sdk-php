<?php
/**
 * Look after the people of a customer: change a license, move a person, change a line, remove a
 * person, and check that the line lists match. Admin login. Every helper is safe to run again.
 *
 *   IC_ADMIN_EMAIL=… IC_ADMIN_PASSWORD=… COMPANY_ID=… php examples/manage_people.php
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;

$ic = new Client(email: getenv('IC_ADMIN_EMAIL'), password: getenv('IC_ADMIN_PASSWORD'));
$companyId = (string) getenv('COMPANY_ID');   // helpers take a Customer or its company id
$accounts = $ic->accounts;
$customer = $accounts->getCustomer($companyId);
[$main, $east] = [$customer->teams[0], $customer->teams[1] ?? null];

try {
    $sam = $accounts->addBaseUser($customer, new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $main, '2101');

    // Sam becomes a manager: their line moves to Management, they get the team's groups and lines.
    $accounts->changeLicense($customer, $sam->userId, 'base_manager', teams: [$main]);
    // …and back to a Base User, keeping one team and their own line.
    $accounts->changeLicense($customer, $sam->userId, 'base_user', teams: [$main]);

    if ($east !== null) {
        $moved = $accounts->moveUser($customer, $sam->userId, $main, $east);
        echo $moved->notes[0] . "\n";           // call history stays with the old team
    }
    $accounts->changeLine($customer, $sam->userId, '2101', '2106');

    foreach ($accounts->listMembers($customer, license: 'base_user') as $m) {
        echo "{$m->userId} " . implode(',', $m->lines) . "\n";
    }
    $report = $accounts->licenseReport($customer);
    echo "{$report->baseUser} Base Users, {$report->baseManager} Base Managers, {$report->teams} teams\n";

    // See what would change, then make the line lists match the people.
    $dry = $accounts->syncLines($customer, dryRun: true);
    foreach ($dry->teams as $t) {
        echo "{$t->team}: " . ($t->isEmpty() ? 'in step' : 'differs') . "\n";
    }

    $summary = $accounts->removeUser($customer, $sam->userId);
    echo 'released lines: ' . implode(',', $summary->releasedLines) . "\n";
} catch (AccountError $e) {
    fwrite(STDERR, "stopped at {$e->step}: {$e->cause()->getMessage()}\n");   // run again to continue
    exit(1);
}
