<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Tests\Unit\Support\AccountsTestCase;

final class CostTest extends AccountsTestCase
{
    public function testAHelperReadsTheLayoutOncePerCall(): void
    {
        $acc = $this->client->accounts;
        $cust = $acc->createCustomer(self::spec());
        for ($i = 2; $i <= 10; $i++) {
            $acc->addTeam($cust->companyId, new TeamSpec(name: "Team $i", street: 's', city: 'c', state: 'IL', country: 'US', zipcode: '62701', vertical: 'service-providers'),
                ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', "t$i.example.com", 'test-key-123'));
        }
        $cust = $acc->getCustomer($cust->companyId);
        self::assertCount(10, $cust->teams);
        $start = $this->api->mark();
        $acc->addBaseUser($cust, self::person(1), $cust->teams[5], '2101', invite: false);
        $calls = array_slice($this->api->calls, $start);
        $count = static fn (string $rx) => count(array_filter($calls, static fn ($c) => $c[0] === 'GET' && preg_match('#^/api/v1' . $rx . '$#', $c[1])));
        // the layout read: one group list, one rule list and one connector list per location (10 teams + Management)
        self::assertSame(11, $count('/locations/[^/]+/user-groups'));
        self::assertSame(11, $count('/locations/[^/]+/first-alert/rules'));
        self::assertSame(1, $count('/companies/[^/]+/locations'));
        self::assertSame(1, $count('/companies/[^/]+'));
        fwrite(STDERR, 'requests for one addBaseUser on 10 teams: ' . count($calls) . "\n");
    }
}
