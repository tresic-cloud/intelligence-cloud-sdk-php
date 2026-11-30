<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Accounts\AlertSetting;
use IntelligenceCloud\Accounts\AlertSettings;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins how many requests the common helpers make, measured against the public fake (sign-in not
 * counted; every measurement uses a fresh client, so GET /me is included). The README's "How many
 * requests" table quotes these numbers: change both together. They are the same numbers the Python SDK
 * pins for the same rule (one live location read per helper, and group and rule ids taken from a live
 * listing of each team touched).
 */
final class RequestCountsTest extends TestCase
{
    /** helper => [1-team customer, 10-team customer] */
    private const EXPECTED = [
        'create_customer' => [34, 34],
        'add_team (2nd team)' => [null, 23],
        'add_team (10th team)' => [null, 23],
        'create_customer, re-run' => [18, 18],
        'add_base_user' => [36, 90],
        'add_base_manager (every team)' => [32, 158],
        'activate_alerts (Customer)' => [15, 105],
        'set_alerts (both phrase alerts, Customer)' => [8, 62],
        'activate_alerts (company id)' => [21, 120],
        'sync_lines (Customer)' => [11, 65],
        'sync_lines (company id)' => [19, 100],
        'license_report (Customer)' => [8, 35],
        'license_report (company id)' => [16, 70],
        'calls (one page)' => [2, 2],
        'brief' => [3, 3],
    ];


    private static function spec(?string $companyId = null): CustomerSpec
    {
        return new CustomerSpec(
            companyName: 'Riverbend Auto Group',
            admin: new PersonSpec('pat.lee@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
            team: new TeamSpec('Riverbend - Main', '100 River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers'),
            connector: ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend1.example.com', 'example-key'),
            companyId: $companyId,
            mfaOff: true,
        );
    }

    /** @return array<string,int|null> */
    private function measure(int $teams): array
    {
        $out = [];
        $api = new FakeApi();
        $start = count($api->requests);
        $cust = $api->client(role: 'admin')->accounts->createCustomer(self::spec());
        $out['create_customer'] = count($api->requests) - $start;
        $out['add_team (2nd team)'] = $out['add_team (10th team)'] = null;
        for ($i = 1; $i < $teams; $i++) {
            $start = count($api->requests);
            $api->client(role: 'admin')->accounts->addTeam(
                $cust,
                new TeamSpec('Riverbend - Team ' . ($i + 1), (100 + $i) . ' River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers'),
                ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend' . ($i + 1) . '.example.com', 'example-key'),
            );
            if ($i === 1) {
                $out['add_team (2nd team)'] = count($api->requests) - $start;
            }
            if ($i === 9) {
                $out['add_team (10th team)'] = count($api->requests) - $start;
            }
        }
        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->createCustomer(self::spec($cust->companyId));
        $out['create_customer, re-run'] = count($api->requests) - $start;

        $api = new FakeApi();
        $seeded = $api->seedCustomer(teams: $teams); // two Base Users per team and one manager on every team
        $start = count($api->requests);
        // by company id, as most callers store it: the layout is read first
        $api->client(role: 'admin')->accounts->addBaseUser($seeded->companyId(), new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $seeded->customer->teams[0]->locationId, '2999');
        $out['add_base_user'] = count($api->requests) - $start;
        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->addBaseManager($seeded->customer, new PersonSpec('lee.park@example.com', 'Lee', 'Park'), $seeded->customer->teams, line: '2002');
        $out['add_base_manager (every team)'] = count($api->requests) - $start;
        $calls = [
            // each on a freshly seeded customer: two Base Users per team, one manager, alert rules off
            'activate_alerts (Customer)' => static fn ($a, $sc) => $a->activateAlerts($sc->customer),
            'activate_alerts (company id)' => static fn ($a, $sc) => $a->activateAlerts($sc->companyId()),
            'set_alerts (both phrase alerts, Customer)' => static fn ($a, $sc) => $a->setAlerts($sc->customer, new AlertSettings(
                customerThreat: new AlertSetting(phrases: ['example phrase one']),
                upsetCustomer: new AlertSetting(phrases: ['example phrase two']))),
            'sync_lines (Customer)' => static fn ($a, $sc) => $a->syncLines($sc->customer),
            'sync_lines (company id)' => static fn ($a, $sc) => $a->syncLines($sc->companyId()),
            'license_report (Customer)' => static fn ($a, $sc) => $a->licenseReport($sc->customer),
            'license_report (company id)' => static fn ($a, $sc) => $a->licenseReport($sc->companyId()),
        ];
        foreach ($calls as $label => $call) {
            $fresh = new FakeApi();
            $sc = $fresh->seedCustomer(teams: $teams);
            $start = count($fresh->requests);
            $call($fresh->client(role: 'admin')->accounts, $sc);
            $out[$label] = count($fresh->requests) - $start;
        }

        $ids = $api->seedCalls(3);
        $start = count($api->requests);
        $api->client(role: 'user')->conversations->calls();
        $out['calls (one page)'] = count($api->requests) - $start;
        $start = count($api->requests);
        $api->client(role: 'user')->conversations->brief($ids[0]);
        $out['brief'] = count($api->requests) - $start;
        return $out;
    }

    /** A ten-team customer end to end with a Customer object: create, nine addTeam, both phrase alerts, one manager per team, three Base Users per team, activate. */
    private function tenTeamSetup(): int
    {
        $api = new FakeApi();
        $acc = $api->client(role: 'admin')->accounts;
        $cust = $acc->createCustomer(self::spec());
        for ($i = 1; $i < 10; $i++) {
            $acc->addTeam($cust, new TeamSpec('Riverbend - Team ' . ($i + 1), (100 + $i) . ' River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers'),
                ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend' . ($i + 1) . '.example.com', 'example-key'));
        }
        $acc->setAlerts($cust, new AlertSettings(customerThreat: new AlertSetting(phrases: ['example phrase one']), upsetCustomer: new AlertSetting(phrases: ['example phrase two'])));
        foreach ($cust->teams as $i => $t) {
            $acc->addBaseManager($cust, new PersonSpec("manager$i@example.com", 'Team', "Manager $i"), [$t], line: sprintf('20%02d', $i), invite: false);
            for ($j = 0; $j < 3; $j++) {
                $acc->addBaseUser($cust, new PersonSpec("user$i$j@example.com", 'Base', "User $i$j"), $t, sprintf('3%02d%d', $i, $j), invite: false);
            }
        }
        $acc->activateAlerts($cust);
        return count($api->requests);
    }

    public function testTenTeamSetupTotal(): void
    {
        self::assertSame(2497, $this->tenTeamSetup()); // about 8.3 minutes at the published 5 requests a second
    }

    /** @return array<string,array{0:int,1:int}> */
    public static function columns(): array
    {
        return ['1-team customer' => [0, 1], '10-team customer' => [1, 10]];
    }

    #[DataProvider('columns')]
    public function testRequestCounts(int $col, int $teams): void
    {
        $want = [];
        foreach (self::EXPECTED as $k => $v) {
            $want[$k] = $v[$col];
        }
        self::assertEquals($want, $this->measure($teams));
    }
}
