<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Support;

use IntelligenceCloud\Accounts\AlertSetting;
use IntelligenceCloud\Accounts\AlertSettings;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\Customer;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;

/** Shared fixtures for the account-layer tests: the Riverbend Auto Group scenario. */
abstract class AccountsTestCase extends TestCase
{
    protected const COMPANY = 'Riverbend Auto Group';
    protected const MGMT = 'Riverbend Auto Group - Management';
    protected const THREAT = ['example threat one', 'example threat two'];
    protected const UPSET = ['example upset one'];
    protected const ALERT_GROUPS = ['Customer Threats', 'Upset Customers', 'Low Sentiment Calls'];
    protected const ALL_PRODUCTS = ['after-call-copilot', 'first-alert-copilot', 'insights-hub'];

    protected FakeServer $api;
    protected Client $client;

    protected function setUp(): void
    {
        $this->api = new FakeServer();
        $this->client = $this->faked($this->api);
    }

    protected static function teamSpec(string $name = 'Riverbend - Main', string $zip = '62701'): TeamSpec
    {
        return new TeamSpec(name: $name, street: '1 River Rd', city: 'Springfield', state: 'IL', country: 'US', zipcode: $zip, vertical: 'service-providers');
    }

    protected static function east(): TeamSpec
    {
        return new TeamSpec(name: 'Riverbend - East', street: '9 Lake St', city: 'Springfield', state: 'IL', country: 'US', zipcode: '62702', vertical: 'service-providers');
    }

    protected static function conn(): ConnectorSpec
    {
        return ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend.example.com', 'test-key-123');
    }

    protected static function eastConn(): ConnectorSpec
    {
        return ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend-east.example.com', 'test-key-456');
    }

    protected static function alerts(): AlertSettings
    {
        return new AlertSettings(customerThreat: new AlertSetting(phrases: self::THREAT), upsetCustomer: new AlertSetting(phrases: self::UPSET));
    }

    /** @param array<string,mixed> $over named CustomerSpec arguments to change */
    protected static function spec(array $over = []): CustomerSpec
    {
        $base = [
            'companyName' => self::COMPANY,
            'admin' => new PersonSpec('pat@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
            'team' => self::teamSpec(),
            'connector' => self::conn(),
            'alerts' => self::alerts(),
            'mfaOff' => true,
            'ssoDomain' => 'riverbend.example.com',
        ];
        return new CustomerSpec(...array_replace($base, $over));
    }

    protected static function person(int $n): PersonSpec
    {
        return new PersonSpec(email: "user{$n}@example.com", firstName: 'U', lastName: (string) $n);
    }

    protected function createCustomer(): Customer
    {
        return $this->client->accounts->createCustomer(self::spec());
    }

    /** Monitor-all off everywhere, no alert email on for anyone, no rules at Management. */
    protected function invariants(): void
    {
        self::assertNotContains(true, $this->api->ihConfig, 'monitor all numbers is on somewhere');
        foreach ($this->api->emailPrefs as $key => $p) {
            self::assertFalse($p['masterEnabled'], "alert email is on for $key");
        }
        $mgmt = [];
        foreach ($this->api->locations as $lid => $loc) {
            if (str_ends_with($loc['location_name'], ' - Management')) {
                $mgmt[] = $lid;
            }
        }
        foreach ($this->api->rules as $r) {
            self::assertNotContains($r['location_id'], $mgmt, 'Management has an alert rule');
        }
    }

    /** @return list<array{0:string,1:string}> */
    protected function writesSince(int $start): array
    {
        return $this->api->writes($start);
    }

    protected function assertNoWritesSince(int $start, string $message = ''): void
    {
        self::assertSame([], $this->api->writes($start), $message);
    }

    /** Run $fn, which must stop with an AccountError; return it. */
    protected function accountError(callable $fn): AccountError
    {
        try {
            $fn();
        } catch (AccountError $e) {
            return $e;
        }
        self::fail('Expected an AccountError');
    }
}
