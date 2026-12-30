<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Accounts\Accounts;
use IntelligenceCloud\Accounts\AlertSetting;
use IntelligenceCloud\Accounts\AlertSettings;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\Customer;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamRules;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\ConnectorError;
use IntelligenceCloud\Exception\ExtensionMappingError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Tests\Unit\Support\AccountsTestCase;
use IntelligenceCloud\Tests\Unit\Support\FakeServer;
use PHPUnit\Framework\Attributes\DataProvider;

/** The account layer against the in-memory fake API. */
final class AccountsTest extends AccountsTestCase
{
    // ------------------------------------------------------------------ create

    public function testCreateFollowsTheSetupFlow(): void
    {
        $cust = $this->createCustomer();
        $order = [['POST', '/resellers/[^/]+/companies'], ['PATCH', '/companies/[^/]+'], ['POST', '/companies/[^/]+/domains'],
            ['POST', '/companies/[^/]+/locations'], ['POST', '/locations/[^/]+/connectors'], ['POST', '/locations/[^/]+/user-groups'],
            ['POST', '/locations/[^/]+/first-alert/rules'], ['POST', '/locations/[^/]+/insights-hub/setup']];
        $seq = $this->api->writes();
        $pos = -1;
        foreach ($order as [$m, $pat]) {
            $found = null;
            foreach ($seq as $i => [$mm, $pp]) {
                if ($i > $pos && $mm === $m && preg_match("#^$pat$#", $pp)) {
                    $found = $i;
                    break;
                }
            }
            self::assertNotNull($found, "no $m $pat after write #$pos");
            $pos = $found;
        }
        $company = $this->api->companies[$cust->companyId];
        self::assertFalse($company['mfa_enforced']);
        self::assertSame(self::ALL_PRODUCTS, $company['enabled_products']);
        $team = $cust->teams[0];
        $mgmt = $cust->management;
        self::assertSame(['Riverbend - Main', 'team', self::MGMT, 'management'], [$team->name, $team->kind, $mgmt->name, $mgmt->kind]);
        self::assertSame(2, $this->api->count('POST', '/companies/[^/]+/locations'));
        // five groups on the team, the weekly reports group at Management
        $names = array_column(array_filter($this->api->groups, fn ($g) => $g['location_id'] === $team->locationId), 'group_name');
        $want = array_values(Accounts::TEAM_GROUPS);
        sort($names);
        sort($want);
        self::assertSame($want, $names);
        self::assertSame(['Insights Hub Weekly Reports'], array_values(array_column(array_filter($this->api->groups, fn ($g) => $g['location_id'] === $mgmt->locationId), 'group_name')));
        // three rules, switched off, each routed to its group, at the documented levels and priorities
        $ct = $this->api->rule($team->locationId, 'Customer Threat');
        $uc = $this->api->rule($team->locationId, 'Upset Customer');
        $ls = $this->api->rule($team->locationId, 'Low Sentiment');
        self::assertSame(['high', 'medium', 'low'], [$ct['priority'], $uc['priority'], $ls['priority']]);
        self::assertEquals([['trigger_type' => 'sentiment', 'config' => ['operator' => 'lt', 'threshold' => -20]],
            ['trigger_type' => 'keyword_match', 'config' => ['keywords' => self::THREAT, 'match_logic' => 'any']]], $ct['triggers']);
        self::assertSame(-20, $uc['triggers'][0]['config']['threshold']);
        self::assertSame(self::UPSET, $uc['triggers'][1]['config']['keywords']);
        self::assertEquals([['trigger_type' => 'sentiment', 'config' => ['operator' => 'lt', 'threshold' => -40]]], $ls['triggers']);
        self::assertSame(['all', 'all', 'any'], [$ct['match_logic'], $uc['match_logic'], $ls['match_logic']]);
        self::assertSame([['id' => $team->groups->customerThreats]], $ct['groups']);
        self::assertSame([['id' => $team->groups->upsetCustomers]], $uc['groups']);
        self::assertSame([['id' => $team->groups->lowSentimentCalls]], $ls['groups']);
        foreach ($this->api->rules as $r) {
            self::assertFalse($r['enabled']);
        }
        self::assertSame([$ct['id'], $uc['id'], $ls['id']], [$team->rules->customerThreat, $team->rules->upsetCustomer, $team->rules->lowSentiment]);
        self::assertEquals(new TeamRules(), $mgmt->rules);
        // a connector on each location, named "<location> phone system"
        $cn = array_column($this->api->connectors, 'name');
        sort($cn);
        $wantNames = [self::MGMT . ' phone system', 'Riverbend - Main phone system'];
        sort($wantNames);
        self::assertSame($wantNames, $cn);
        self::assertSame('active', $team->connectorStatus);
        self::assertSame('active', $mgmt->connectorStatus);
        self::assertNotSame($team->connectorId, $mgmt->connectorId);
        self::assertSame([$team->groups->insightsHubAccess], $this->api->ihSetup[$team->locationId]['group_access']);
        self::assertSame(['name' => '_ic-verify.riverbend.example.com', 'value' => 'abc'], $cust->ssoTxtRecord);
        self::assertSame([], $cust->pending);
        self::assertContains('company', $cust->created);
        foreach ($this->api->bodies as [$m, $p, $b]) {
            if ($m === 'POST' && str_ends_with($p, '/locations')) {
                $keys = array_keys($b);
                sort($keys);
                self::assertSame(['city', 'country', 'enabled_products', 'location_name', 'state', 'street', 'vertical_id', 'zipcode'], $keys);
                break;
            }
        }
        $this->invariants();
    }

    public function testRerunWritesNothing(): void
    {
        $customer = $this->createCustomer();
        $start = $this->api->mark();
        $again = $this->client->accounts->createCustomer(self::spec(['companyId' => $customer->companyId]));
        $this->assertNoWritesSince($start);
        self::assertSame($customer->companyId, $again->companyId);
        self::assertSame($customer->teams[0]->locationId, $again->teams[0]->locationId);
        self::assertEquals($customer->teams[0]->rules, $again->teams[0]->rules);
        self::assertEquals($customer->management->groups, $again->management->groups);
        self::assertSame([], $again->created);
        self::assertNotSame([], $again->existing);
    }

    public function testRerunSwitchesMonitorAllOff(): void
    {
        $customer = $this->createCustomer();
        $this->api->ihConfig[$customer->teams[0]->locationId] = true;
        $this->api->ihConfig[$customer->management->locationId] = true;
        $this->client->accounts->createCustomer(self::spec());
        self::assertNotContains(true, $this->api->ihConfig);
    }

    public function testCreateWithoutPhrasesLeavesThemPending(): void
    {
        $cust = $this->client->accounts->createCustomer(self::spec(['alerts' => null]));
        $team = $cust->teams[0];
        self::assertSame(['customer_threat', 'upset_customer'], $cust->pending);
        self::assertSame(['Low Sentiment'], array_values(array_column($this->api->rules, 'name')));
        self::assertCount(5, array_filter($this->api->groups, fn ($g) => $g['location_id'] === $team->locationId));
        $changed = $this->client->accounts->setAlerts($cust, self::alerts());
        self::assertCount(2, $changed);
        self::assertSame([], $this->client->accounts->getCustomer($cust->companyId)->pending);
        self::assertSame(self::THREAT, $this->api->rule($team->locationId, 'Customer Threat')['triggers'][1]['config']['keywords']);
        $start = $this->api->mark();
        self::assertSame([], $this->client->accounts->setAlerts($cust, self::alerts()));
        $this->assertNoWritesSince($start);
    }

    public function testAlertLevelsAndPhrasesChangeIndependently(): void
    {
        $customer = $this->createCustomer();
        $lid = $customer->teams[0]->locationId;
        $this->client->accounts->setAlerts($customer, new AlertSettings(customerThreat: new AlertSetting(sentimentBelow: -30), lowSentiment: new AlertSetting(sentimentBelow: -55)));
        $ct = $this->api->rule($lid, 'Customer Threat');
        self::assertSame(-30, $ct['triggers'][0]['config']['threshold']);
        self::assertSame(self::THREAT, $ct['triggers'][1]['config']['keywords']);
        self::assertSame(-55, $this->api->rule($lid, 'Low Sentiment')['triggers'][0]['config']['threshold']);
        $this->client->accounts->setAlerts($customer, new AlertSettings(customerThreat: new AlertSetting(phrases: ['example new'])));
        $ct = $this->api->rule($lid, 'Customer Threat');
        self::assertSame(-30, $ct['triggers'][0]['config']['threshold']);
        self::assertSame(['example new'], $ct['triggers'][1]['config']['keywords']);
        self::assertSame(self::UPSET, $this->api->rule($lid, 'Upset Customer')['triggers'][1]['config']['keywords']);
    }

    /** @return array<string,array{0:\Closure():AlertSetting}> */
    public static function badAlertSettings(): array
    {
        return [
            'level zero' => [fn () => new AlertSetting(sentimentBelow: 0)],
            'level -101' => [fn () => new AlertSetting(sentimentBelow: -101)],
            'empty phrases' => [fn () => new AlertSetting(phrases: [])],
            'blank phrases' => [fn () => new AlertSetting(phrases: ['  ', ''])],
        ];
    }

    #[DataProvider('badAlertSettings')]
    public function testBadAlertSettingsAreRefusedBeforeAnyWrite(\Closure $make): void
    {
        try {
            $this->client->accounts->createCustomer(self::spec(['alerts' => new AlertSettings(customerThreat: $make())]));
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        try {
            $this->client->accounts->createCustomer(self::spec(['alerts' => new AlertSettings(lowSentiment: new AlertSetting(phrases: ['x']))]));
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        self::assertSame([], $this->api->writes());
    }

    public function testPhrasesGivenAsOneStringAreRefusedByTheType(): void
    {
        // Python checks this at run time; PHP's types refuse it at the call, so nothing is ever sent.
        $this->expectException(\TypeError::class);
        new AlertSetting(phrases: 'one phrase'); // @phpstan-ignore-line
    }

    public function testSetAlertsKeepsOnOffState(): void
    {
        $customer = $this->createCustomer();
        $lid = $customer->teams[0]->locationId;
        $ctId = $this->api->ruleId($lid, 'Customer Threat');
        $this->api->rules[$ctId]['enabled'] = true;
        $this->client->accounts->setAlerts($customer, new AlertSettings(customerThreat: new AlertSetting(sentimentBelow: -25)));
        self::assertTrue($this->api->rule($lid, 'Customer Threat')['enabled']);
        self::assertFalse($this->api->rule($lid, 'Upset Customer')['enabled']);
    }

    public function testInactiveCompanyNeedsReactivate(): void
    {
        $customer = $this->createCustomer();
        $this->api->companies[$customer->companyId]['is_active'] = false;
        try {
            $this->client->accounts->createCustomer(self::spec());
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        $this->client->accounts->createCustomer(self::spec(['reactivate' => true]));
        self::assertTrue($this->api->companies[$customer->companyId]['is_active']);
    }

    public function testManagementNameIsReserved(): void
    {
        $this->expectException(InvalidRequestError::class);
        try {
            $this->client->accounts->createCustomer(self::spec(['team' => self::teamSpec(self::MGMT)]));
        } finally {
            self::assertSame([], $this->api->writes());
        }
    }

    public function testUserLoginIsRefused(): void
    {
        $api = new FakeServer(role: 'frontline_user');
        try {
            $this->faked($api)->accounts->createCustomer(self::spec());
            self::fail('expected WrongLoginError');
        } catch (WrongLoginError $e) {
            self::assertStringContainsString('administrator', $e->getMessage());
            self::assertSame([], $api->writes());
        }
    }

    // ------------------------------------------------------------------ company matching

    public function testSameNameOtherContactIsRefusedBeforeAnyWrite(): void
    {
        $this->api->addCompany(self::COMPANY, 'someone.else@example.com');
        try {
            $this->client->accounts->createCustomer(self::spec());
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame('company_name_conflict', $e->errorCode);
            self::assertStringContainsString('companyId', $e->getMessage());
            self::assertSame([], $this->api->writes());
        }
    }

    public function testSameNameAndContactIsReused(): void
    {
        $cid = $this->api->addCompany(self::COMPANY, 'PAT@example.com ');
        $cust = $this->client->accounts->createCustomer(self::spec());
        self::assertSame($cid, $cust->companyId);
        self::assertContains('company', $cust->existing);
        self::assertSame(0, $this->api->count('POST', '/resellers/[^/]+/companies'));
        self::assertSame(self::ALL_PRODUCTS, $this->api->companies[$cid]['enabled_products']);
    }

    public function testExplicitCompanyIdWins(): void
    {
        $this->api->addCompany(self::COMPANY, 'other@example.com');
        $mine = $this->api->addCompany(self::COMPANY . ' (East)', 'pat@example.com');
        self::assertSame($mine, $this->client->accounts->createCustomer(self::spec(['companyId' => $mine]))->companyId);
    }

    // ------------------------------------------------------------------ connectors

    public function testConnectorSpecHidesSecrets(): void
    {
        $cs = new ConnectorSpec('examplepbx', ['host' => 'pbx.example.com', 'client_secret' => 'S3CRET', 'API_TOKEN' => 'T0KEN', 'password' => 'PW']);
        $text = print_r($cs, true) . json_encode($cs) . (string) $cs . print_r($cs->redactedConfig(), true) . print_r(self::conn(), true);
        foreach (['S3CRET', 'T0KEN', 'PW', 'test-key-123'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertStringContainsString('pbx.example.com', $text);
        self::assertSame('S3CRET', $cs->config()['client_secret']);
    }

    public function testConnectorOfAnotherTypeFromTypeAndConfig(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'iclog');
        $old = ini_set('error_log', $log);
        try {
            $other = new ConnectorSpec('examplepbx', ['host' => 'pbx.example.com', 'domain' => 'rb.example', 'api_token' => 'T0KEN-SECRET']);
            $cust = $this->client->accounts->createCustomer(self::spec(['connector' => $other]));
            self::assertSame(['examplepbx'], array_values(array_unique(array_column($this->api->connectors, 'type'))));
            foreach ($this->api->connectors as $c) {
                self::assertSame('pbx.example.com', $c['config']['host']);
            }
            self::assertSame(['host' => 'pbx.example.com', 'domain' => 'rb.example', 'api_token' => 'T0KEN-SECRET'], $this->api->secretsSent[0]);
            self::assertStringNotContainsString('T0KEN-SECRET', print_r($cust, true) . (string) file_get_contents($log));
            $start = $this->api->mark();
            $this->client->accounts->createCustomer(self::spec(['connector' => $other, 'companyId' => $cust->companyId]));
            $this->assertNoWritesSince($start);
        } finally {
            ini_set('error_log', $old === false ? '' : $old);
            unlink($log);
        }
    }

    public function testAnUnlistedConnectorTypeStillReachesTheRequest(): void
    {
        // the platform decides which types exist: the SDK sends type plus settings and checks no list
        $bad = new ConnectorSpec('nosuchpbx', ['api_key' => 'K-SECRET']);
        $this->client->accounts->createCustomer(self::spec(['connector' => $bad]));
        self::assertSame(['nosuchpbx'], array_values(array_unique(array_column($this->api->connectors, 'type'))));
        self::assertSame(0, $this->api->count('GET', '/connector-types'));
    }

    private function createStopsAtConnectors(Client $c, \IntelligenceCloud\Accounts\CustomerSpec $s): AccountError
    {
        $e = $this->accountError(fn () => $c->accounts->createCustomer($s));
        self::assertSame('connectors', $e->step);
        self::assertInstanceOf(Customer::class, $e->result);
        return $e;
    }

    public function testConnectorErrorIsRecordedAndAFixedKeyRepairsIt(): void
    {
        $this->api->connectorOutcome = 'error';
        $err = $this->createStopsAtConnectors($this->client, self::spec(['ssoDomain' => null]));
        $cause = $err->cause();
        self::assertInstanceOf(ConnectorError::class, $cause);
        self::assertSame('invalid_permissions', $cause->stateReason);
        self::assertStringNotContainsString('test-key-123', $err->getMessage());
        $first = $err->result;
        self::assertSame('error', $first->teams[0]->connectorStatus);
        self::assertSame('invalid_permissions', $first->teams[0]->connectorStateReason);
        self::assertNotNull($first->teams[0]->rules->lowSentiment); // the rest is still built
        $this->api->connectorOutcome = 'active';
        $fixed = ConnectorSpec::netsapiens(self::conn()->config()['api_url'], self::conn()->config()['domain'], 'NEW-KEY');
        $again = $this->client->accounts->createCustomer(self::spec(['connector' => $fixed, 'companyId' => $first->companyId, 'ssoDomain' => null]));
        self::assertSame($first->teams[0]->connectorId, $again->teams[0]->connectorId);
        self::assertSame('active', $again->teams[0]->connectorStatus);
        self::assertSame('NEW-KEY', $this->api->connectors[$first->teams[0]->connectorId]['_key']);
        self::assertSame(2, $this->api->count('POST', '/locations/[^/]+/connectors')); // never a second one per location
    }

    public function testSameDomainUnderAnotherNameIsReused(): void
    {
        $customer = $this->createCustomer();
        $renamed = ConnectorSpec::netsapiens(self::conn()->config()['api_url'], strtoupper(self::conn()->config()['domain']), 'KEY', name: 'Phones');
        $again = $this->client->accounts->createCustomer(self::spec(['connector' => $renamed, 'companyId' => $customer->companyId]));
        self::assertSame($customer->teams[0]->connectorId, $again->teams[0]->connectorId);
        self::assertSame(2, $this->api->count('POST', '/locations/[^/]+/connectors'));
        self::assertSame('Phones', $this->api->connectors[$customer->teams[0]->connectorId]['name']);
    }

    public function testSetConnectorAttachesOneLaterAndRefusesAnActiveOne(): void
    {
        $cust = $this->client->accounts->createCustomer(self::spec(['connector' => null, 'ssoDomain' => null]));
        self::assertNull($cust->teams[0]->connectorId);
        self::assertSame([], $this->api->connectors);
        $teams = $this->client->accounts->setConnector($cust, self::conn());
        self::assertSame(['team', 'management'], array_map(fn ($t) => $t->kind, $teams));
        foreach ($teams as $t) {
            self::assertSame('active', $t->connectorStatus);
        }
        $start = $this->api->mark();
        $this->client->accounts->setConnector($cust, self::conn());
        $this->assertNoWritesSince($start);
        try {
            $this->client->accounts->setConnector($cust, self::eastConn());
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        $this->assertNoWritesSince($start);
    }

    // ------------------------------------------------------------------ teams

    public function testAddTeamCopiesTheFirstTeamsAlerts(): void
    {
        $customer = $this->createCustomer();
        $this->client->accounts->setAlerts($customer, new AlertSettings(upsetCustomer: new AlertSetting(sentimentBelow: -35)));
        $east = $this->client->accounts->addTeam($customer, self::east(), self::eastConn());
        self::assertSame('team', $east->kind);
        self::assertSame('active', $east->connectorStatus);
        self::assertCount(2, $this->client->accounts->getCustomer($customer->companyId)->teams);
        self::assertSame(self::THREAT, $this->api->rule($east->locationId, 'Customer Threat')['triggers'][1]['config']['keywords']);
        self::assertSame(-35, $this->api->rule($east->locationId, 'Upset Customer')['triggers'][0]['config']['threshold']);
        foreach ($this->api->rules as $r) {
            if ($r['location_id'] === $east->locationId) {
                self::assertFalse($r['enabled']);
            }
        }
        self::assertCount(5, array_filter($this->api->groups, fn ($g) => $g['location_id'] === $east->locationId));
        $start = $this->api->mark();
        $again = $this->client->accounts->addTeam($customer->companyId, self::east(), self::eastConn());
        self::assertSame($east->locationId, $again->locationId);
        $this->assertNoWritesSince($start);
        try {
            $this->client->accounts->addTeam($customer, self::east(), null); // @phpstan-ignore-line
            self::fail('expected a TypeError');
        } catch (\TypeError) {
            self::assertTrue(true); // the connector is not nullable in PHP: refused by the type, before any request
        }
        $west = new TeamSpec(name: 'Riverbend - West', street: '9 Lake St', city: 'Springfield', state: 'IL', country: 'US', zipcode: '62702', vertical: 'service-providers');
        $other = $this->client->accounts->addTeam($customer, $west, self::eastConn(), alerts: new AlertSettings(lowSentiment: new AlertSetting(sentimentBelow: -60)));
        self::assertSame(-60, $this->api->rule($other->locationId, 'Low Sentiment')['triggers'][0]['config']['threshold']);
        $this->invariants();
    }

    public function testGetCustomerReadsTheLayout(): void
    {
        $customer = $this->createCustomer();
        $this->client->accounts->addTeam($customer, self::east(), self::eastConn());
        $got = $this->client->accounts->getCustomer($customer->companyId);
        self::assertEquals($customer->management, $got->management);
        // the Customer from createCustomer read through to the live state: it has the team addTeam added
        self::assertSame(array_map(fn ($t) => $t->locationId, $got->teams), array_map(fn ($t) => $t->locationId, $customer->teams));
        self::assertCount(2, $got->teams);
        self::assertEquals($customer->teams[0]->groups, $got->teams[0]->groups);
        self::assertEquals($customer->teams[0]->rules, $got->teams[0]->rules);
        self::assertSame([], $got->pending);
        self::assertSame('dom-1', $got->ssoDomainId);
    }

    public function testAnOldLayoutIsReportedWithWhatIsMissing(): void
    {
        $cid = $this->api->addCompany(self::COMPANY, 'pat@example.com');
        $lid = FakeServer::newId();
        $this->api->locations[$lid] = ['id' => $lid, 'company_id' => $cid, 'location_name' => 'Riverbend - Main', 'is_active' => true, 'created_at' => $this->api->tick()];
        $gid = FakeServer::newId();
        $this->api->groups[$gid] = ['id' => $gid, 'location_id' => $lid, 'group_name' => 'Manager Alerts', 'members' => []];
        $got = $this->client->accounts->getCustomer($cid);
        self::assertContains('management location', $got->pending);
        self::assertContains('customer_threat', $got->pending);
        self::assertContains('Riverbend - Main: group Customer Threats', $got->pending);
        self::assertContains('Riverbend - Main: rule Low Sentiment', $got->pending);
    }

    // ------------------------------------------------------------------ people

    public function testAddBaseUser(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], line: '2001', invite: false);
        $start = $this->api->mark();
        $bu = $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101');
        $writes = $this->api->writes($start);
        self::assertStringEndsWith('/users', $writes[0][1]);
        self::assertStringEndsWith("/{$bu->userId}/resend-invitation", $writes[count($writes) - 1][1]);
        $create = null;
        foreach ($this->api->bodies as [$m, $p, $b]) {
            if ($m === 'POST' && str_ends_with($p, '/users') && ($b['email'] ?? null) === 'user1@example.com') {
                $create = $b;
            }
        }
        self::assertFalse($create['send_invitation']);
        self::assertSame([$team->locationId], $create['location_ids']);
        self::assertSame(['after-call-copilot', 'first-alert-copilot'], $this->api->products($bu->userId, $team->locationId));
        self::assertSame([['connector_id' => $team->connectorId, 'monitored_numbers' => ['2101']]], $this->api->mappings[$bu->userId]);
        self::assertSame(['2101'], $this->api->faNumbers($team->locationId));
        self::assertSame(['2101'], $this->api->ihNumbers($team->locationId));
        self::assertSame(['2101'], $this->api->numbers($mgr->userId, $team->connectorId));
        self::assertFalse($this->api->emailPref($team->locationId, $bu->userId)['masterEnabled']);
        self::assertTrue($bu->created);
        self::assertTrue($bu->invited);
        self::assertSame('base_user', $bu->license);
        self::assertSame([$bu->userId], $this->api->invitations);
        $start = $this->api->mark();
        $again = $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101');
        self::assertSame($bu->userId, $again->userId);
        self::assertFalse($again->created);
        self::assertFalse($again->invited);
        $this->assertNoWritesSince($start);
        $this->invariants();
    }

    public function testAddBaseManager(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $mgmt = $customer->management;
        $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $this->client->accounts->addBaseUser($customer, self::person(3), $team, '2103', invite: false);
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], line: '2001', companyReports: true);
        $lines = $mgr->lines;
        sort($lines);
        self::assertSame(['2001', '2101', '2103'], $lines);
        self::assertSame('base_manager', $mgr->license);
        self::assertTrue($mgr->invited);
        self::assertSame(['2001'], $this->api->numbers($mgr->userId, $mgmt->connectorId));
        $teamLines = $this->api->numbers($mgr->userId, $team->connectorId);
        sort($teamLines);
        self::assertSame(['2101', '2103'], $teamLines);
        foreach ([$team->locationId, $mgmt->locationId] as $lid) {
            self::assertSame(self::ALL_PRODUCTS, $this->api->products($mgr->userId, $lid));
        }
        foreach (Accounts::TEAM_GROUPS as $name) {
            self::assertContains($mgr->userId, $this->api->groupMembers($team->locationId, $name));
        }
        self::assertContains($mgr->userId, $this->api->groupMembers($mgmt->locationId, 'Insights Hub Weekly Reports'));
        self::assertNotContains('2001', array_merge($this->api->faNumbers($team->locationId), $this->api->ihNumbers($team->locationId)));
        self::assertFalse($this->api->emailPref($team->locationId, $mgr->userId)['masterEnabled']);
        $other = $this->client->accounts->addBaseManager($customer, self::person(4), [$team]);
        self::assertNotContains($other->userId, $this->api->groupMembers($mgmt->locationId, 'Insights Hub Weekly Reports'));
        // PHP has no keyword-only arguments: the teams list is the third positional argument by design.
        $this->invariants();
    }

    public function testActivateAlertsDoesNotNeedAManager(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $out = $this->client->accounts->activateAlerts($customer);
        // a team with no manager: its alerts go on, and it is reported
        self::assertCount(3, $out->switchedOn);
        self::assertSame(self::ALERT_GROUPS, $out->noManager[0]->missing);
        foreach ($this->api->rules as $r) {
            self::assertTrue($r['enabled']);
        }
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], invite: false);
        $this->api->removeMember($team->groups->upsetCustomers, $mgr->userId);
        $out = $this->client->accounts->activateAlerts($customer);
        self::assertSame([], $out->switchedOn);
        self::assertSame(['Upset Customers'], $out->noManager[0]->missing);
        $this->api->addMember($team->groups->upsetCustomers, $mgr->userId);
        $out = $this->client->accounts->activateAlerts($customer);
        self::assertSame([], $out->switchedOn);
        self::assertSame([], $out->noManager);
        $start = $this->api->mark();
        self::assertSame([], $this->client->accounts->activateAlerts($customer)->switchedOn);
        $this->assertNoWritesSince($start);
    }

    public function testMappingFailureRaisesAccountErrorAndRerunContinues(): void
    {
        $this->api->connectorOutcome = 'error';
        $cust = $this->createStopsAtConnectors($this->client, self::spec(['ssoDomain' => null]))->result;
        $err = $this->accountError(fn () => $this->client->accounts->addBaseUser($cust, self::person(1), $cust->teams[0], '2101'));
        self::assertSame('line', $err->step);
        self::assertInstanceOf(ExtensionMappingError::class, $err->cause());
        self::assertArrayHasKey($err->result->userId, $this->api->users);
        self::assertSame([], $this->api->invitations);
        self::assertEmpty($this->api->faConfig[$cust->teams[0]->locationId] ?? null);
        $this->api->connectors[$cust->teams[0]->connectorId]['status'] = 'active'; // the connector is fixed
        $again = $this->client->accounts->addBaseUser($cust, self::person(1), $cust->teams[0], '2101');
        self::assertSame($err->result->userId, $again->userId);
        self::assertFalse($again->created);
        self::assertTrue($again->invited);
    }

    public function testIntegrationUser(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], invite: false);
        $integ = $this->client->accounts->addIntegrationUser($customer, self::person(9), invite: false);
        self::assertSame('integration', $this->api->users[$integ->userId]['department']);
        self::assertSame(['2101'], $integ->lines);
        self::assertFalse($this->api->emailPref($team->locationId, $integ->userId)['masterEnabled']);
        $this->client->accounts->addBaseUser($customer, self::person(3), $team, '2103', invite: false);
        $nums = $this->api->numbers($integ->userId);
        sort($nums);
        self::assertSame(['2101', '2103'], $nums);
        $by = $this->client->accounts->licenseReport($customer);
        self::assertSame([2, 1, 1, 0, 1], [$by->baseUser, $by->baseManager, $by->integration, $by->other, $by->teams]);
        $out = $this->client->accounts->removeUser($customer, $integ->userId);
        self::assertSame('integration', $out->license);
        self::assertSame([], $out->releasedLines);
        $nums = $this->api->numbers($mgr->userId, $team->connectorId);
        sort($nums);
        self::assertSame(['2101', '2103'], $nums);
        $this->expectException(InvalidRequestError::class);
        $this->client->accounts->addIntegrationUser($customer, new PersonSpec('user8@example.com', 'U', '8', authMethod: 'sso'));
    }

    public function testRemoveUserReleasesOnlyALineNoOneElseHolds(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $a = $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $this->client->accounts->addBaseUser($customer, self::person(3), $team, '2103', invite: false);
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], line: '2001', invite: false);
        $out = $this->client->accounts->removeUser($customer, $a->userId);
        self::assertSame(['2101'], $out->releasedLines);
        self::assertTrue($out->deactivated);
        self::assertSame('deactivated', $this->api->users[$a->userId]['status']);
        self::assertSame([], $this->api->mappings[$a->userId]);
        self::assertSame(['2103'], $this->api->numbers($mgr->userId, $team->connectorId));
        self::assertSame(['2103'], $this->api->faNumbers($team->locationId));
        self::assertSame(['2103'], $this->api->ihNumbers($team->locationId));
        $start = $this->api->mark();
        $this->client->accounts->removeUser($customer, $a->userId);
        $this->assertNoWritesSince($start);
        $out = $this->client->accounts->removeUser($customer, $mgr->userId);
        self::assertSame('base_manager', $out->license);
        self::assertSame([], $out->releasedLines);
        self::assertSame(['2103'], $this->api->faNumbers($team->locationId));
        foreach ($this->api->groups as $g) {
            self::assertNotContains($mgr->userId, $g['members']);
        }
    }

    public function testRemoveUserKeepLines(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $a = $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $this->client->accounts->removeUser($customer, $a->userId, keepLines: true);
        self::assertSame(['2101'], $this->api->faNumbers($team->locationId));
    }

    public function testSyncLines(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], line: '2001', invite: false);
        $this->client->firstAlert->setMonitoredNumbers($team->locationId, $team->connectorId, ['2199']);
        $this->client->users->setNumbers($customer->companyId, $mgr->userId, $team->connectorId, ['2199']);
        $start = $this->api->mark();
        $diff = $this->client->accounts->syncLines($customer, dryRun: true);
        $this->assertNoWritesSince($start);
        self::assertFalse($diff->applied);
        $d = $diff->teams[$team->locationId];
        self::assertSame([['2101'], ['2199']], [$d->firstAlert->add, $d->firstAlert->remove]);
        self::assertTrue($d->insightsHub->isEmpty());
        self::assertSame([['2101'], ['2199']], [$d->holders[$mgr->userId]->add, $d->holders[$mgr->userId]->remove]);
        self::assertTrue($this->client->accounts->syncLines($customer)->applied);
        self::assertSame(['2101'], $this->api->faNumbers($team->locationId));
        self::assertSame(['2101'], $this->api->numbers($mgr->userId, $team->connectorId));
        self::assertSame(['2001'], $this->api->numbers($mgr->userId, $customer->management->connectorId)); // own line kept
        $start = $this->api->mark();
        $this->client->accounts->syncLines($customer);
        $this->assertNoWritesSince($start);
    }

    public function testSendInvitations(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $a = $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $b = $this->client->accounts->addBaseUser($customer, self::person(3), $team, '2103');
        self::assertSame([$b->userId], $this->api->invitations);
        self::assertSame([$a->userId], $this->client->accounts->sendInvitations($customer));
        self::assertSame([], $this->client->accounts->sendInvitations($customer));
        self::assertSame([$b->userId], $this->client->accounts->sendInvitations($customer, userIds: [$b->userId]));
    }

    public function testOffboardCustomer(): void
    {
        $customer = $this->createCustomer();
        $team = $customer->teams[0];
        $this->client->accounts->addBaseUser($customer, self::person(1), $team, '2101', invite: false);
        $mgr = $this->client->accounts->addBaseManager($customer, self::person(2), [$team], invite: false);
        $integ = $this->client->accounts->addIntegrationUser($customer, self::person(9), invite: false);
        $this->client->intelligence->setAfterCallWebhook($team->locationId, 'https://hooks.example.com/ic/' . str_repeat('x', 32));
        $this->client->intelligence->setFirstAlertWebhook($team->locationId, 'https://hooks.example.com/fa/' . str_repeat('y', 32));
        $start = $this->api->mark();
        $out = $this->client->accounts->offboardCustomer($customer);
        $kinds = array_map(static function (array $w): string {
            $p = $w[1];
            return str_contains($p, 'automation') ? 'hook' : (str_contains($p, 'first-alert/config') ? 'fa' : (str_contains($p, '/connectors/') ? 'conn'
                : (str_contains($p, '/users/') ? 'user' : (str_contains($p, '/deactivate') ? 'company' : '?'))));
        }, $this->api->writes($start));
        self::assertSame(['hook', 'fa', 'conn', 'conn', 'user', 'company'], $kinds);
        self::assertFalse($this->api->afterCallHooks[$team->locationId]['enabled']);
        self::assertNull($this->api->faConfig[$team->locationId]['webhook_url']);
        self::assertSame(['2101'], $this->api->faNumbers($team->locationId));
        foreach ($this->api->connectors as $c) {
            self::assertSame('inactive', $c['status']);
        }
        self::assertSame([$integ->userId], $out->integrationUsersDeactivated);
        self::assertNotSame('deactivated', $this->api->users[$mgr->userId]['status']);
        self::assertFalse($this->api->companies[$customer->companyId]['is_active']);
        $start = $this->api->mark();
        $again = $this->client->accounts->offboardCustomer($customer);
        self::assertFalse($again->companyDeactivated);
        self::assertSame([], $again->connectorsDeactivated);
        $this->assertNoWritesSince($start);
    }

    // ------------------------------------------------------------------ the acceptance scenario

    /** create, re-run (no writes), add team, add people, change license both ways, move, change line, remove, activate, report, offboard. */
    public function testAcceptanceScenario(): void
    {
        $acc = $this->client->accounts;
        // create
        $cust = $acc->createCustomer(self::spec());
        $main = $cust->teams[0];
        $mgmt = $cust->management;
        $this->invariants();
        // re-run: no writes
        $start = $this->api->mark();
        $acc->createCustomer(self::spec(['companyId' => $cust->companyId]));
        $this->assertNoWritesSince($start);
        // add team
        $east = $acc->addTeam($cust, self::east(), self::eastConn());
        self::assertSame(['Riverbend - Main', 'Riverbend - East'], array_map(fn ($t) => $t->name, $acc->getCustomer($cust->companyId)->teams));
        $this->invariants();
        // add people
        $ana = $acc->addBaseUser($cust, self::person(1), $main, '2101');
        $ben = $acc->addBaseUser($cust, self::person(3), $main, '2103');
        $cy = $acc->addBaseUser($cust, self::person(5), $east, '3101');
        $dee = $acc->addBaseManager($cust, self::person(2), [$main, $east], line: '2001', companyReports: true);
        $nums = $this->api->numbers($dee->userId);
        sort($nums);
        self::assertSame(['2001', '2101', '2103', '3101'], $nums);
        $this->invariants();
        // change license: Base User -> Base Manager (own line moves to Management)
        $up = $acc->changeLicense($cust, $ben->userId, 'base_manager', teams: [$main]);
        self::assertSame('base_manager', $up->license);
        self::assertSame(['2103'], $this->api->numbers($ben->userId, $mgmt->connectorId));
        self::assertSame(['2101'], $this->api->numbers($ben->userId, $main->connectorId));
        self::assertNotContains('2103', array_merge($this->api->faNumbers($main->locationId), $this->api->ihNumbers($main->locationId)));
        self::assertSame(['2101'], $this->api->numbers($dee->userId, $main->connectorId));
        self::assertContains($ben->userId, $this->api->groupMembers($main->locationId, 'Customer Threats'));
        $start = $this->api->mark();
        $acc->changeLicense($cust, $ben->userId, 'base_manager', teams: [$main]);
        $this->assertNoWritesSince($start);
        // change license: Base Manager -> Base User (keeps one team and their own line)
        $down = $acc->changeLicense($cust, $ben->userId, 'base_user', teams: [$main]);
        self::assertSame('base_user', $down->license);
        self::assertSame(['2103'], $down->lines);
        self::assertSame([['connector_id' => $main->connectorId, 'monitored_numbers' => ['2103']]], $this->api->mappings[$ben->userId]);
        self::assertSame(['after-call-copilot', 'first-alert-copilot'], $this->api->products($ben->userId, $main->locationId));
        self::assertNotContains($mgmt->locationId, $this->api->users[$ben->userId]['_locations']);
        foreach ($this->api->groups as $g) {
            self::assertNotContains($ben->userId, $g['members']);
        }
        $fa = $this->api->faNumbers($main->locationId);
        sort($fa);
        self::assertSame(['2101', '2103'], $fa);
        $nums = $this->api->numbers($dee->userId, $main->connectorId);
        sort($nums);
        self::assertSame(['2101', '2103'], $nums);
        $this->invariants();
        // move a Base User to another team
        $moved = $acc->moveUser($cust, $ana->userId, $main, $east);
        self::assertSame([$east->locationId], $moved->teams);
        self::assertStringContainsString('Call history stays with Riverbend - Main', $moved->notes[0]);
        self::assertSame([['connector_id' => $east->connectorId, 'monitored_numbers' => ['2101']]], $this->api->mappings[$ana->userId]);
        self::assertSame(['2103'], $this->api->faNumbers($main->locationId));
        $fa = $this->api->faNumbers($east->locationId);
        sort($fa);
        self::assertSame(['2101', '3101'], $fa);
        $nums = $this->api->numbers($dee->userId, $east->connectorId);
        sort($nums);
        self::assertSame(['2101', '3101'], $nums);
        $start = $this->api->mark();
        $acc->moveUser($cust, $ana->userId, $main, $east);
        $this->assertNoWritesSince($start);
        // move: swap one of a Base Manager's teams
        $eve = $acc->addBaseManager($cust, self::person(6), [$main], invite: false);
        $acc->moveUser($cust, $eve->userId, $main, $east);
        self::assertContains($eve->userId, $this->api->groupMembers($east->locationId, 'Upset Customers'));
        self::assertNotContains($eve->userId, $this->api->groupMembers($main->locationId, 'Upset Customers'));
        self::assertSame([], $this->api->numbers($eve->userId, $main->connectorId));
        $nums = $this->api->numbers($eve->userId, $east->connectorId);
        sort($nums);
        self::assertSame(['2101', '3101'], $nums);
        // change line
        $acc->changeLine($cust, $cy->userId, '3101', '3109');
        self::assertSame(['3109'], $this->api->numbers($cy->userId));
        self::assertNotContains('3101', $this->api->faNumbers($east->locationId));
        self::assertContains('3109', $this->api->faNumbers($east->locationId));
        self::assertContains('3109', $this->api->ihNumbers($east->locationId));
        self::assertContains('3109', $this->api->numbers($dee->userId, $east->connectorId));
        self::assertNotContains('3101', $this->api->numbers($dee->userId));
        $start = $this->api->mark();
        $acc->changeLine($cust, $cy->userId, '3101', '3109');
        $this->assertNoWritesSince($start);
        // remove
        $out = $acc->removeUser($cust, $cy->userId);
        self::assertSame(['3109'], $out->releasedLines);
        self::assertNotContains('3109', $this->api->numbers($dee->userId));
        // activate
        $act = $acc->activateAlerts($cust);
        self::assertCount(6, $act->switchedOn);
        self::assertSame([], $act->noManager);
        foreach ($this->api->rules as $r) {
            self::assertTrue($r['enabled']);
        }
        // report
        $rep = $acc->licenseReport($cust);
        self::assertSame([2, 2, 0, 0, 2], [$rep->baseUser, $rep->baseManager, $rep->integration, $rep->other, $rep->teams]);
        $ids = array_map(fn ($m) => $m->userId, $acc->listMembers($cust, license: 'base_manager'));
        sort($ids);
        $want = [$dee->userId, $eve->userId];
        sort($want);
        self::assertSame($want, $ids);
        $ids = array_map(fn ($m) => $m->userId, $acc->listMembers($cust, team: $east));
        sort($ids);
        $want = [$ana->userId, $dee->userId, $eve->userId];
        sort($want);
        self::assertSame($want, $ids);
        // nothing drifted along the way
        foreach ($acc->syncLines($cust, dryRun: true)->teams as $d) {
            self::assertTrue($d->isEmpty());
        }
        $this->invariants();
        // offboard
        $off = $acc->offboardCustomer($cust->companyId);
        self::assertTrue($off->companyDeactivated);
        self::assertCount(3, $off->connectorsDeactivated);
        $this->invariants();
    }
}
