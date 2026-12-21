<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use IntelligenceCloud\Accounts\AlertSetting;
use IntelligenceCloud\Accounts\AlertSettings;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\Customer;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\Team;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Auth\Tokens;
use IntelligenceCloud\Client;
use IntelligenceCloud\Conversations\Conversations;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\AuthError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\ConnectorError;
use IntelligenceCloud\Exception\ConnectorTimeoutError;
use IntelligenceCloud\Exception\ExtensionMappingError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\MfaRequiredError;
use IntelligenceCloud\Exception\NetworkError;
use IntelligenceCloud\Exception\RateLimitError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\DedupStore;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/**
 * 0.3.0 policies: input checks before any request, the retry policy and the deadline, the error tree,
 * AccountError::find and the Deduplicator rule. Ported from the Python reference's test_policy.py and
 * test_review_030.py.
 */
final class PolicyTest extends TestCase
{
    private const UID = '0193b6d0-0000-7a3b-8c4d-000000000001';
    private const CTX_NEVER_LEFT = ['errno' => 7, 'connect_time' => 0.0, 'pretransfer_time' => 0.0, 'request_size' => 0];
    /** A timeout on a connection that was already open: connect time 0, but the request was written. */
    private const CTX_REUSED_TIMEOUT = ['errno' => 28, 'connect_time' => 0.0, 'pretransfer_time' => 4.0E-5, 'request_size' => 90];

    // ------------------------------------------------------------------ the error tree (copy this table)

    private const ERROR_TREE = [
        // [class, parent]
        ['ApiError', 'IntelligenceCloudError'],
        ['AuthError', 'ApiError'],
        ['ApiKeyNotAllowedError', 'ApiError'],
        ['MfaRequiredError', 'AuthError'],
        ['PasswordExpiredError', 'AuthError'],
        ['NotFoundError', 'ApiError'],
        ['ConflictError', 'ApiError'],
        ['ValidationError', 'ApiError'],
        ['RateLimitError', 'ApiError'],
        ['NetworkError', 'ApiError'],
        ['InvalidRequestError', 'IntelligenceCloudError'],
        ['WrongLoginError', 'IntelligenceCloudError'],
        ['FrontlineRequiredError', 'WrongLoginError'],
        ['ConnectorError', 'IntelligenceCloudError'],
        ['ConnectorTimeoutError', 'ConnectorError'],
        ['ExtensionMappingError', 'IntelligenceCloudError'],
        ['AccountError', 'IntelligenceCloudError'],
        ['WebhookPayloadError', 'IntelligenceCloudError'],
        ['PayloadTooLargeError', 'WebhookPayloadError'],
        ['WebhookSignatureError', 'IntelligenceCloudError'],
    ];

    /** @return array<string,array{0:string,1:string}> */
    public static function errorTree(): array
    {
        $out = [];
        foreach (self::ERROR_TREE as [$name, $parent]) {
            $out[$name] = [$name, $parent];
        }
        return $out;
    }

    #[DataProvider('errorTree')]
    public function testErrorTree(string $name, string $parent): void
    {
        $ns = 'IntelligenceCloud\\Exception\\';
        self::assertTrue(is_subclass_of($ns . $name, $ns . $parent), "$name is a $parent");
        self::assertTrue(is_subclass_of($ns . $name, $ns . 'IntelligenceCloudError'));
    }

    public function testTheTreeIsCompleteAndFilterErrorIsAnAlias(): void
    {
        $files = array_map(static fn (string $f) => basename($f, '.php'), glob(__DIR__ . '/../../src/Exception/*.php') ?: []);
        $files = array_values(array_diff($files, ['FilterError']));
        $want = array_merge(array_column(self::ERROR_TREE, 0), ['IntelligenceCloudError']);
        sort($files);
        sort($want);
        self::assertSame($want, $files);
        self::assertSame(InvalidRequestError::class, (new \ReflectionClass(\IntelligenceCloud\Exception\FilterError::class))->getName());
    }

    public function testApiErrorFields(): void
    {
        $e = new ConflictError(409, 'CONFLICT', 'server text 5555550142', 'req-1', 'op', [], null, false);
        self::assertSame('server text 5555550142', $e->serverMessage);
        self::assertSame([409, 'CONFLICT', 'req-1'], [$e->status, $e->errorCode, $e->requestId]);
        self::assertStringNotContainsString('5555550142', $e->getMessage());
        $m = new MfaRequiredError();
        self::assertSame('mfa_required', $m->errorCode);
        self::assertStringContainsString('31 March 2027', $m->getMessage());
        self::assertInstanceOf(AuthError::class, $m);
        $t = ConnectorTimeoutError::after(['id' => 'c1', 'status' => 'connecting'], 600);
        self::assertInstanceOf(ConnectorError::class, $t);
        self::assertSame(['c1', 'connecting'], [$t->connectorId, $t->connectorStatus]);
        $n = new NetworkError('timeout', 'x', false);
        self::assertSame([0, 'timeout', 'timeout', false], [$n->status, $n->errorCode, $n->kind, $n->requestSent]);
        self::assertNull($n->getPrevious());
    }

    public function testAccountErrorFind(): void
    {
        $conflict = new ConflictError(409, 'CONFLICT', 'x', null, null, ['2101']);
        $err = new AccountError('line', null, new ExtensionMappingError('u1', $conflict));
        self::assertSame($conflict, $err->find(ConflictError::class));
        self::assertSame('u1', $err->find(ExtensionMappingError::class)->userId);
        self::assertSame($conflict, $err->find(ApiError::class));
        self::assertNull($err->find(RateLimitError::class));
        self::assertNull((new AccountError('s', null, new InvalidRequestError('bad')))->find(ConflictError::class));
    }

    public function testTheClientTakesEmailAndPasswordFirst(): void
    {
        $params = (new \ReflectionMethod(Client::class, '__construct'))->getParameters();
        self::assertSame(['email', 'password'], [$params[0]->getName(), $params[1]->getName()]);
        $c = new Client('someone@example.com', 'pw');
        self::assertSame('0.6.0', Client::VERSION);
        self::assertNotNull($c);
    }

    public function testTheReadmeAndChangelogNameTheClientVersion(): void
    {
        $readme = (string) file_get_contents(__DIR__ . '/../../README.md');
        self::assertMatchesRegularExpression('/^Version (\d+\.\d+\.\d+)\./m', $readme);
        preg_match('/^Version (\d+\.\d+\.\d+)\./m', $readme, $m);
        self::assertSame(Client::VERSION, $m[1], 'the README states the version the client sends');
        self::assertStringContainsString('composer require intelligence-cloud/sdk:' . Client::VERSION, $readme);
        $changelog = (string) file_get_contents(__DIR__ . '/../../CHANGELOG.md');
        self::assertMatchesRegularExpression('/^## ' . preg_quote(Client::VERSION, '/') . '\b/m', $changelog);
        self::assertDoesNotMatchRegularExpression('/^Version (?!' . preg_quote(Client::VERSION, '/') . ')\d/m', $readme);
    }

    // ------------------------------------------------------------------ A1: checks before any request

    /** A client whose every request fails, and the number of requests it was asked to send. */
    private function down(): array
    {
        $count = 0;
        $c = $this->handled(function (RequestInterface $r) use (&$count) {
            $count++;
            return new ConnectException('down', $r, null, ['errno' => 7]);
        }, ['maxRetries' => 0]);
        return [$c, static function () use (&$count): int {
            return $count;
        }];
    }

    /** @return list<\Closure> */
    private function badCalls(Client $c): array
    {
        $now = new \DateTimeImmutable('now');
        $ago = static fn (int $d): \DateTimeImmutable => $now->modify("-$d days");
        $conv = $c->conversations;
        $acc = $c->accounts;
        $person = new PersonSpec('x@example.com', 'A', 'B');
        $team = new TeamSpec('Riverbend - Main', '1 River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers');
        $phone = new PersonSpec('x@example.com', 'A', 'B', phoneNumber: '+15555550100');
        return [
            fn () => $conv->calls(since: $ago(40)),
            fn () => $conv->calls(limit: 500),
            fn () => $conv->calls(number: '5555550142', search: 'billing'),
            fn () => $conv->calls(day: '2026-11-02', since: $now),
            fn () => $conv->calls(team: ''),
            fn () => $conv->alerts(status: 'open'),
            fn () => $conv->alerts(limit: 0),
            fn () => $conv->brief(''),
            fn () => $conv->transcript(null), // @phpstan-ignore-line
            fn () => $conv->recordingLink(''),
            fn () => $conv->callerHistory('5555550142', limit: 51),
            fn () => $conv->callerHistory(''),
            fn () => $conv->openTasks(due: 'tomorrow'),
            fn () => $conv->alert(''),
            fn () => $conv->teamView(null), // @phpstan-ignore-line
            fn () => $conv->topics(since: $ago(60)),
            fn () => $acc->createCustomer('not a spec'), // @phpstan-ignore-line
            fn () => $acc->createCustomer(new CustomerSpec('Riverbend Auto Group', $person, $team)), // no phone
            fn () => $acc->createCustomer(new CustomerSpec('Riverbend Auto Group', $phone, $team, alerts: new AlertSettings(lowSentiment: new AlertSetting(sentimentBelow: 0)))),
            fn () => $acc->getCustomer(''),
            fn () => $acc->addTeam('company-1', $team, null), // @phpstan-ignore-line
            fn () => $acc->setAlerts('company-1', null), // @phpstan-ignore-line
            fn () => $acc->setAlerts('company-1', new AlertSettings()),
            fn () => $acc->setConnector('company-1', 'netsapiens'), // @phpstan-ignore-line
            fn () => $acc->addBaseUser('company-1', $person, 't', ''),
            fn () => $acc->addBaseUser('company-1', 'x@example.com', 't', '2101'), // @phpstan-ignore-line
            fn () => $acc->addBaseManager('company-1', $person, []),
            fn () => $acc->addIntegrationUser('company-1', new PersonSpec('x@example.com', 'A', 'B', authMethod: 'sso')),
            fn () => $acc->changeLicense('company-1', 'u1', 'manager'),
            fn () => $acc->moveUser('company-1', 'u1', 't', 't'),
            fn () => $acc->changeLine('company-1', 'u1', '2101', '2101'),
            fn () => $acc->removeUser('company-1', ''),
            fn () => $acc->listMembers('company-1', license: 'everyone'),
            fn () => $acc->sendInvitations('company-1', userIds: 'u1'), // @phpstan-ignore-line
            fn () => $acc->activateAlerts(''),
            fn () => $acc->offboardCustomer(null), // @phpstan-ignore-line
        ];
    }

    public function testBadInputThrowsBeforeAnyRequest(): void
    {
        [$c, $count] = $this->down();
        foreach ($this->badCalls($c) as $i => $call) {
            try {
                $call();
                self::fail("case $i did not throw");
            } catch (InvalidRequestError | \TypeError) {
                // refused by a check, or by a type: either way before a request
            }
            self::assertSame(0, $count(), "case $i sent a request");
        }
    }

    // ------------------------------------------------------------------ A2: the retry policy

    private static function store(): InMemoryTokenStore
    {
        $s = new InMemoryTokenStore();
        $s->set(new Tokens('A1', 'R1', 0));
        return $s;
    }

    private static function signin(int $expires = 899): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'A1', 'refresh_token' => 'R1', 'token_type' => 'Bearer', 'expires_in' => $expires, 'user' => ['id' => self::UID, 'role' => 'frontline_user']]));
    }

    private static function jsonResponse(int $status, mixed $body = [], array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($body));
    }

    private static function path(RequestInterface $r): string
    {
        return preg_replace('#^/api/v1#', '', $r->getUri()->getPath());
    }

    public function testSignInRetriesA503AndANetworkFailure(): void
    {
        $logins = 0;
        $c = $this->handled(function (RequestInterface $r) use (&$logins) {
            if (self::path($r) === '/auth/login') {
                $logins++;
                if ($logins === 1) {
                    return self::jsonResponse(503, ['error' => ['code' => 'UNAVAILABLE']]);
                }
                if ($logins === 2) {
                    return new ConnectException('down', $r, null, self::CTX_NEVER_LEFT);
                }
                return self::signin();
            }
            return self::jsonResponse(200, ['data' => ['id' => self::UID, 'role' => 'frontline_user']]);
        });
        $c->account->getMe();
        self::assertSame(3, $logins);
        self::assertCount(2, $this->sleeps);
    }

    public function testSignInIsNotRetriedAfterATimeoutOnceTheRequestWasSent(): void
    {
        $logins = 0;
        $c = $this->handled(function (RequestInterface $r) use (&$logins) {
            $logins++;
            return new ConnectException('slow', $r, null, self::CTX_REUSED_TIMEOUT);
        });
        try {
            $c->login();
            self::fail('expected NetworkError');
        } catch (NetworkError $e) {
            self::assertTrue($e->requestSent);
        }
        self::assertSame(1, $logins);
    }

    public function testSignIn429LongerThanTheWaitFailsAtOnce(): void
    {
        $c = $this->handled(fn () => self::jsonResponse(429, ['error' => ['code' => 'RATE_LIMITED']], ['Retry-After' => '120']));
        try {
            $c->login();
            self::fail('expected RateLimitError');
        } catch (RateLimitError $e) {
            self::assertSame(120.0, $e->retryAfter);
        }
        self::assertSame([], $this->sleeps);
        self::assertCount(1, $this->history);
    }

    public function testSignIn429WithinTheWaitWaitsRetryAfterOnce(): void
    {
        $c = $this->handled(fn (RequestInterface $r, int $n) => $n === 0 ? self::jsonResponse(429, [], ['Retry-After' => '5']) : self::signin());
        $c->login();
        self::assertSame([5.0], $this->sleeps);
    }

    public function testReadsRetry5xxUpToMaxRetriesAndCreatesDoNot(): void
    {
        $c = $this->handled(fn (RequestInterface $r) => self::path($r) === '/auth/login' ? self::signin() : self::jsonResponse(503, ['error' => ['code' => 'UNAVAILABLE']]), ['maxRetries' => 3]);
        try {
            $c->account->getMe();
            self::fail('expected ApiError');
        } catch (ApiError $e) {
            self::assertSame(503, $e->status);
        }
        $me = array_filter($this->history, fn ($h) => self::path($h['request']) === '/me');
        self::assertCount(4, $me);
        self::assertCount(3, $this->sleeps);
        foreach ($this->sleeps as $s) {
            self::assertLessThanOrEqual(8 * 1.5, $s);
        }
        try {
            $c->companies->createCompany(self::UID, ['company_name' => 'Riverbend Auto Group', 'primary_admin_contact_name' => 'A', 'primary_admin_contact_email' => 'a@example.com', 'primary_admin_contact_phone' => '+15555550100']);
            self::fail('expected ApiError');
        } catch (ApiError) {
            self::assertTrue(true);
        }
        $posts = array_filter($this->history, fn ($h) => $h['request']->getMethod() === 'POST' && str_ends_with(self::path($h['request']), '/companies'));
        self::assertCount(1, $posts);
    }

    public function testUserCreateRetriesWithTheSameIdempotencyKey(): void
    {
        $keys = [];
        $c = $this->handled(function (RequestInterface $r) use (&$keys) {
            if (self::path($r) === '/auth/login') {
                return self::signin();
            }
            $keys[] = $r->getHeaderLine('Idempotency-Key');
            return count($keys) === 1 ? self::jsonResponse(503, []) : self::jsonResponse(201, ['data' => ['type' => 'company_user', 'attributes' => ['id' => self::UID]]]);
        });
        $c->users->createCompanyUser(self::UID, ['email' => 'a@example.com', 'first_name' => 'A', 'last_name' => 'B', 'role' => 'frontline_user']);
        self::assertCount(2, $keys);
        self::assertSame($keys[0], $keys[1]);
        self::assertNotSame('', $keys[0]);
    }

    public function testRenewalRetriesOnlyARequestThatNeverLeft(): void
    {
        $sent = [];
        $refreshes = 0;
        $c = $this->handled(function (RequestInterface $r) use (&$sent, &$refreshes) {
            $p = self::path($r);
            if ($p === '/auth/login') {
                $sent[] = 'login';
                return self::signin(9);
            }
            if ($p === '/auth/refresh') {
                $sent[] = 'refresh';
                $refreshes++;
                if ($refreshes === 1) {
                    return new ConnectException('no route', $r, null, self::CTX_NEVER_LEFT); // never reached the server: retried
                }
                if ($refreshes === 2) {
                    return new ConnectException('slow', $r, null, self::CTX_REUSED_TIMEOUT); // may have been used: not sent again
                }
                return self::signin(900);
            }
            return self::jsonResponse(200, ['data' => ['id' => self::UID, 'role' => 'frontline_user']]);
        }, [], self::store());
        $c->account->getMe();
        self::assertSame(['refresh', 'refresh', 'login'], $sent);
    }

    // ------------------------------------------------------------------ B1: renewal and the cURL mapping

    /** @param \Closure(RequestInterface):(Response|\Throwable) $fail */
    private function runRefresh(\Closure $fail): array
    {
        $sent = [];
        $c = $this->handled(function (RequestInterface $r) use (&$sent, $fail) {
            $p = self::path($r);
            if ($p === '/auth/login') {
                $sent[] = 'login';
                return self::signin(9);
            }
            if ($p === '/auth/refresh') {
                $sent[] = 'refresh:' . json_decode((string) $r->getBody(), true)['refresh_token'];
                if (count(array_filter($sent, fn ($s) => $s !== 'login')) === 1) {
                    return $fail($r);
                }
                return self::signin(900);
            }
            return self::jsonResponse(200, ['data' => ['id' => self::UID, 'role' => 'frontline_user']]);
        }, [], self::store());
        $c->account->getMe();
        return $sent;
    }

    /** @return array<string,array{0:\Closure}> */
    public static function mayHaveLeft(): array
    {
        $ex = static fn (int $errno, array $more = []) => static fn (RequestInterface $r) => new ConnectException('x', $r, null, ['errno' => $errno] + $more);
        return [
            '502' => [static fn () => new Response(502, [], '{}')],
            '500' => [static fn () => new Response(500, [], '{}')],
            'operation timeout after connecting (28)' => [$ex(28, ['connect_time' => 0.01, 'pretransfer_time' => 0.02, 'request_size' => 90])],
            // keep-alive: connect time is 0 although the request was written (reviewer probe: the same token arrived twice)
            'timeout on a reused connection (28, connect time 0, request written)' => [static fn (RequestInterface $r) => new ConnectException('x', $r, null, self::CTX_REUSED_TIMEOUT)],
            'TLS failure after the request began (35, request written)' => [$ex(35, ['request_size' => 90, 'pretransfer_time' => 0.02])],
            'could not connect, but the context has no request figures' => [$ex(7)],
            'request size without a pretransfer time' => [$ex(7, ['request_size' => 0])],
            'connection reset (56)' => [$ex(56)],
            'nothing received (52)' => [$ex(52)],
            'unreadable body (61)' => [static fn (RequestInterface $r) => new RequestException('x', $r, null, null, ['errno' => 61])],
            'no cURL number (another handler)' => [static fn (RequestInterface $r) => new ConnectException('x', $r)],
            'timeout without a connect time' => [$ex(28)],
        ];
    }

    #[DataProvider('mayHaveLeft')]
    public function testARefreshTokenThatMayBeUsedIsNeverSentAgain(\Closure $fail): void
    {
        self::assertSame(['refresh:R1', 'login'], $this->runRefresh($fail));
    }

    /** @return array<string,array{0:int,1:array<string,mixed>}> */
    public static function neverLeft(): array
    {
        return [
            'could not resolve the host (6)' => [6, []],
            'could not connect (7)' => [7, []],
            'TLS handshake failed (35)' => [35, []],
            'certificate refused (60)' => [60, []],
            'connect timeout (28, nothing written)' => [28, ['connect_time' => 0.0]],
        ];
    }

    /** @param array<string,mixed> $ctx */
    #[DataProvider('neverLeft')]
    public function testARefreshThatNeverLeftIsSentAgain(int $errno, array $ctx): void
    {
        $sent = $this->runRefresh(static fn (RequestInterface $r) => new ConnectException('x', $r, null, ['errno' => $errno, 'request_size' => 0, 'pretransfer_time' => 0.0] + $ctx));
        self::assertSame(['refresh:R1', 'refresh:R1'], $sent);
    }

    public function testTheNetworkErrorSaysWhetherTheRequestLeft(): void
    {
        $none = ['request_size' => 0, 'pretransfer_time' => 0.0, 'connect_time' => 0.0];
        $written = ['request_size' => 90, 'pretransfer_time' => 0.02, 'connect_time' => 0.01];
        foreach ([[7, $none, false], [6, $none, false], [28, $none, false], [35, $none, false],
            [28, $written, true], [35, $written, true], [7, ['connect_time' => 0.0], true], [7, [], true], [56, $none, true], [null, $none, true]] as [$errno, $more, $sent]) {
            $c = $this->handled(fn (RequestInterface $r) => new ConnectException('x', $r, null, ($errno !== null ? ['errno' => $errno] : []) + $more), ['maxRetries' => 0]);
            try {
                $c->login();
                self::fail('expected NetworkError');
            } catch (NetworkError $e) {
                self::assertSame($sent, $e->requestSent, "errno " . var_export($errno, true));
                self::assertNull($e->getPrevious());
            }
        }
    }

    public function testTheFakeCatchesRefreshTokenReuse(): void
    {
        foreach ([['status' => 502, 'afterProcessing' => true], ['status' => 503, 'afterProcessing' => true], ['network' => 'read_timeout'], ['network' => 'write_timeout'], ['network' => 'reused_timeout'], ['network' => 'undecodable']] as $failure) {
            $api = new FakeApi();
            $api->seedCalls(1);
            $me = $api->client(role: 'user');
            $me->conversations->calls();
            $api->expireAccessTokens();
            $api->failNext(...$failure, path: '/auth/refresh');
            $me->conversations->calls(); // renewal fails after the platform used the token: the client signs in
            $kinds = array_map(static fn ($e) => $e[0], $api->authLog());
            self::assertNotContains('refresh_reused', $kinds, json_encode($failure));
            self::assertSame(['refresh', 'login'], array_slice($kinds, -2), json_encode($failure));
        }
    }

    public function testAStatusOnRefreshBeforeProcessingLeavesTheTokenUnusedAndTheClientSignsIn(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $me = $api->client(role: 'user');
        $me->conversations->calls();
        $api->expireAccessTokens();
        $api->failNext(status: 503, path: '/auth/refresh'); // the default: before the platform used the token
        $me->conversations->calls();
        $kinds = array_map(static fn ($e) => $e[0], $api->authLog());
        self::assertNotContains('refresh_reused', $kinds);
        self::assertSame('login', end($kinds)); // never resent: the client signed in
        self::assertSame(1, count(array_filter($kinds, fn ($k) => $k === 'login')) - 1);
    }

    // ------------------------------------------------------------------ B2: arguments read once

    public function testGeneratorsAreReadOnce(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer(teams: 2, people: true);
        $admin = $api->client(role: 'admin');
        $cust = $admin->accounts->getCustomer($s->companyId());
        $gen = static function (array $items) {
            yield from $items;
        };
        $m = $admin->accounts->addBaseManager($cust, new PersonSpec('gen.mgr@example.com', 'G', 'M'), $gen($cust->teams), invite: false);
        $ids = array_map(fn ($t) => $t->locationId, $cust->teams);
        $got = $m->teams;
        sort($ids);
        sort($got);
        self::assertSame($ids, $got);
        $uid = $s->baseUsers['base.user11@example.com'] ?? array_values($s->baseUsers)[0];
        $up = $admin->accounts->changeLicense($cust, $uid, 'base_manager', teams: $gen(array_slice($cust->teams, 0, 1)));
        self::assertSame('base_manager', $up->license);
        self::assertSame([$m->userId], $admin->accounts->sendInvitations($cust, userIds: $gen([$m->userId])));
        $admin->accounts->setAlerts($cust, new AlertSettings(customerThreat: new AlertSetting(phrases: $gen(['example phrase one']))));
        $ref = new \ReflectionProperty($api, 'rules');
        $rules = array_filter($ref->getValue($api), fn ($r) => $r['name'] === 'Customer Threat');
        self::assertNotEmpty($rules);
        foreach ($rules as $r) {
            self::assertSame(['example phrase one'], $r['triggers'][1]['config']['keywords']);
        }
    }

    // ------------------------------------------------------------------ S1: types and shapes

    public function testWrongValuesThrowInvalidRequestWithNoRequest(): void
    {
        [$c, $count] = $this->down();
        $acc = $c->accounts;
        $conv = $c->conversations;
        $team = new TeamSpec('Main', '1 Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers');
        $p = static fn (array $over = []): PersonSpec => new PersonSpec(...($over + ['email' => 'x@example.com', 'firstName' => 'A', 'lastName' => 'B']));
        $cust = new Customer('c1', teams: [new Team('L1', 'Main')]);
        $cases = [
            fn () => $acc->addBaseUser('c1', $p(['email' => 'no-at-sign']), 't', '1'),
            fn () => $acc->createCustomer(new CustomerSpec('Co', $p(['phoneNumber' => '+15555550100']), new TeamSpec('Main', ' ', 'Springfield', 'IL', 'US', '62701', 'v'))),
            fn () => $acc->createCustomer(new CustomerSpec(' ', $p(['phoneNumber' => '+15555550100']), $team)),
            fn () => $acc->addBaseUser($cust, $p(), new Team('L9', 'Other'), '2101'),
            fn () => $acc->moveUser('c1', 'u1', new Team('L1', 'Main'), new Team('L1', 'Main')),
            fn () => $acc->moveUser($cust, 'u1', 'L1', 'Main'), // both name the same team
            fn () => $acc->addBaseUser('c1', $p(), 't', '   '),
            fn () => $acc->setAlerts('c1', new AlertSettings()),
            fn () => $acc->setConnector('c1', new ConnectorSpec('netsapiens', ['k' => 'v'], timeout: -1.0)),
            fn () => $acc->setConnector('c1', new ConnectorSpec(' ', ['k' => 'v'])),
            fn () => $conv->openTasks(due: '20261102'),
            fn () => $conv->openTasks(due: '2026-13-45'),
            fn () => $conv->reference('..'),
            fn () => $conv->reference('../admin'),
            fn () => $conv->reference(str_repeat('a', 129)),
        ];
        foreach ($cases as $i => $case) {
            try {
                $case();
                self::fail("case $i did not throw");
            } catch (InvalidRequestError | \TypeError) {
                self::assertSame(0, $count(), "case $i sent a request");
            }
        }
    }

    public function testDueDateAcceptsOnlyYyyyMmDd(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $conv = $api->client(role: 'user')->conversations;
        self::assertIsArray($conv->openTasks(due: '2026-11-02'));
        self::assertIsArray($conv->openTasks(due: new \DateTimeImmutable('2026-11-02')));
    }

    // ------------------------------------------------------------------ S4: the deadline

    private function clocked(): \stdClass
    {
        $k = new \stdClass();
        $k->now = 0.0;
        $k->clock = static fn (): float => $k->now;
        $k->sleep = static function (float $s) use ($k): void {
            $k->now += $s;
        };
        return $k;
    }

    public function testDeadlineCapsRetryWaitsAndFailsWithoutSleepingFirst(): void
    {
        $k = $this->clocked();
        $c = $this->handled(fn (RequestInterface $r) => self::path($r) === '/auth/login' ? self::signin() : self::jsonResponse(429, ['error' => ['code' => 'RATE_LIMITED']], ['Retry-After' => '30']),
            ['sleeper' => $k->sleep, 'clock' => $k->clock, 'deadline' => 40.0]);
        try {
            $c->account->getMe();
            self::fail('expected RateLimitError');
        } catch (RateLimitError $e) {
            self::assertSame(30.0, $k->now); // one wait fit; the second would pass the deadline
            self::assertSame(30.0, $e->retryAfter);
        }
    }

    public function testDeadlineStopsNetworkRetriesWithATimeout(): void
    {
        $k = $this->clocked();
        $timeouts = [];
        $connects = [];
        $c = $this->handled(function (RequestInterface $r, int $n, array $o) use ($k, &$timeouts, &$connects) {
            $timeouts[] = $o['timeout'];
            $connects[] = $o['connect_timeout'];
            $k->now += 25; // each attempt takes 25 s before failing
            return new ConnectException('down', $r, null, self::CTX_NEVER_LEFT);
        }, ['sleeper' => $k->sleep, 'clock' => $k->clock, 'deadline' => 60.0, 'timeout' => 30.0, 'maxRetries' => 10]);
        try {
            $c->login();
            self::fail('expected NetworkError');
        } catch (NetworkError $e) {
            self::assertSame('timeout', $e->kind);
            self::assertLessThanOrEqual(60 + 25, $k->now);
        }
        self::assertEqualsWithDelta(30.0, $timeouts[0], 1e-9); // one attempt gets the timeout
        self::assertEqualsWithDelta(30 * 0.2, $connects[0], 1e-9);
        foreach ($timeouts as $t) {
            self::assertLessThanOrEqual(30.0, $t);
        }
        self::assertLessThan($timeouts[0], $timeouts[count($timeouts) - 1]); // later attempts get what is left
    }

    public function testDeadlineAndTimeoutAreChecked(): void
    {
        foreach ([0.0, -1.0] as $bad) {
            try {
                new Client('a@example.com', 'pw', deadline: $bad);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
            try {
                new Client('a@example.com', 'pw', timeout: $bad);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
    }

    // ------------------------------------------------------------------ S5b + S5c: knobs and strictness

    public function testFailNextCoversEachFailureTheSdkDistinguishes(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $me = $api->client(role: 'user');
        $api->failNext(status: 503, method: 'GET', path: '/calls');
        self::assertCount(1, $me->conversations->calls()); // a 5xx on a read is retried
        $api->failNext(network: 'read_timeout', path: '/calls');
        self::assertCount(1, $me->conversations->calls()); // so is a timeout
        $api->failNext(network: 'undecodable', path: '/calls');
        try {
            $me->conversations->calls();
            self::fail('expected NetworkError');
        } catch (NetworkError $e) {
            self::assertSame('decoding', $e->kind); // an unreadable answer is not retried
        }
        $api->failNext(network: 'connect');
        self::assertCount(1, $me->conversations->calls());
        foreach ([fn () => $api->failNext(), fn () => $api->failNext(network: 'dns')] as $bad) {
            try {
                $bad();
                self::fail('expected an error');
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    /** @return array<string,array{0:string,1:string,2:mixed,3:?array,4:int}> */
    public static function strictCases(): array
    {
        return [
            'yes for a boolean' => ['PATCH', '/locations/%s/insights-hub/config', ['monitor_all_numbers' => 'yes'], null, 422],
            'unknown body field' => ['PATCH', '/locations/%s/insights-hub/config', ['monitor_all_numbers' => false, 'zzz' => 1], null, 422],
            'number for a string' => ['POST', '/locations/%s/user-groups', ['group_name' => 5], null, 422],
            'limit as text' => ['GET', '/calls', null, ['limit' => '500'], 400],
            'status outside its enum' => ['GET', '/calls', null, ['status' => 'bogus'], 400],
            'location_id not a uuid' => ['GET', '/calls', null, ['location_id' => 'not-a-uuid'], 400],
            'date-time without a zone' => ['GET', '/calls', null, ['date_from' => '2026-11-01T00:00:00'], 400],
            'multi_leg as text' => ['GET', '/calls', null, ['multi_leg' => 'yes'], 400],
        ];
    }

    #[DataProvider('strictCases')]
    public function testStrictModeChecksValues(string $method, string $path, mixed $body, ?array $query, int $status): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer(people: false);
        $raw = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($api->httpHandler()), 'http_errors' => false, 'base_uri' => 'https://app.intelligence.cloud/api/v1']);
        $lid = $s->customer->teams[0]->locationId;
        $opts = ['headers' => ['Authorization' => 'Bearer x']];
        if ($body !== null) {
            $opts['json'] = $body;
        }
        if ($query !== null) {
            $opts['query'] = $query;
        }
        $r = $raw->request($method, 'https://app.intelligence.cloud/api/v1' . sprintf($path, $lid), $opts);
        self::assertSame($status, $r->getStatusCode(), (string) $r->getBody());
        self::assertSame('VALIDATION_ERROR', json_decode((string) $r->getBody(), true)['error']['code']);
    }

    // ------------------------------------------------------------------ N1 / N3 / N5

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function badAlertIds(): array
    {
        return [
            'dots' => [['alert_id' => '..']],
            'path and query' => [['alert_id' => '../../admin?x=1#']],
            'number, with a nested id' => [['alert_id' => 5, 'alert' => ['id' => 'evil']]],
            'too long' => [['alert_id' => str_repeat('a', 129)]],
            'space' => [['alert' => ['id' => 'a b']]],
        ];
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('badAlertIds')]
    public function testFirstAlertIdsArePlain(array $payload): void
    {
        $this->expectException(WebhookPayloadError::class);
        Webhooks::parseFirstAlertEvent($payload);
    }

    public function testLinksCarryOnlyPlainIds(): void
    {
        $api = new FakeApi();
        $ref = new \ReflectionProperty($api, 'callRows');
        $ref->setValue($api, [['id' => '../x', 'call_date' => gmdate('Y-m-d\TH:i:s\Z')]]);
        $b = $api->client(role: 'user')->conversations->calls()[0];
        self::assertSame('../x', $b->id);
        self::assertNull($b->link);
        self::assertSame('fa_123-x', Webhooks::parseFirstAlertEvent(['alert_id' => 'fa_123-x'])->alertId);
    }

    public function testFindSurvivesACauseThatIsNotAnException(): void
    {
        $err = new AccountError('s', null, new \RuntimeException('oops'));
        self::assertNull($err->find(ConflictError::class));
    }

    public function testTheFakeSurfaceIsSmallAndAHttpClientIsRefused(): void
    {
        $api = new FakeApi();
        try {
            $api->client(httpClient: new \GuzzleHttp\Client());
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        try {
            $api->client(role: 'superuser');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertTrue(true);
        }
        $public = array_map(fn (\ReflectionMethod $m) => $m->getName(), (new \ReflectionClass($api))->getMethods(\ReflectionMethod::IS_PUBLIC));
        $props = array_map(fn (\ReflectionProperty $p) => $p->getName(), (new \ReflectionClass($api))->getProperties(\ReflectionProperty::IS_PUBLIC));
        $all = array_values(array_diff(array_merge($public, $props), ['__construct', '__debugInfo', '__get', '__isset']));
        sort($all);
        $want = ['client', 'newApiKey', 'httpHandler', 'seedCustomer', 'seedCalls', 'connectorOutcome', 'failNext', 'failWrite', 'networkDown', 'rateLimit',
            'expireAccessTokens', 'settleConnector', 'requests', 'writes', 'writesSince', 'count', 'resetLog', 'authLog', 'products', 'numbers', 'faNumbers', 'ihNumbers', 'groupMembers'];
        sort($want);
        self::assertSame($want, $all);
    }

    // ------------------------------------------------------------------ C: the Deduplicator

    private static function sample(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../examples/after-call-sample.json'), true);
    }

    public function testDeduplicatorRule(): void
    {
        $body = self::sample();
        $d = new Deduplicator();
        $raw = json_encode($body);
        self::assertFalse($d->seen($raw));
        self::assertFalse($d->seen($raw)); // seen() only checks: nothing is recorded until remember()
        $d->remember($raw);
        self::assertTrue($d->seen($raw)); // identical re-delivery
        self::assertTrue($d->seen(Webhooks::parseAfterCallEvent($raw))); // the same delivery, parsed
        $pretty = $body;
        ksort($pretty);
        self::assertTrue($d->seen(json_encode($pretty, JSON_PRETTY_PRINT))); // formatting and key order do not matter
        self::assertTrue($d->seen("\xEF\xBB\xBF" . $raw)); // a BOM
        $newer = $body;
        $newer['summary']['text'] = 'Updated summary.';
        self::assertFalse($d->seen($newer)); // same call, newer data: never dropped
        self::assertSame($body['call']['id'], Deduplicator::upsertKey($newer));
        self::assertSame($body['call']['id'], Webhooks::upsertKey($raw));
        $other = $body;
        $other['call']['id'] = '0193b6d0-0000-7a3b-8c4d-000000000002';
        self::assertFalse($d->seen($other)); // different call
        $alert = ['alert_id' => '0193b6e1-1e2f-7a3b-8c4d-5e6f7a8b9c02', 'rule_name' => 'Upset Customer'];
        $d->remember($alert);
        self::assertTrue($d->seen(json_encode($alert)));
        self::assertSame($alert['alert_id'], Webhooks::upsertKey($alert));
    }

    public function testAnIdAloneIsRefused(): void
    {
        $d = new Deduplicator();
        foreach ([self::sample()['call']['id'], '0193b6e1-alert'] as $bare) {
            try {
                $d->seen($bare);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError $e) {
                self::assertStringContainsString('seen(event)', $e->getMessage());
            }
            try {
                $d->remember($bare);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertFalse(method_exists($d, 'isDuplicate'));
        self::assertFalse(method_exists($d, 'isNew'));
    }

    public function testAFailedStoreIsProcessedAgainOnRetry(): void
    {
        // The receiver pattern: parse, if seen answer 2xx, upsert, remember, 2xx. A storage failure answers 5xx unremembered.
        $d = new Deduplicator();
        $stored = [];
        $failNext = true;
        $receive = function (string $body) use ($d, &$stored, &$failNext): int {
            $ev = Webhooks::parseAfterCallEvent($body);
            if ($d->seen($ev)) {
                return 204;
            }
            try {
                if ($failNext) {
                    $failNext = false;
                    throw new \RuntimeException('disk full');
                }
                $stored[Deduplicator::upsertKey($ev)] = $ev->raw;
            } catch (\RuntimeException) {
                return 503;
            }
            $d->remember($ev);
            return 204;
        };
        $raw = (string) file_get_contents(__DIR__ . '/../../examples/after-call-sample.json');
        self::assertSame(503, $receive($raw));
        self::assertSame([], $stored); // the store failed: not remembered
        self::assertSame(204, $receive($raw));
        self::assertCount(1, $stored); // the sender's retry is processed
        $first = reset($stored);
        self::assertSame(204, $receive($raw));
        self::assertSame($first, reset($stored)); // exact re-delivery skipped
        $newer = json_decode($raw, true);
        $newer['summary']['text'] = 'The refund was approved.';
        self::assertSame(204, $receive(json_encode($newer)));
        self::assertSame('The refund was approved.', reset($stored)['summary']['text']); // newer data replaces
    }

    public function testDeduplicatorUsesASharedStore(): void
    {
        $store = new class implements DedupStore {
            /** @var array<string,true> */
            public array $keys = [];

            public function has(string $key): bool
            {
                return isset($this->keys[$key]);
            }

            public function add(string $key): void
            {
                $this->keys[$key] = true;
            }
        };
        $a = new Deduplicator($store);
        $b = new Deduplicator($store);
        $raw = (string) file_get_contents(__DIR__ . '/../../examples/after-call-sample.json');
        $a->remember($raw);
        self::assertTrue($b->seen($raw));
    }
}
