<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Conversations\Conversations;
use IntelligenceCloud\Exception\InvalidRequestError;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\TestCase;

/** A failed transfer, or a body that cannot be sent, never leaves a key, password or token on the exception chain. */
final class TransportSecretsTest extends TestCase
{
    private const KEY = 'test-secret-connector-key';
    private const PASSWORD = 'test-secret-password';
    private const REFRESH = 'test-secret-refresh';
    private const ACCESS = 'test-secret-access';
    private const LOC = '00000000-0000-4000-8000-000000000001';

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

    /** @param \Closure(RequestInterface,int):\GuzzleHttp\Promise\PromiseInterface $h */
    private function client(\Closure $h): Client
    {
        $n = 0;
        $handler = static function (RequestInterface $r, array $o) use ($h, &$n) {
            return $h($r, $n++);
        };
        return new Client(email: 'a@example.com', password: self::PASSWORD, httpClient: new GuzzleClient(['handler' => HandlerStack::create($handler)]), sleeper: static function (): void {}, maxRetries: 1);
    }

    private static function login(int $expires = 899): \GuzzleHttp\Promise\PromiseInterface
    {
        return Create::promiseFor(new Response(200, [], json_encode(['access_token' => self::ACCESS, 'refresh_token' => self::REFRESH, 'token_type' => 'Bearer', 'expires_in' => $expires])));
    }

    /**
     * Everything an exception chain shows: messages, trace text, and every frame's arguments in full
     * (scalars and arrays; a request with its headers and body; other objects by class).
     */
    private static function everything(\Throwable $e): string
    {
        $out = '';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $out .= $x::class . $x->getMessage() . (string) $x . $x->getTraceAsString();
            foreach ($x->getTrace() as $frame) {
                $out .= self::render($frame['args'] ?? []);
            }
            if ($x instanceof \GuzzleHttp\Exception\RequestException) {
                $out .= self::render($x->getRequest());
            }
            try {
                $out .= serialize($x);
            } catch (\Throwable) {
            }
        }
        return $out;
    }

    private static function render(mixed $v): string
    {
        if (is_array($v)) {
            return '[' . implode(', ', array_map(fn ($k, $x) => $k . '=>' . self::render($x), array_keys($v), $v)) . ']';
        }
        if ($v instanceof RequestInterface) {
            return \GuzzleHttp\Psr7\Message::toString($v);
        }
        if ($v instanceof ConnectorSpec) {
            return print_r($v, true) . var_export($v, true) . json_encode($v);
        }
        if ($v instanceof \SensitiveParameterValue) {
            return 'SensitiveParameterValue' . var_export($v, true);
        }
        return is_object($v) ? get_class($v) : var_export($v, true);
    }

    private function assertClean(\Throwable $e, string $where): void
    {
        $text = self::everything($e);
        foreach ([self::KEY, self::PASSWORD, self::REFRESH, self::ACCESS] as $secret) {
            self::assertStringNotContainsString($secret, $text, "$where shows $secret");
        }
    }

    public function testNetworkFailureOnAConnectorWriteChainsNoGuzzleException(): void
    {
        $c = $this->client(fn (RequestInterface $r, int $n) => str_ends_with($r->getUri()->getPath(), '/auth/login')
            ? self::login() : Create::rejectionFor(new ConnectException('cURL error 7: refused for https://pbx.example.com/x?api_key=' . self::KEY, $r)));
        $cs = ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'd.example.com', self::KEY);
        try {
            $c->call('createConnector', ['locationId' => self::LOC], [], ['name' => 'n', 'type' => 'netsapiens', 'config' => $cs->config()]);
            self::fail('expected an error');
        } catch (\Throwable $e) {
            $this->assertClean($e, 'connector create');
            for ($x = $e->getPrevious(); $x !== null; $x = $x->getPrevious()) {
                self::assertNotInstanceOf(\GuzzleHttp\Exception\GuzzleException::class, $x);
            }
            self::assertSame(0, $e->status);
            self::assertStringContainsString('ConnectException', (string) $e->getPrevious()?->getMessage());
        }
        // the generated-style entry points keep the body out of their own frames too
        foreach ([fn () => $c->connectors->createConnector(self::LOC, ['config' => $cs->config()], false), fn () => $c->connectors->updateConnector(self::LOC, self::LOC, ['config' => $cs->config()]),
            fn () => $c->connectors->testConnector(self::LOC, ['config' => $cs->config()])] as $call) {
            try {
                $call();
                self::fail('expected an error');
            } catch (\Throwable $e) {
                $this->assertClean($e, 'connector method');
            }
        }
    }

    public function testNetworkFailureOnLoginKeepsThePasswordOutOfTheChain(): void
    {
        $c = $this->client(fn (RequestInterface $r) => Create::rejectionFor(new ConnectException('cURL error 28 for https://app.example.com/auth/login?x=' . self::PASSWORD, $r)));
        try {
            $c->call('getMe');
            self::fail('expected an error');
        } catch (\Throwable $e) {
            self::assertSame('login', $e->operationId);
            $this->assertClean($e, 'login');
        }
    }

    public function testNetworkFailureOnRefreshKeepsTheTokensOutOfTheChain(): void
    {
        // sign in with a token that is already due, so the next call renews it; the renewal and the sign-in after it fail
        $c = $this->client(function (RequestInterface $r, int $n) {
            if ($n === 0) {
                return self::login(0);
            }
            return Create::rejectionFor(new ConnectException('cURL error 7 for ' . $r->getUri(), $r));
        });
        try {
            $c->call('getMe');
            self::fail('expected an error');
        } catch (\Throwable $e) {
            $this->assertClean($e, 'refresh');
        }
    }

    public function testAnInvalidUtf8ConfigValueIsRefusedBeforeAnyWrite(): void
    {
        $bad = "test-secret-connector-key\xB1";
        try {
            new ConnectorSpec('examplepbx', ['host' => 'pbx.example.com', 'api_key' => $bad]);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertNull($e->getPrevious());
            self::assertStringNotContainsString('connector-key', $e->getMessage());
            $this->assertClean($e, 'constructor');
        }
        try {
            ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'd.example.com', $bad);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            $this->assertClean($e, 'factory');
        }
    }

    public function testSendRefusesABodyThatCannotBeEncodedWithoutChainingTheJsonError(): void
    {
        $c = $this->client(fn (RequestInterface $r) => self::login());
        try {
            $c->call('createConnector', ['locationId' => self::LOC], [], ['name' => 'n', 'type' => 'netsapiens', 'config' => ['api_key' => self::KEY . "\xB1"]]);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertNull($e->getPrevious());
            $this->assertClean($e, 'send');
        }
    }

    public function testMaskingHandlesNonAsciiDigits(): void
    {
        self::assertSame('***４５６７', Conversations::maskName('５５５１２３４５６７'));
        self::assertSame('***４５６７', Conversations::maskNumber('５５５１２３４５６７'));
        self::assertSame('Desk ***٦٧٨٩', Conversations::maskName('Desk ١٢٣٤٥٦٧٨٩'));
        self::assertSame('Suite １２００ Desk', Conversations::maskName('Suite １２００ Desk'));
        self::assertSame('***', Conversations::maskName("5551234567\xB1")); // invalid UTF-8 is not shown
    }
}
