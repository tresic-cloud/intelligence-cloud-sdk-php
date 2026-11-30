<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\IntelligenceCloudError;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the shared behaviour scenarios (tests/Unit/fixtures/fake_behaviour_vectors.json, the same file the
 * Python SDK reads) against FakeApi. The format: setup (strict, connector_outcome, seed, clients), steps
 * (knobs, copy_tokens, calls by neutral name with expectations) and scenario expectations (requests,
 * auth_log, counts). Placeholders: {company_id}, {location_id}, {email:<name>}.
 */
final class BehaviourScenariosTest extends TestCase
{
    /** @return array<string,array{0:array<string,mixed>}> */
    public static function scenarios(): array
    {
        $out = [];
        foreach (json_decode((string) file_get_contents(__DIR__ . '/fixtures/fake_behaviour_vectors.json'), true, 512, JSON_THROW_ON_ERROR) as $i => $s) {
            $out[$i . ' ' . $s['name']] = [$s];
        }
        return $out;
    }

    /** @param array<string,string> $ctx */
    private static function fill(mixed $v, array $ctx): mixed
    {
        if (is_string($v)) {
            return preg_replace_callback('/\{([a-z_]+(?::[^}]+)?)\}/', static fn ($m) => $ctx[$m[1]] ?? $m[0], $v);
        }
        if (is_array($v)) {
            return array_map(static fn ($x) => self::fill($x, $ctx), $v);
        }
        return $v;
    }

    private static function camel(string $s): string
    {
        return lcfirst(str_replace('_', '', ucwords($s, '_')));
    }

    private static function is(\Throwable $e, string $name): bool
    {
        for ($c = get_class($e); $c !== false; $c = get_parent_class($c)) {
            if (substr(strrchr('\\' . $c, '\\'), 1) === $name) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed> $scenario */
    #[DataProvider('scenarios')]
    public function testScenario(array $scenario): void
    {
        $setup = $scenario['setup'] ?? [];
        $api = new FakeApi($setup['connector_outcome'] ?? 'active', 'admin', $setup['strict'] ?? true);
        $ctx = [];
        $seed = $setup['seed'] ?? 'none';
        if (str_starts_with($seed, 'customer')) {
            $s = $api->seedCustomer();
            $ctx['company_id'] = $s->companyId;
            $ctx['location_id'] = $s->customer->teams[0]->locationId;
            foreach ($s->people as $p) {
                $ctx['email:' . explode('@', $p->email)[0]] = $p->email;
            }
            if (str_ends_with($seed, '+calls')) {
                $api->seedCalls(2, $ctx['location_id']);
            }
        }
        $clients = [];
        $stores = [];
        foreach ($setup['clients'] ?? ['a' => ['role' => 'user']] as $key => $spec) {
            $stores[$key] = new InMemoryTokenStore();
            $opts = ['maxRetries' => $spec['max_retries'] ?? 3, 'tokenStore' => $stores[$key]];
            $asUser = self::fill($spec['as_user'] ?? null, $ctx);
            $clients[$key] = $api->client(...($opts + ['role' => $spec['role'] ?? 'user', 'asUser' => $asUser]));
        }
        $observed = [];
        foreach ($scenario['steps'] as $step) {
            if (isset($step['knob'])) {
                $args = self::fill($step['args'] ?? [], $ctx);
                switch ($step['knob']) {
                    case 'copy_tokens':
                        $stores[$step['to']]->set($stores[$step['from']]->get());
                        break;
                    case 'connector_outcome':
                        $api->connectorOutcome = $args['value'];
                        break;
                    default:
                        $named = [];
                        foreach ($args as $k => $v) {
                            $named[self::camel($k)] = $v;
                        }
                        $api->{self::camel($step['knob'])}(...$named);
                }
                continue;
            }
            $args = self::fill($step['args'] ?? [], $ctx);
            if ($step['call'] === 'raw') {
                $http = new GuzzleClient(['base_uri' => 'https://app.intelligence.cloud', 'handler' => HandlerStack::create($api->httpHandler()), 'http_errors' => false]);
                $login = json_decode((string) $http->post('/api/v1/auth/login', ['json' => ['email' => 'raw.caller@example.com', 'password' => 'x']])->getBody(), true);
                $opts = ['headers' => ['Authorization' => 'Bearer ' . $login['access_token']]];
                if (isset($args['query'])) {
                    $opts['query'] = $args['query'];
                }
                if (isset($args['body'])) {
                    $opts['json'] = $args['body'];
                }
                $observed[] = ['status' => $http->request($args['method'], '/api/v1' . $args['path'], $opts)->getStatusCode()];
                continue;
            }
            try {
                $result = self::call($clients[$step['client'] ?? 'a'], $step['call'], $args);
                $out = ['ok' => true];
                if ($result instanceof \IntelligenceCloud\Accounts\Team) {
                    $out['connector_status'] = $result->connectorStatus;
                }
                if (is_array($result) && array_is_list($result)) {
                    $out['count'] = count($result);
                }
            } catch (IntelligenceCloudError $e) {
                $out = ['error' => $e, 'request_sent' => property_exists($e, 'requestSent') ? $e->requestSent : null,
                    'status' => property_exists($e, 'status') ? $e->status : null];
                if ($e instanceof AccountError) {
                    $out['cause'] = $e->cause;
                }
            }
            $observed[] = $out;
        }
        $callSteps = array_values(array_filter($scenario['steps'], static fn ($s) => isset($s['call'])));
        foreach ($callSteps as $i => $step) {
            foreach ($step['expect'] ?? [] as $k => $want) {
                $got = $observed[$i][$k] ?? null;
                if ($k === 'error' || $k === 'cause') {
                    self::assertInstanceOf(\Throwable::class, $got, "step $i ($step[call]): expected $k $want");
                    self::assertTrue(self::is($got, $want), "step $i ($step[call]): $k " . get_class($got) . " is not $want");
                } else {
                    self::assertSame($want, $got, "step $i ($step[call]) $k");
                }
            }
        }
        $exp = $scenario['expect'] ?? [];
        if (isset($exp['requests'])) {
            self::assertSame($exp['requests'], count($api->requests), 'requests');
        }
        if (isset($exp['auth_log'])) {
            self::assertSame($exp['auth_log'], array_column($api->authLog, 0), 'auth_log');
        }
        foreach ($exp['counts'] ?? [] as $c) {
            self::assertSame($c['count'], $api->count($c['method'], (string) self::fill($c['path'], $ctx)), "$c[method] $c[path]");
        }
    }

    /** @param array<string,mixed> $a */
    private static function call(Client $c, string $name, array $a): mixed
    {
        switch ($name) {
            case 'login':
                return $c->login();
            case 'account.get_me':
                return $c->account->getMe();
            case 'conversations.calls':
                return $c->conversations->calls();
            case 'groups.create_user_group':
                return $c->groups->createUserGroup($a['location_id'], $a['body']);
            case 'connectors.create_connector':
                return $c->connectors->createConnector($a['location_id'], $a['body'], (bool) ($a['wait'] ?? false));
            case 'accounts.add_team':
                $cn = $a['connector'];
                return $c->accounts->addTeam($a['company_id'], new TeamSpec(...$a['team']), new ConnectorSpec($cn['type'], $cn['config'], timeout: (float) ($cn['timeout'] ?? 600)));
        }
        throw new \InvalidArgumentException("unknown call $name");
    }
}
