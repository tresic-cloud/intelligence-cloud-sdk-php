<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\TestCase;

/** A Customer you hold stays current: its fields read through to the layout the helpers last saw. */
final class LiveCustomerTest extends TestCase
{
    private static function team(string $n): TeamSpec
    {
        return new TeamSpec('Riverbend - ' . $n, '1 River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers');
    }

    private static function conn(string $n): ConnectorSpec
    {
        return ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', $n . '.example.com', 'example-key');
    }

    public function testAddTeamIsVisibleOnTheObjectYouPassedIn(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $c = $api->client();
        $cust = $seeded->customer;
        $before = count($cust->teams);
        $c->accounts->addTeam($cust, self::team('North'), self::conn('north'));
        self::assertSame($before + 1, count($cust->teams));
        self::assertNotNull($cust->refreshedAt);
    }

    public function testAnObjectMadeStaleByAnotherCallerIsReReadBeforeTheHelperActs(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $mine = $seeded->customer;
        $c = $api->client();
        $theirs = $c->accounts->getCustomer($seeded->companyId());
        $c->accounts->addTeam($theirs, self::team('East'), self::conn('east'));
        self::assertCount(count($mine->teams), $mine->teams); // nothing has re-read yet
        $api->resetLog();
        $c->accounts->addBaseUser($mine, new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $mine->teams[0]->locationId, '2998');
        self::assertGreaterThan(0, $api->count('GET', '/companies/[^/]+/locations'));
        $ids = array_map(static fn ($t) => $t->locationId, $theirs->teams);
        $mineIds = array_map(static fn ($t) => $t->locationId, $mine->teams);
        sort($ids);
        sort($mineIds);
        self::assertSame($ids, $mineIds);
    }

    public function testALocationOfAnotherCustomerIsRefused(): void
    {
        $api = new FakeApi();
        $a = $api->seedCustomer();
        $c = $api->client();
        $other = $c->accounts->createCustomer(new CustomerSpec(
            companyName: 'Lakeside Dental Group',
            admin: new PersonSpec('kim.diaz@example.com', 'Kim', 'Diaz', phoneNumber: '+15555550111'),
            team: new TeamSpec('Lakeside - Main', '2 Lake Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers'),
            connector: self::conn('lakeside'),
            mfaOff: true,
        ));
        $foreign = $other->teams[0];
        $this->expectException(InvalidRequestError::class);
        $c->accounts->addBaseUser($a->customer, new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $foreign, '2998');
    }

    public function testTheFieldsAreReadOnly(): void
    {
        $api = new FakeApi();
        $cust = $api->seedCustomer()->customer;
        $this->expectException(\LogicException::class);
        $cust->teams = [];
    }
}
