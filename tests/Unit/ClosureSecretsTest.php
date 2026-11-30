<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Auth\Tokens;
use IntelligenceCloud\Client;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A closure that captures a body, a password, a token or a webhook address shows it in a trace (its
 * static variables). This walks every frame's arguments, and every Closure found, through
 * ReflectionFunction::getStaticVariables, for each secret-carrying call, under an injected read timeout
 * and under a deadline that has run out.
 */
final class ClosureSecretsTest extends TestCase
{
    private const SECRET = 'test-secret-value-zzz';
    private const ID = '00000000-0000-4000-8000-000000000001';

    private string $ignoreArgs;

    protected function setUp(): void
    {
        $this->ignoreArgs = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
    }

    /** Everything an exception chain shows, with closures opened up. */
    private static function everything(\Throwable $e): string
    {
        $out = '';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $out .= $x::class . $x->getMessage() . (string) $x . $x->getTraceAsString();
            foreach ($x->getTrace() as $frame) {
                // only the SDK's own frames: the test's closures are the test's, not the SDK's
                $class = $frame['class'] ?? '';
                if (str_starts_with($class, 'IntelligenceCloud\\') && !str_starts_with($class, 'IntelligenceCloud\\Tests\\')) {
                    $out .= self::walk($frame['args'] ?? [], 0);
                }
            }
        }
        return $out;
    }

    private static function walk(mixed $v, int $depth): string
    {
        if ($depth > 8) {
            return '';
        }
        if (is_array($v)) {
            return '[' . implode(',', array_map(fn ($k, $x) => $k . '=>' . self::walk($x, $depth + 1), array_keys($v), $v)) . ']';
        }
        if ($v instanceof \SensitiveParameterValue) {
            return 'SensitiveParameterValue';
        }
        if ($v instanceof \Closure) {
            $f = new \ReflectionFunction($v);
            $out = 'Closure(' . self::walk($f->getStaticVariables(), $depth + 1) . ')';
            $this_ = $f->getClosureThis();
            return $out . ($this_ !== null ? '@' . get_class($this_) : '');
        }
        if ($v instanceof \JsonSerializable || $v instanceof \Stringable) {
            return print_r($v, true) . var_export($v, true);
        }
        return is_object($v) ? get_class($v) : var_export($v, true);
    }

    /** @return Client a client for the fake with a password and tokens that are secrets */
    private function client(FakeApi $api, array $opts = []): Client
    {
        $store = new InMemoryTokenStore();
        $store->set(new Tokens('test-secret-access', 'test-secret-refresh', 0)); // expired: the next call renews
        return new Client(...($opts + [
            'email' => 'user@example.com',
            'password' => self::SECRET . '-password',
            'tokenStore' => $store,
            'httpClient' => new GuzzleClient(['handler' => HandlerStack::create($api->httpHandler())]),
            'sleeper' => static function (float $s): void {
            },
            'maxRetries' => 0,
        ]));
    }

    /** @return array<string,array{0:\Closure(Client):mixed}> */
    public static function calls(): array
    {
        $s = self::SECRET;
        $url = "https://hooks.example.com/ic/$s";
        return [
            'login' => [fn (Client $c) => $c->login()],
            'createConnector' => [fn (Client $c) => $c->connectors->createConnector(self::ID, ['name' => 'n', 'type' => 'netsapiens', 'config' => ['api_key' => $s]], false)],
            'updateConnector' => [fn (Client $c) => $c->connectors->updateConnector(self::ID, self::ID, ['config' => ['api_key' => $s]])],
            'testConnector' => [fn (Client $c) => $c->connectors->testConnector(self::ID, ['type' => 'netsapiens', 'config' => ['api_key' => $s]])],
            'saveResellerSmtpSettings' => [fn (Client $c) => $c->resellers->saveResellerSmtpSettings(self::ID, ['smtp_password' => $s])],
            'connectIdentityProvider' => [fn (Client $c) => $c->sso->connectIdentityProvider(self::ID, ['client_secret' => $s])],
            'setAfterCallWebhook' => [fn (Client $c) => $c->intelligence->setAfterCallWebhook(self::ID, $url)],
            'setFirstAlertWebhook' => [fn (Client $c) => $c->intelligence->setFirstAlertWebhook(self::ID, $url)],
            'saveFirstAlertConfig' => [fn (Client $c) => $c->firstAlert->saveFirstAlertConfig(self::ID, ['webhook_url' => $url, 'connector_mappings' => []])],
        ];
    }

    private function assertClean(\Closure $call, FakeApi $api, array $opts): void
    {
        $failure = null;
        try {
            $call($this->client($api, $opts));
        } catch (\Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure, 'the call must fail');
        $text = self::everything($failure);
        foreach ([self::SECRET, 'test-secret-access', 'test-secret-refresh'] as $secret) {
            self::assertStringNotContainsString($secret, $text, "the trace shows $secret");
        }
    }

    #[DataProvider('calls')]
    public function testAReadTimeoutKeepsSecretsOutOfTheTraceAndItsClosures(\Closure $call): void
    {
        $api = new FakeApi();
        // every transfer times out, so the renewal, the sign-in and the call itself all fail
        foreach (['/auth/refresh', '/auth/login', '.*'] as $path) {
            $api->failNext(network: 'read_timeout', path: $path);
        }
        $this->assertClean($call, $api, []);
    }

    #[DataProvider('calls')]
    public function testAnExpiredDeadlineKeepsSecretsOutOfTheTraceAndItsClosures(\Closure $call): void
    {
        $api = new FakeApi();
        $this->assertClean($call, $api, ['deadline' => 0.004]); // under 5 ms: stops before sending
        self::assertSame([], $api->requests);
    }

    public function testTheWalkerSeesAClosureCapturedVariable(): void
    {
        // the walker itself: a captured secret shows, a wrapped one does not
        $plain = static function () use (&$unused): void {
        };
        $secret = 'visible-secret';
        $leaky = function () use ($secret) {
        };
        $wrapped = new \SensitiveParameterValue('hidden-secret');
        $safe = function () use ($wrapped) {
        };
        self::assertStringContainsString('visible-secret', self::walk([$leaky], 0));
        self::assertStringNotContainsString('hidden-secret', self::walk([$safe], 0));
        self::assertNotNull($plain);
    }
}
