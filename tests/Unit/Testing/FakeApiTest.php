<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Testing;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\ConnectorError;
use IntelligenceCloud\Exception\ConnectorTimeoutError;
use IntelligenceCloud\Exception\RateLimitError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Testing\FakeRequest;
use IntelligenceCloud\Testing\SeededCustomer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** IntelligenceCloud\Testing: the README examples run end to end, the knobs work, and the fake refuses requests the published spec does not define. */
final class FakeApiTest extends TestCase
{
    // ------------------------------------------------------------------ the README examples

    public function testTheReadmeSnippetRuns(): void
    {
        $code = (string) file_get_contents(__DIR__ . '/readme-snippet.txt');
        if (!class_exists('MyIntegrationTest', false)) {
            eval($code);
        }
        $t = new \MyIntegrationTest('x');
        $ran = 0;
        foreach (get_class_methods($t) as $m) {
            if (str_starts_with($m, 'test')) {
                try {
                    $t->$m();
                } catch (\PHPUnit\Framework\ExpectationFailedException $e) {
                    throw $e;
                } catch (WrongLoginError) {
                    // the snippet's last step expects it (expectException is only recorded, not enforced, outside a run)
                }
                $ran++;
            }
        }
        self::assertSame(3, $ran);
    }

    public function testTheReadmeSectionMatchesTheSnippetWhenPresent(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../../README.md');
        $i = strpos($readme, '## Testing your code');
        if ($i === false) {
            self::markTestSkipped('README has no testing section yet.');
        }
        $end = strpos($readme, "\n## ", $i + 5);
        $section = substr($readme, $i, $end === false ? null : $end - $i);
        self::assertSame(1, preg_match('/```php\n(.*?)```/s', $section, $m), 'the testing section has a php block');
        self::assertSame(trim((string) file_get_contents(__DIR__ . '/readme-snippet.txt')), trim($m[1]), 'README snippet differs from tests/Unit/Testing/readme-snippet.txt');
    }

    public function testReadmeAccountExample(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $admin = $api->client(role: 'admin');
        $team = $seeded->customer->teams[0];
        $sam = new \IntelligenceCloud\Accounts\PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz');
        $member = $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
        self::assertSame('base_user', $member->license);
        self::assertContains(['POST', "/companies/{$seeded->companyId()}/users"], $api->writes());
        $fa = $api->faNumbers($team->locationId);
        self::assertSame('2109', end($fa));
        $start = count($api->requests);
        $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
        self::assertSame([], $api->writesSince($start)); // safe to re-run
    }

    public function testReadmeConversationExample(): void
    {
        $api = new FakeApi();
        $ids = $api->seedCalls(3);
        $me = $api->client(role: 'user');
        $briefs = $me->conversations->calls();
        self::assertSame($ids, array_map(fn ($b) => $b->id, $briefs));
        self::assertStringStartsWith('***', $briefs[0]->callerNumber);
        self::assertSame(['Asked about an appointment'], $me->conversations->brief($ids[0])->keyPoints);
        self::assertCount(3, $me->conversations->openTasks());
        self::assertCount(2, $me->conversations->alerts());
        $this->expectException(WrongLoginError::class);
        $api->client(role: 'admin')->conversations->calls();
    }

    public function testReadmeFailedThenResumedExample(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $admin = $api->client(role: 'admin');
        $team = $seeded->customer->teams[0];
        $sam = new \IntelligenceCloud\Accounts\PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz');
        $api->failWrite(2);
        $e = null;
        try {
            $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
        } catch (AccountError $e) {
        }
        self::assertNotNull($e);
        self::assertNotNull($e->find(\IntelligenceCloud\Exception\ValidationError::class));
        $again = $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
        self::assertSame($e->result->userId, $again->userId);
    }

    // ------------------------------------------------------------------ seed data and knobs

    public function testSeedCustomerIsFictionalAndComplete(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer(teams: 2);
        self::assertInstanceOf(SeededCustomer::class, $seeded);
        self::assertCount(2, $seeded->customer->teams);
        foreach (array_merge(array_keys($seeded->baseUsers), array_keys($seeded->managers)) as $email) {
            self::assertStringEndsWith('@example.com', $email);
        }
        self::assertCount(4, $seeded->baseUsers);
        self::assertCount(1, $seeded->managers);
        self::assertSame([], $api->requests);
        self::assertSame([], $api->writes()); // the log starts clean
        $report = $api->client(role: 'admin')->accounts->licenseReport($seeded->companyId());
        self::assertSame([4, 1, 2], [$report->baseUser, $report->baseManager, $report->teams]);
    }

    /** @return array<string,array{0:string}> */
    public static function outcomes(): array
    {
        return array_combine(FakeApi::CONNECTOR_OUTCOMES, array_map(fn ($o) => [$o], FakeApi::CONNECTOR_OUTCOMES));
    }

    #[DataProvider('outcomes')]
    public function testConnectorOutcomes(string $outcome): void
    {
        $api = new FakeApi(connectorOutcome: $outcome);
        $seeded = $api->seedCustomer(people: false); // seeding always succeeds
        $admin = $api->client(role: 'admin');
        $team = new TeamSpec('Riverbend - East', '9 Lake St', 'Springfield', 'IL', 'US', '62702', 'service-providers');
        $conn = ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend-east.example.com', 'example-key', timeout: 60);
        if (in_array($outcome, ['active', 'connected'], true)) {
            self::assertSame($outcome, $admin->accounts->addTeam($seeded->customer, $team, $conn)->connectorStatus);
            return;
        }
        $e = null;
        try {
            $admin->accounts->addTeam($seeded->customer, $team, $conn);
        } catch (AccountError $e) {
        }
        self::assertNotNull($e);
        self::assertInstanceOf($outcome === 'stuck' ? ConnectorTimeoutError::class : ConnectorError::class, $e->cause());
    }

    public function testNetworkDownAndRateLimited(): void
    {
        $api = new FakeApi();
        $me = $api->client(role: 'user', maxRetries: 1);
        $api->networkDown();
        try {
            $me->conversations->calls();
            self::fail('expected a network error');
        } catch (ApiError $e) {
            self::assertSame(0, $e->status);
        }
        $api->networkDown(false);
        $api->rateLimit(count: 5, retryAfter: 120);
        try {
            $me->conversations->calls();
            self::fail('expected RateLimitError');
        } catch (RateLimitError $e) {
            self::assertEquals(120, $e->retryAfter);
        }
        $api->rateLimit(0);
        self::assertSame([], $me->conversations->calls());
    }

    public function testRequestLog(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $api->client(role: 'user')->conversations->calls();
        $last = $api->requests[count($api->requests) - 1];
        self::assertInstanceOf(FakeRequest::class, $last);
        self::assertSame(['GET', '/calls', 'listCalls'], [$last->method, $last->path, $last->operation]);
        self::assertArrayHasKey('date_from', $last->query);
        self::assertSame(1, $api->count('GET', '/calls'));
    }

    // ------------------------------------------------------------------ the knobs the retry policy relies on

    public function testFailNextByStatusAndPath(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $me = $api->client(role: 'user', maxRetries: 0);
        $api->failNext(status: 503, method: 'GET', path: '/calls');
        try {
            $me->conversations->calls();
            self::fail('expected a 503');
        } catch (ApiError $e) {
            self::assertSame(503, $e->status);
        }
        self::assertCount(1, $me->conversations->calls()); // once only
    }

    /** @return array<string,array{0:string,1:int}> */
    public static function networkFailures(): array
    {
        return ['connect' => ['connect', 7], 'read timeout' => ['read_timeout', 28], 'write timeout' => ['write_timeout', 28], 'reused connection timeout' => ['reused_timeout', 28], 'undecodable' => ['undecodable', 61]];
    }

    #[DataProvider('networkFailures')]
    public function testFailNextNetworkFailuresCarryTheCurlErrorNumber(string $kind, int $errno): void
    {
        $api = new FakeApi();
        $http = new GuzzleClient(['handler' => HandlerStack::create($api->httpHandler()), 'http_errors' => false]);
        $api->failNext(network: $kind, path: '/auth/login');
        try {
            $http->post('https://app.intelligence.cloud/api/v1/auth/login', ['json' => ['email' => 'a@example.com', 'password' => 'pw']]);
            self::fail('expected a transfer error');
        } catch (\GuzzleHttp\Exception\TransferException $e) {
            $ctx = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
            self::assertSame($errno, $ctx['errno'] ?? null);
            // nothing was written only for "connect": no request size, no pretransfer time
            self::assertSame($kind === 'connect', $ctx['request_size'] === 0 && $ctx['pretransfer_time'] === 0.0, $kind);
            if ($kind === 'reused_timeout') {
                self::assertSame(0.0, $ctx['connect_time']); // an open connection: no connect time, yet the request left
                self::assertGreaterThan(0, $ctx['request_size']);
                self::assertGreaterThan(0.0, $ctx['pretransfer_time']);
            }
        }
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function refreshFailures(): array
    {
        return ['connect never used it' => ['connect', false], 'read timeout used it' => ['read_timeout', true],
            'reused-connection timeout used it' => ['reused_timeout', true], 'undecodable used it' => ['undecodable', true]];
    }

    #[DataProvider('refreshFailures')]
    public function testARefreshThatFailedAfterSendingHasUsedItsToken(string $kind, bool $used): void
    {
        $api = new FakeApi();
        $http = $this->raw($api);
        $login = json_decode((string) $http->post('/auth/login', ['json' => ['email' => 'a@example.com', 'password' => 'pw']])->getBody(), true);
        $api->failNext(network: $kind, path: '/auth/refresh');
        try {
            $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]]);
        } catch (\GuzzleHttp\Exception\TransferException) {
        }
        $again = $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]]);
        self::assertSame($used ? 401 : 200, $again->getStatusCode());
        self::assertSame($used, in_array('refresh_reused', array_column($api->authLog(), 0), true));
    }

    /** @return array<string,array{0:int,1:bool,2:bool}> status, afterProcessing, whether the token was used */
    public static function statusOnRefresh(): array
    {
        return ['503 before processing (the default)' => [503, false, false], '503 after the token was rotated' => [503, true, true],
            '429 always before' => [429, false, false], '429 even with afterProcessing' => [429, true, false]];
    }

    #[DataProvider('statusOnRefresh')]
    public function testAStatusOnRefreshUsesTheTokenOnlyWhenAskedTo(int $status, bool $after, bool $used): void
    {
        $api = new FakeApi();
        $http = $this->raw($api);
        $login = json_decode((string) $http->post('/auth/login', ['json' => ['email' => 'a@example.com', 'password' => 'pw']])->getBody(), true);
        $api->failNext(status: $status, path: '/auth/refresh', afterProcessing: $after);
        self::assertSame($status, $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]])->getStatusCode());
        self::assertSame($used ? 401 : 200, $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]])->getStatusCode());
        self::assertSame($used, in_array('refresh_reused', array_column($api->authLog(), 0), true));
    }

    public function testReusingARefreshTokenEndsEverySessionOfThatLogin(): void
    {
        $api = new FakeApi();
        $http = $this->raw($api);
        $login = json_decode((string) $http->post('/auth/login', ['json' => ['email' => 'a@example.com', 'password' => 'pw']])->getBody(), true);
        self::assertSame(200, $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]])->getStatusCode());
        self::assertSame(401, $http->post('/auth/refresh', ['json' => ['refresh_token' => $login['refresh_token']]])->getStatusCode());
        self::assertSame([['login', 'a@example.com'], ['refresh', 'a@example.com'], ['refresh_reused', 'a@example.com']], $api->authLog());
        // the access token issued by the renewal no longer works either
        $api->seedCalls(1);
        $me = $api->client(role: 'user');
        self::assertCount(1, $me->conversations->calls());
        $api->expireAccessTokens();
        self::assertCount(1, $me->conversations->calls()); // renewed once
        self::assertContains('refresh', array_column($api->authLog(), 0));
    }

    // ------------------------------------------------------------------ strictness

    private function raw(FakeApi $api): GuzzleClient
    {
        return new GuzzleClient(['base_uri' => 'https://app.intelligence.cloud/api/v1', 'handler' => HandlerStack::create($api->httpHandler()), 'http_errors' => false]);
    }

    public function testUnknownPathIsRefused(): void
    {
        $api = new FakeApi();
        $r = $this->raw($api)->get('/calls/export/all');
        self::assertSame(404, $r->getStatusCode());
        self::assertSame('NOT_FOUND', json_decode((string) $r->getBody(), true)['error']['code']);
        self::assertSame(404, $this->raw($api)->delete('/companies/x')->getStatusCode()); // a method the path does not have
    }

    public function testUnknownQueryParameterIsRefused(): void
    {
        $r = $this->raw(new FakeApi())->get('/calls', ['query' => ['page_size' => 10]]);
        self::assertSame(400, $r->getStatusCode());
        self::assertStringContainsString('page_size', json_decode((string) $r->getBody(), true)['error']['message']);
    }

    public function testQueryValuesAreCheckedAgainstTheirParameter(): void
    {
        $api = new FakeApi();
        $http = $this->raw($api);
        self::assertSame(400, $http->get('/calls', ['query' => ['limit' => 'ten']])->getStatusCode());
        self::assertSame(400, $http->get('/calls', ['query' => ['limit' => 9999]])->getStatusCode());
        self::assertSame(400, $http->get('/calls', ['query' => ['date_from' => 'yesterday']])->getStatusCode());
        self::assertSame(400, $http->get('/calls', ['query' => ['location_id' => 'not-a-uuid']])->getStatusCode());
    }

    public function testMissingRequiredBodyFieldIsRefused(): void
    {
        $api = new FakeApi();
        $r = $this->raw($api)->post('/locations/00000000-0000-4000-8000-000000000001/user-groups', ['json' => ['member_ids' => []]]);
        self::assertSame(422, $r->getStatusCode());
        self::assertStringContainsString('group_name', json_decode((string) $r->getBody(), true)['error']['message']);
        self::assertSame(422, $this->raw($api)->post('/auth/login', ['json' => ['email' => 'a@example.com']])->getStatusCode());
    }

    public function testUnknownBodyFieldAndWrongTypesAreRefused(): void
    {
        $api = new FakeApi();
        $http = $this->raw($api);
        $loc = '00000000-0000-4000-8000-000000000001';
        self::assertSame(422, $http->post("/locations/$loc/user-groups", ['json' => ['group_name' => 'A', 'colour' => 'red']])->getStatusCode());
        self::assertSame(422, $http->post("/locations/$loc/user-groups", ['json' => ['group_name' => 5]])->getStatusCode());
        self::assertSame(422, $http->post("/locations/$loc/user-groups", ['json' => ['group_name' => 'A', 'member_ids' => ['x']]])->getStatusCode());
    }

    public function testStrictnessCanBeSwitchedOff(): void
    {
        self::assertSame(501, $this->raw(new FakeApi(strict: false))->get('/nothing/here')->getStatusCode());
    }

    public function testClientRefusesAnotherHttpClient(): void
    {
        $this->expectException(\IntelligenceCloud\Exception\InvalidRequestError::class);
        (new FakeApi())->client(httpClient: new GuzzleClient());
    }

    public function testTheModuleNeedsNoDevDependency(): void
    {
        foreach (glob(__DIR__ . '/../../../src/Testing/*.php') ?: [] as $f) {
            self::assertDoesNotMatchRegularExpression('/PHPUnit/', (string) file_get_contents($f), basename($f));
        }
    }
}
