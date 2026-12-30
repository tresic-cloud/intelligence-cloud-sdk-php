<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\Customer;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\Member;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\Team;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\ConnectorError;
use IntelligenceCloud\Exception\ConnectorTimeoutError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Tests\Unit\Support\AccountsTestCase;
use IntelligenceCloud\Tests\Unit\Support\FakeServer;

/**
 * Regression tests for the 0.2.0 review findings: existing people, shared lines, resuming after a
 * stop, connector stops, notes, monitor-all and a connector that reports "connected".
 */
final class ReviewFixesTest extends AccountsTestCase
{
    private Customer $cust;

    /** A fresh server and client with the customer already created. */
    private function base(): void
    {
        $this->api = new FakeServer();
        $this->client = $this->faked($this->api);
        $this->cust = $this->client->accounts->createCustomer(self::spec());
    }

    /** @return list<string> sorted copy */
    private static function sorted(array $a): array
    {
        sort($a);
        return array_values($a);
    }

    // ------------------------------------------------------------------ B1: existing people

    public function testAddBaseUserRefusesAnExistingManagerBeforeAnyWrite(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $acc->addBaseUser($this->cust, self::person(2), $t, '202', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
        $start = $this->api->mark();
        try {
            $acc->addBaseUser($this->cust, self::person(9), $t, '299');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('changeLicense', $e->getMessage());
            $this->assertNoWritesSince($start);
        }
        self::assertSame(['201', '202', '900'], self::sorted($this->api->numbers($m->userId)));
    }

    public function testAddBaseManagerRefusesAnExistingBaseUserAndIntegrationRefusesBoth(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $start = $this->api->mark();
        foreach ([fn () => $acc->addBaseManager($this->cust, self::person(1), [$t], line: '901'), fn () => $acc->addIntegrationUser($this->cust, self::person(1))] as $try) {
            try {
                $try();
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        $this->assertNoWritesSince($start);
        self::assertSame(['201'], $this->api->numbers($u->userId));
        self::assertSame(['201'], $this->api->faNumbers($t->locationId));
    }

    public function testAddBaseUserResumesAPersonItLeftPartWay(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $this->api->armFailure(3); // create, After Call, alert email, then the line mapping fails
        $this->accountError(fn () => $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false));
        $again = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        self::assertSame(['201'], $this->api->numbers($again->userId));
        self::assertSame(['201'], $this->api->faNumbers($t->locationId));
    }

    // ------------------------------------------------------------------ B2: change_line

    public function testChangeLineKeepsALineAnotherBaseUserStillHolds(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $u1 = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $u2 = $acc->addBaseUser($this->cust, self::person(2), $t, '201', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
        $acc->changeLine($this->cust, $u1->userId, '201', '211');
        self::assertSame(['211'], $this->api->numbers($u1->userId));
        self::assertSame(['201'], $this->api->numbers($u2->userId));
        self::assertSame(['201', '211'], self::sorted($this->api->faNumbers($t->locationId)));
        self::assertSame(['201', '211'], self::sorted($this->api->ihNumbers($t->locationId)));
        self::assertSame(['201', '211'], self::sorted($this->api->numbers($m->userId, $t->connectorId)));
        $start = $this->api->mark();
        $acc->changeLine($this->cust, $u1->userId, '201', '211');
        $this->assertNoWritesSince($start);
        $acc->changeLine($this->cust, $u2->userId, '201', '212'); // the last holder: 201 is released now
        self::assertSame(['211', '212'], self::sorted($this->api->faNumbers($t->locationId)));
        self::assertSame(['211', '212'], self::sorted($this->api->numbers($m->userId, $t->connectorId)));
    }

    public function testChangeLineForAManagerTouchesOnlyTheirOwnLine(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $u1 = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
        $m2 = $acc->addBaseManager($this->cust, self::person(8), [$t], line: '800', invite: false);
        $start = $this->api->mark();
        try {
            $acc->changeLine($this->cust, $m->userId, '201', '777');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            $this->assertNoWritesSince($start);
        }
        $acc->changeLine($this->cust, $m->userId, '900', '901');
        self::assertSame(['901'], $this->api->numbers($m->userId, $this->cust->management->connectorId));
        self::assertSame(['201'], $this->api->numbers($m->userId, $t->connectorId));
        self::assertSame(['201'], $this->api->numbers($m2->userId, $t->connectorId));
        self::assertSame(['201'], $this->api->faNumbers($t->locationId));
        self::assertSame(['201'], $this->api->numbers($u1->userId));
    }

    // ------------------------------------------------------------------ B3: resume after a stop

    /**
     * Fail each write of $action in turn; the re-run must finish the job, and a third run writes nothing.
     *
     * @param \Closure():array<string,mixed> $setup builds a fresh server and customer, returns the context
     * @param \Closure(array<string,mixed>):mixed $action
     * @param \Closure(array<string,mixed>,AccountError):void $check
     */
    private function resumeEveryStep(\Closure $setup, \Closure $action, \Closure $check): void
    {
        $ctx = $setup();
        $start = $this->api->mark();
        $action($ctx);
        $total = count($this->api->writes($start));
        self::assertGreaterThan(0, $total);
        for ($k = 0; $k < $total; $k++) {
            $ctx = $setup();
            $this->api->armFailure($k);
            $error = $this->accountError(fn () => $action($ctx));
            $action($ctx);
            $check($ctx, $error);
            $start = $this->api->mark();
            $action($ctx);
            self::assertSame([], $this->api->writes($start), "write $k: the third run wrote");
        }
    }

    public function testChangeLicenseToBaseUserResumesAfterAnyStep(): void
    {
        $this->resumeEveryStep(
            function (): array {
                $this->base();
                $t = $this->cust->teams[0];
                $acc = $this->client->accounts;
                $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
                $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
                return ['t' => $t, 'u' => $u, 'm' => $m];
            },
            fn (array $x) => $this->client->accounts->changeLicense($this->cust, $x['m']->userId, 'base_user'),
            function (array $x, AccountError $e): void {
                $t = $x['t'];
                $m = $x['m'];
                /** @var Member $r */
                $r = $e->result;
                self::assertSame(['201', '900'], self::sorted($r->lines));
                self::assertSame([['connector_id' => $t->connectorId, 'monitored_numbers' => ['900']]], $this->api->mappings[$m->userId]);
                self::assertSame(['201', '900'], self::sorted($this->api->faNumbers($t->locationId)));
                self::assertSame(['after-call-copilot', 'first-alert-copilot'], $this->api->products($m->userId, $t->locationId));
                self::assertSame([$t->locationId], $this->api->users[$m->userId]['_locations']);
                foreach ($this->api->groups as $g) {
                    self::assertNotContains($m->userId, $g['members']);
                }
                self::assertSame(['201'], $this->api->numbers($x['u']->userId));
            },
        );
    }

    public function testChangeLicenseToBaseManagerResumesAfterAnyStep(): void
    {
        $this->resumeEveryStep(
            function (): array {
                $this->base();
                $t = $this->cust->teams[0];
                $acc = $this->client->accounts;
                $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
                $u2 = $acc->addBaseUser($this->cust, self::person(2), $t, '202', invite: false);
                return ['t' => $t, 'u' => $u, 'u2' => $u2];
            },
            fn (array $x) => $this->client->accounts->changeLicense($this->cust, $x['u']->userId, 'base_manager'),
            function (array $x, AccountError $e): void {
                $t = $x['t'];
                $u = $x['u'];
                $mg = $this->cust->management;
                /** @var Member $r */
                $r = $e->result;
                self::assertSame(['201'], $r->lines);
                self::assertSame([$t->locationId], $r->teams);
                self::assertSame(['201'], $this->api->numbers($u->userId, $mg->connectorId));
                self::assertSame(['202'], $this->api->numbers($u->userId, $t->connectorId));
                self::assertSame(['202'], $this->api->faNumbers($t->locationId));
                self::assertSame(['202'], $this->api->ihNumbers($t->locationId));
                self::assertContains($u->userId, $this->api->groupMembers($t->locationId, 'Customer Threats'));
                self::assertSame(self::ALL_PRODUCTS, $this->api->products($u->userId, $mg->locationId));
            },
        );
    }

    public function testMoveBaseUserResumesAfterAnyStep(): void
    {
        $this->resumeEveryStep(
            function (): array {
                $this->base();
                $t = $this->cust->teams[0];
                $acc = $this->client->accounts;
                $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
                $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
                $m = $acc->addBaseManager($this->cust, self::person(9), [$t, $east], line: '900', invite: false);
                return ['t' => $t, 'east' => $east, 'u' => $u, 'm' => $m];
            },
            fn (array $x) => $this->client->accounts->moveUser($this->cust, $x['u']->userId, $x['t'], $x['east']),
            function (array $x): void {
                [$t, $east, $u, $m] = [$x['t'], $x['east'], $x['u'], $x['m']];
                self::assertSame([['connector_id' => $east->connectorId, 'monitored_numbers' => ['201']]], $this->api->mappings[$u->userId]);
                self::assertSame([], $this->api->faNumbers($t->locationId));
                self::assertSame(['201'], $this->api->faNumbers($east->locationId));
                self::assertSame([], $this->api->numbers($m->userId, $t->connectorId));
                self::assertSame(['201'], $this->api->numbers($m->userId, $east->connectorId));
                self::assertSame([$east->locationId], $this->api->users[$u->userId]['_locations']);
            },
        );
    }

    public function testMoveManagerResumesAfterAnyStep(): void
    {
        $this->resumeEveryStep(
            function (): array {
                $this->base();
                $t = $this->cust->teams[0];
                $acc = $this->client->accounts;
                $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
                $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
                $acc->addBaseUser($this->cust, self::person(3), $east, '301', invite: false);
                $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
                return ['t' => $t, 'east' => $east, 'm' => $m];
            },
            fn (array $x) => $this->client->accounts->moveUser($this->cust, $x['m']->userId, $x['t'], $x['east']),
            function (array $x): void {
                [$t, $east, $m] = [$x['t'], $x['east'], $x['m']];
                $mg = $this->cust->management;
                self::assertSame(['900'], $this->api->numbers($m->userId, $mg->connectorId));
                self::assertSame([], $this->api->numbers($m->userId, $t->connectorId));
                self::assertSame(['301'], $this->api->numbers($m->userId, $east->connectorId));
                self::assertContains($m->userId, $this->api->groupMembers($east->locationId, 'Upset Customers'));
                self::assertNotContains($m->userId, $this->api->groupMembers($t->locationId, 'Upset Customers'));
                self::assertSame(self::sorted([$east->locationId, $mg->locationId]), self::sorted($this->api->users[$m->userId]['_locations']));
            },
        );
    }

    // ------------------------------------------------------------------ N4: focused people cases

    public function testPromotingOntoAnotherTeamLeavesTheOldOne(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
        $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $acc->addBaseUser($this->cust, self::person(2), $t, '202', invite: false);
        $r = $acc->changeLicense($this->cust, $u->userId, 'base_manager', teams: [$east]);
        self::assertSame([$east->locationId], $r->teams);
        self::assertNotContains($t->locationId, $this->api->users[$u->userId]['_locations']);
        self::assertSame(['201'], $this->api->numbers($u->userId));
        self::assertSame(['202'], $this->api->faNumbers($t->locationId));
        $acc->addBaseUser($this->cust, self::person(3), $t, '203', invite: false);
        self::assertSame(['201'], $this->api->numbers($u->userId)); // not a holder of the old team's lines
    }

    public function testDemotingAManagerOfSeveralTeamsKeepsOneAndNotesEmptyGroups(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
        $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $acc->addBaseUser($this->cust, self::person(3), $east, '301', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t, $east], line: '900', invite: false);
        $other = $acc->addBaseManager($this->cust, self::person(8), [$t], invite: false);
        $r = $acc->changeLicense($this->cust, $m->userId, 'base_user', teams: [$east]);
        self::assertSame('base_user', $r->license);
        self::assertSame(['900'], $r->lines);
        self::assertSame([$east->locationId], $r->teams);
        self::assertSame(['301', '900'], self::sorted($this->api->faNumbers($east->locationId)));
        self::assertSame(['201'], $this->api->faNumbers($t->locationId));
        self::assertSame([$east->locationId], $this->api->users[$m->userId]['_locations']);
        self::assertCount(1, $r->notes);
        self::assertStringContainsString('Riverbend - East', $r->notes[0]);
        self::assertStringContainsString('Customer Threats', $r->notes[0]);
        $out = $acc->removeUser($this->cust, $other->userId);
        self::assertStringContainsString('Riverbend - Main has no Base Manager left in Customer Threats, Upset Customers, Low Sentiment Calls', $out->notes[0]);
    }

    public function testMovingTheLastManagerOffATeamIsNoted(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t], invite: false);
        $r = $acc->moveUser($this->cust, $m->userId, $t, $east);
        self::assertNotEmpty(array_filter($r->notes, fn ($n) => str_contains($n, 'Riverbend - Main has no Base Manager left')));
    }

    public function testTheLastBaseUserLeavingATeamEmptiesItsLists(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
        $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t, $east], line: '900', invite: false);
        $acc->moveUser($this->cust, $u->userId, $t, $east);
        $acc->removeUser($this->cust, $u->userId);
        self::assertSame([], $this->api->faNumbers($t->locationId));
        self::assertSame([], $this->api->faNumbers($east->locationId));
        self::assertSame(['900'], $this->api->numbers($m->userId));
    }

    public function testReRunningEveryPeopleHelperWritesNothing(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $east = $acc->addTeam($this->cust, self::east(), self::eastConn());
        $everyone = function () use ($acc, $t, $east): void {
            $acc->addBaseUser($this->cust, self::person(1), $t, '201');
            $acc->addBaseUser($this->cust, self::person(2), $east, '301');
            $acc->addBaseManager($this->cust, self::person(9), [$t, $east], line: '900', companyReports: true);
            $acc->addIntegrationUser($this->cust, self::person(7));
            $acc->syncLines($this->cust);
            $acc->activateAlerts($this->cust);
        };
        $everyone();
        $start = $this->api->mark();
        $everyone();
        $this->assertNoWritesSince($start);
    }

    // ------------------------------------------------------------------ S1: nested secrets

    public function testNestedSecretsAreHiddenAndTheConfigIsSentAsGiven(): void
    {
        $cs = new ConnectorSpec('examplepbx', ['auth' => ['api_key' => 'test-nested-one'], 'Credentials' => 'test-cred-two', 'pwd' => 'test-pwd-three',
            'hosts' => [['name' => 'a', 'token' => 'test-tok-four']], 'host' => 'pbx.example.com']);
        $cust = new CustomerSpec(companyName: 'x', admin: self::person(1), team: self::east(), connector: $cs);
        $text = print_r($cs, true) . print_r($cust, true) . json_encode($cs) . var_export($cs, true) . print_r($cs->redactedConfig(), true);
        foreach (['test-nested-one', 'test-cred-two', 'test-pwd-three', 'test-tok-four'] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        self::assertStringContainsString('pbx.example.com', $text);
        self::assertSame('test-nested-one', $cs->config()['auth']['api_key']); // sent as given
        $later = new ConnectorSpec('examplepbx', ['nested' => ['client_secret' => 'test-later-five'], 'extra' => ['password' => 'test-later-six']]);
        self::assertStringNotContainsString('test-later-five', print_r($later, true));
        self::assertStringNotContainsString('test-later-six', print_r($later, true));
        self::assertSame('test-later-five', $later->config()['nested']['client_secret']);
        $this->expectException(InvalidRequestError::class);
        new ConnectorSpec('examplepbx', ['a', 'b']); // a list is not a map of settings
    }

    // ------------------------------------------------------------------ S4: sync_lines and "other"

    public function testSyncLinesNeverStripsALineWhoseOwnerReadsAsOther(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $acc = $this->client->accounts;
        $u = $acc->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        $m = $acc->addBaseManager($this->cust, self::person(9), [$t], line: '900', invite: false);
        $this->api->addMember($t->groups->customerThreats, $u->userId); // put in an alert group in the app
        $licenses = array_map(fn ($x) => $x->license, array_filter($acc->listMembers($this->cust), fn ($x) => $x->userId === $u->userId));
        self::assertSame(['other'], array_values($licenses));
        $plan = $acc->syncLines($this->cust, dryRun: true)->teams[$t->locationId];
        self::assertSame([$u->userId], $plan->other);
        self::assertTrue($plan->firstAlert->isEmpty());
        self::assertSame([], $plan->holders);
        $acc->syncLines($this->cust);
        self::assertSame(['201'], $this->api->faNumbers($t->locationId));
        self::assertSame(['201'], $this->api->numbers($m->userId, $t->connectorId));
    }

    // ------------------------------------------------------------------ S5: connector stops

    public function testConnectorTimeoutStopsAtTheEndAndARerunCompletes(): void
    {
        $api = new FakeServer(connectorOutcome: 'stuck');
        $c = $this->faked($api);
        $slow = ConnectorSpec::netsapiens(self::conn()->config()['api_url'], self::conn()->config()['domain'], 'test-key-123', timeout: 0);
        $err = $this->accountError(fn () => $c->accounts->createCustomer(self::spec(['connector' => $slow])));
        self::assertSame('connectors', $err->step);
        self::assertInstanceOf(ConnectorTimeoutError::class, $err->cause());
        /** @var Customer $r */
        $r = $err->result;
        self::assertNotNull($r->teams[0]->rules->lowSentiment);
        self::assertNotNull($r->management->groups->weeklyReports);
        self::assertSame('connecting', $r->teams[0]->connectorStatus);
        $api->connectorOutcome = 'active'; // applies to new connection attempts, not to the waiting ones
        $normal = ConnectorSpec::netsapiens(self::conn()->config()['api_url'], self::conn()->config()['domain'], 'test-key-123', timeout: 60);
        $done = $c->accounts->createCustomer(self::spec(['connector' => $normal, 'companyId' => $r->companyId]));
        self::assertSame('active', $done->teams[0]->connectorStatus);
        self::assertSame('active', $done->management->connectorStatus);
        self::assertSame(2, $api->count('POST', '/locations/[^/]+/connectors/[^/]+/reactivate')); // each waiting one restarted once
    }

    public function testConnectorOutcomeAppliesToNewConnectorsAndSettleConnectorSettlesOne(): void
    {
        $api = new FakeServer(connectorOutcome: 'stuck');
        $c = $this->faked($api);
        $this->accountError(fn () => $c->accounts->createCustomer(self::spec(['connector' => ConnectorSpec::netsapiens(
            self::conn()->config()['api_url'], self::conn()->config()['domain'], 'test-key-123', timeout: 30)])));
        $api->connectorOutcome = 'active';
        $waiting = array_values($api->connectors);
        foreach ($waiting as $w) {
            self::assertSame('connecting', $w['status']); // not flipped by the knob
        }
        self::assertSame(1, $api->api()->settleConnector($waiting[0]['id']));
        self::assertSame(1, $api->api()->settleConnector($waiting[1]['location_id'], 'error'));
        self::assertSame(['active', 'error'], array_map(static fn ($x) => $x['status'], array_values($api->connectors)));
    }

    public function testAddTeamAndSetConnectorStopOnAConnectorError(): void
    {
        $this->base();
        $this->api->connectorOutcome = 'error';
        $e = $this->accountError(fn () => $this->client->accounts->addTeam($this->cust, self::east(), self::eastConn()));
        self::assertInstanceOf(ConnectorError::class, $e->cause());
        self::assertInstanceOf(Team::class, $e->result);
        self::assertNotNull($e->result->rules->lowSentiment);
        $api2 = new FakeServer(connectorOutcome: 'error');
        $c2 = $this->faked($api2);
        $bare = $c2->accounts->createCustomer(self::spec(['connector' => null, 'ssoDomain' => null]));
        $e2 = $this->accountError(fn () => $c2->accounts->setConnector($bare, self::conn()));
        self::assertSame('connectors', $e2->step);
        self::assertSame('invalid_permissions', $e2->cause()->stateReason);
    }

    // ------------------------------------------------------------------ N2: monitor-all

    public function testPeopleHelpersSwitchMonitorAllOffOnTeamsTheyTouch(): void
    {
        $this->base();
        $t = $this->cust->teams[0];
        $this->api->ihConfig[$t->locationId] = true;
        $this->client->accounts->addBaseUser($this->cust, self::person(1), $t, '201', invite: false);
        self::assertFalse($this->api->ihConfig[$t->locationId]);
        $this->api->ihConfig[$t->locationId] = true;
        $this->client->accounts->syncLines($this->cust, dryRun: true);
        self::assertTrue($this->api->ihConfig[$t->locationId]); // a dry run writes nothing
        $this->client->accounts->syncLines($this->cust);
        self::assertFalse($this->api->ihConfig[$t->locationId]);
    }

    // ------------------------------------------------------------------ N5: the fake follows the API

    public function testFakeRefusesADuplicateEmail(): void
    {
        $this->base();
        $body = ['email' => 'dup@example.com', 'first_name' => 'A', 'last_name' => 'B', 'role' => 'frontline_user'];
        $this->client->users->createCompanyUser($this->cust->companyId, $body);
        $this->expectException(ConflictError::class);
        $this->client->users->createCompanyUser($this->cust->companyId, $body);
    }

    // ------------------------------------------------------------------ a running connector may report "connected"

    public function testAConnectorThatReportsConnectedIsRunning(): void
    {
        $api = new FakeServer(connectorOutcome: 'connected');
        $c = $this->faked($api);
        $cust = $c->accounts->createCustomer(self::spec(['connector' => self::conn()]));
        self::assertSame('connected', $cust->teams[0]->connectorStatus);
        self::assertSame('connected', $cust->management->connectorStatus);
        $before = count($api->writes());
        $again = $c->accounts->createCustomer(self::spec(['connector' => self::conn(), 'companyId' => $cust->companyId]));
        self::assertCount($before, $api->writes()); // nothing written on the re-run
        $user = $c->accounts->addBaseUser($again, self::person(1), $again->teams[0], '201', invite: false);
        self::assertSame(['201'], $user->lines);
    }
}
