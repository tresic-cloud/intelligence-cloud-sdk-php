<?php
/**
 * Create a customer, add a Base User and a Base Manager, then switch the alerts on. Admin login.
 *
 * Dry run by default: prints what it would do. Pass --apply to make the changes.
 * Phrase lists come from you (ask your Tresic contact): put each list one phrase per line in the
 * files named by IC_THREAT_PHRASES_FILE and IC_UPSET_PHRASES_FILE. Without them the customer is
 * still created, and the two phrase alerts are listed in $customer->pending until setAlerts adds
 * them. Running it again with the same input changes nothing.
 *
 *   IC_ADMIN_EMAIL=… IC_ADMIN_PASSWORD=… IC_PBX_API_KEY=… php examples/create_customer.php --apply
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use IntelligenceCloud\Accounts\{AlertSetting, AlertSettings, ConnectorSpec, CustomerSpec, PersonSpec, TeamSpec};
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;

/** @return list<string>|null */
function phrases(string $envName): ?array
{
    $path = getenv($envName);
    if ($path === false || $path === '') {
        return null;
    }
    $lines = array_values(array_filter(array_map('trim', file($path, FILE_IGNORE_NEW_LINES) ?: [])));
    return $lines ?: null;
}

$threat = phrases('IC_THREAT_PHRASES_FILE');
$upset = phrases('IC_UPSET_PHRASES_FILE');
$spec = new CustomerSpec(
    companyName: 'Riverbend Dental',
    admin: new PersonSpec('pat.lee@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
    team: new TeamSpec('Riverbend - Main', '1 River Rd', 'Springfield', 'IL', 'US', '62701', vertical: getenv('IC_VERTICAL') ?: '<vertical id or key>'),
    connector: ConnectorSpec::netsapiens(
        getenv('IC_PBX_API_URL') ?: 'https://pbx.example.com/ns-api/v2',
        getenv('IC_PBX_DOMAIN') ?: 'riverbend.example.com',
        (string) getenv('IC_PBX_API_KEY'),
    ),
    alerts: new AlertSettings(
        customerThreat: $threat ? new AlertSetting(phrases: $threat) : null,
        upsetCustomer: $upset ? new AlertSetting(phrases: $upset) : null,
    ),
    companyId: getenv('IC_COMPANY_ID') ?: null,   // store $customer->companyId after the first run
    mfaOff: true,
);
$user = new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz');
$manager = new PersonSpec('dana.cho@example.com', 'Dana', 'Cho');

if (!in_array('--apply', $argv, true)) {
    echo "Would create '{$spec->companyName}' with team '{$spec->team->name}' and '{$spec->companyName} - Management', a connector on each,\n";
    echo "five groups on the team, the weekly reports group at Management, and the alerts switched off;\n";
    echo "then add Base User {$user->email} on line 2101 and Base Manager {$manager->email} (own line 2001),\n";
    echo 'and switch the alerts on. Phrase lists: ' . ($threat && $upset ? 'loaded' : 'missing (those alerts stay pending)') . "\n";
    echo "Run with --apply to make the changes.\n";
    exit(0);
}

$admin = new Client(email: getenv('IC_ADMIN_EMAIL'), password: getenv('IC_ADMIN_PASSWORD'));
try {
    $customer = $admin->accounts->createCustomer($spec);
    $team = $customer->teams[0];
    echo "company {$customer->companyId} team {$team->locationId} connector {$team->connectorStatus} {$team->connectorStateReason}\n";
    if ($customer->pending) {
        echo 'pending: ' . implode(', ', $customer->pending) . "\n";
    }
    // Invitations are emailed last, once each person's lines are mapped. invite: false holds them back.
    $admin->accounts->addBaseUser($customer, $user, $team, '2101', invite: false);
    $admin->accounts->addBaseManager($customer, $manager, [$team], line: '2001', invite: false);
    $result = $admin->accounts->activateAlerts($customer);
    echo 'alerts switched on: ' . count($result->switchedOn) . ' teams without a manager: ' . count($result->noManager) . "\n";
    echo 'invitations sent: ' . count($admin->accounts->sendInvitations($customer)) . "\n";
} catch (AccountError $e) {
    // Log the step and the error, not the content. Run the script again to continue.
    fwrite(STDERR, "stopped at {$e->step}: {$e->cause()->getMessage()}\n");
    exit(1);
}
