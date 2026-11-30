<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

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
        'add_team (2nd team)' => [null, 24],
        'add_team (10th team)' => [null, 24],
        'create_customer, re-run' => [18, 18],
        'add_base_user' => [36, 90],
        'add_base_manager (every team)' => [33, 168],
        'activate_alerts' => [18, 117],
        'activate_alerts (company id)' => [25, 142],
        'sync_lines' => [12, 57],
        'license_report' => [10, 37],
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
        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->activateAlerts($seeded->customer);
        $out['activate_alerts'] = count($api->requests) - $start;

        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->activateAlerts($seeded->companyId());
        $out['activate_alerts (company id)'] = count($api->requests) - $start;
        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->syncLines($seeded->customer, dryRun: true);
        $out['sync_lines'] = count($api->requests) - $start;
        $start = count($api->requests);
        $api->client(role: 'admin')->accounts->licenseReport($seeded->customer);
        $out['license_report'] = count($api->requests) - $start;

        $ids = $api->seedCalls(3);
        $start = count($api->requests);
        $api->client(role: 'user')->conversations->calls();
        $out['calls (one page)'] = count($api->requests) - $start;
        $start = count($api->requests);
        $api->client(role: 'user')->conversations->brief($ids[0]);
        $out['brief'] = count($api->requests) - $start;
        return $out;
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
