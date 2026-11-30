<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\AuthError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\MfaRequiredError;
use IntelligenceCloud\Exception\NetworkError;
use IntelligenceCloud\Exception\PasswordExpiredError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The testing-module features and SDK rules of the developer round (the Python SDK's test_developer_round). */
final class DeveloperRoundTest extends TestCase
{
    private static function east(): TeamSpec
    {
        return new TeamSpec('Riverbend - East', '9 Lake St', 'Springfield', 'IL', 'US', '62702', 'service-providers');
    }

    private const SAMPLE = '{"version":"1.0","type":"end_of_call_summary","is_test":false,"location_id":"loc1","timestamp":"2026-11-02T16:46:12Z","call":{"id":"c1","call_type":"inbound","duration_seconds":184,"call_date":"2026-11-02"},"summary":{"text":"first summary"},"location":{}}';

    public function testNonStrictLetsAnUnlistedConnectorTypeThrough(): void
    {
        $api = new FakeApi(strict: false);
        $s = $api->seedCustomer(people: false);
        $team = $api->client(role: 'admin')->accounts->addTeam($s->customer, self::east(), new ConnectorSpec('nosuchpbx', ['host' => 'pbx.example.com'], timeout: 60));
        self::assertSame('active', $team->connectorStatus);
    }

    public function testEveryRequestIsLoggedWithWhatAnsweredIt(): void
    {
        $api = new FakeApi();
        $me = $api->client(role: 'user', maxRetries: 3);
        $me->account->getMe();
        $api->resetLog();
        for ($i = 0; $i < 4; $i++) {
            $api->failNext(status: 503, path: '/me');
        }
        try {
            $me->account->getMe();
            self::fail('expected ApiError');
        } catch (ApiError) {
            self::assertTrue(true);
        }
        self::assertSame(4, $api->count('GET', '/me'));
        self::assertSame([503, 503, 503, 503], array_map(static fn ($r) => $r->answer, $api->requests));
        $api->resetLog();
        $api->networkDown();
        try {
            $me->account->getMe();
            self::fail('expected NetworkError');
        } catch (NetworkError) {
            self::assertTrue(true);
        }
        self::assertSame(['network:connect'], array_values(array_unique(array_map(static fn ($r) => $r->answer, $api->requests))));
        self::assertCount(4, $api->requests);
        $api->networkDown(false);
        $api->resetLog();
        $api->rateLimit(1, 1);
        $me->account->getMe();
        self::assertSame([429, 200], array_map(static fn ($r) => $r->answer, $api->requests));
        $api->resetLog();
        $api->failWrite(1);
        try {
            $api->client(role: 'admin')->groups->createUserGroup('0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02', ['group_name' => 'x']);
            self::fail('expected ValidationError');
        } catch (ValidationError) {
            self::assertSame(400, $api->requests[count($api->requests) - 1]->answer);
        }
    }

    public function testSigningInAsASeededPersonFollowsTheirLicense(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $licenses = [];
        foreach ($s->people as $p) {
            $licenses[$p->email] = $p->license;
        }
        self::assertSame('base_manager', $licenses['dana.cho@example.com']);
        self::assertSame('base_user', $licenses['base.user11@example.com']);
        $api->seedCalls(4, $s->customer->teams[0]->locationId, recording: true, topics: true);
        $user = $api->client(role: 'user', asUser: 'base.user11@example.com');
        $manager = $api->client(role: 'user', asUser: $s->managers['dana.cho@example.com']);
        self::assertCount(2, $user->conversations->calls());
        self::assertCount(4, $manager->conversations->calls());
        self::assertSame([], $user->conversations->alerts());
        self::assertCount(2, $manager->conversations->alerts());
        self::assertSame('base.user11@example.com', $user->conversations->me()->email);
        try {
            $user->conversations->topics(); // no Insights Hub for a Base User
            self::fail('expected ApiError');
        } catch (ApiError $e) {
            self::assertSame(403, $e->status);
        }
        $topics = $manager->conversations->topics();
        self::assertSame('service', $topics->rising[0]['slug']);
        $brief = $manager->conversations->calls()[0];
        $link = $manager->conversations->recordingLink($brief->id);
        self::assertStringStartsWith('https://media.example.com/', $link->url);
        self::assertNotNull($link->expiresAt);
        $team = array_values(array_filter($manager->conversations->teams(), static fn ($t) => $t->kind === 'team'))[0];
        $view = $manager->conversations->teamView($team);
        self::assertCount(4, $view->briefs);
        self::assertNotSame([], $view->openTasks);
        foreach ([['user', 'nobody@example.com'], ['admin', 'base.user11@example.com']] as [$role, $who]) {
            try {
                $api->client(role: $role, asUser: $who);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
    }

    public function testSeededPeopleReportLicenseTeamsAndLines(): void
    {
        $s = (new FakeApi())->seedCustomer();
        $by = [];
        foreach ($s->people as $p) {
            $by[$p->email] = $p;
        }
        self::assertSame([$s->customer->teams[0]->locationId], $by['base.user11@example.com']->teams);
        self::assertSame(['2011'], $by['base.user11@example.com']->lines);
        self::assertSame(['2001'], $by['dana.cho@example.com']->lines);
        self::assertSame($s->baseUsers['base.user11@example.com'], $by['base.user11@example.com']->userId);
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function signInOutcomes(): array
    {
        return ['mfa' => ['mfa_required', MfaRequiredError::class], 'expired' => ['password_expired', PasswordExpiredError::class], 'invalid' => ['invalid_credentials', AuthError::class]];
    }

    #[DataProvider('signInOutcomes')]
    public function testSignInOutcomes(string $outcome, string $error): void
    {
        $api = new FakeApi();
        $api->failNext(signIn: $outcome);
        $this->expectException($error);
        $api->client(role: 'user')->login();
    }

    /** @return array<string,array{0:mixed}> */
    public static function badLines(): array
    {
        $out = [];
        foreach (['21 10', ' 2101', '21-10', 'x2101', '', str_repeat('1', 33)] as $b) {
            $out[json_encode($b)] = [$b];
        }
        return $out;
    }

    #[DataProvider('badLines')]
    public function testLinesMustBeDigitsStarHash(string $bad): void
    {
        $api = new FakeApi();
        $c = $api->client(role: 'admin');
        $person = new PersonSpec('x@example.com', 'A', 'B');
        foreach ([
            fn () => $c->accounts->addBaseUser('c1', $person, 't', $bad),
            fn () => $c->accounts->addBaseManager('c1', $person, ['t'], line: $bad),
            fn () => $c->accounts->changeLine('c1', 'u1', $bad, '2102'),
            fn () => $c->accounts->changeLine('c1', 'u1', '2101', $bad),
            fn () => $c->accounts->changeLicense('c1', 'u1', 'base_user', line: $bad),
        ] as $call) {
            try {
                $call();
                self::fail('accepted [' . $bad . ']');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertSame([], $api->requests);
    }

    public function testMessagesNameTheCallersParameters(): void
    {
        $c = new Client('a@example.com', 'pw');
        try {
            $c->conversations->calls(number: '5555550142', search: 'billing');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('number', $e->getMessage());
            self::assertStringContainsString('search', $e->getMessage());
            self::assertStringNotContainsString('phone', $e->getMessage());
        }
        try {
            $c->conversations->calls(search: 'x');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringStartsWith('search:', $e->getMessage());
        }
        try {
            $c->intelligence->searchCalls(phone: '5555550142', text: 'billing');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('phone', $e->getMessage());
            self::assertStringContainsString('text', $e->getMessage());
        }
    }

    public function testMemberTeamsListsEveryTeamOfThePerson(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer(people: false);
        $acc = $api->client(role: 'admin')->accounts;
        $east = $acc->addTeam($s->customer, self::east(), ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'east.example.com', 'example-key'));
        $first = $acc->addBaseManager($s->customer, new PersonSpec('lee.park@example.com', 'Lee', 'Park'), [$s->customer->teams[0]], invite: false);
        self::assertSame([$s->customer->teams[0]->locationId], $first->teams);
        $again = $acc->addBaseManager($s->customer, new PersonSpec('lee.park@example.com', 'Lee', 'Park'), [$east], invite: false);
        $listed = null;
        foreach ($acc->listMembers($s->customer) as $m) {
            if ($m->userId === $again->userId) {
                $listed = $m;
            }
        }
        $want = [$s->customer->teams[0]->locationId, $east->locationId];
        sort($want);
        $got = $again->teams;
        sort($got);
        $listedTeams = $listed->teams;
        sort($listedTeams);
        self::assertSame($want, $got);
        self::assertSame($want, $listedTeams);
    }

    public function testTeamsListsTeamsFirstAndManagementLast(): void
    {
        $api = new FakeApi();
        $api->seedCustomer(teams: 2);
        $teams = $api->client(role: 'user', asUser: 'dana.cho@example.com')->conversations->teams();
        self::assertSame(['team', 'team', 'management'], array_map(static fn ($t) => $t->kind, $teams));
        $names = [$teams[0]->name, $teams[1]->name];
        $sorted = $names;
        sort($sorted);
        self::assertSame($sorted, $names);
    }

    public function testAnOlderRetryNeverOverwritesNewerData(): void
    {
        $dedup = new Deduplicator();
        $store = [];
        $fail = true;
        $receive = function (string $raw) use ($dedup, &$store, &$fail): int {
            $ev = Webhooks::parseAfterCallEvent($raw);
            if ($dedup->seen($ev)) {
                return 204;
            }
            try {
                if ($fail) {
                    $fail = false;
                    throw new \RuntimeException('store down');
                }
                $key = Webhooks::upsertKey($ev);
                if (isset($store[$key]) && Webhooks::isOlder($ev, $store[$key])) {
                    $dedup->remember($ev);
                    return 204;
                }
                $store[$key] = $ev;
            } catch (\RuntimeException) {
                return 503;
            }
            $dedup->remember($ev);
            return 204;
        };
        $v1 = self::SAMPLE;
        $v2 = str_replace(['first summary', '16:46:12Z'], ['newer summary', '16:50:00Z'], self::SAMPLE);
        self::assertSame(503, $receive($v1)); // v1 fails to store
        self::assertSame(204, $receive($v2)); // v2 is stored
        self::assertSame(204, $receive($v1)); // the sender retries v1: older, so not stored
        self::assertSame('newer summary', $store['c1']->summary['text']);
        $same = str_replace('newer summary', 'same timestamp, later arrival', $v2);
        self::assertSame(204, $receive($same));
        self::assertSame('same timestamp, later arrival', $store['c1']->summary['text']);
        self::assertFalse(Webhooks::isOlder($v1, null));
        self::assertFalse(Webhooks::isOlder(['alert_id' => 'fa-1'], $v2));
        self::assertTrue(Webhooks::isOlder($v1, '2026-11-02T16:50:00Z'));
        self::assertTrue(Webhooks::isOlder($v1, new \DateTimeImmutable('2026-11-02T16:50:00Z')));
        self::assertFalse(Webhooks::isOlder($v2, $v2));
        self::assertTrue(Deduplicator::isOlder($v1, $v2));
    }
}
