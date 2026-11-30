<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Tests\Unit\Support\AccountsTestCase;

/** Connector secrets never show in debug output, JSON, strings, serialization, messages or traces. */
final class SecretsTest extends AccountsTestCase
{
    private const SECRETS = ['test-secret-aaa', 'test-secret-bbb', 'test-secret-ccc', 'test-secret-ddd', 'test-secret-eee', 'test-secret-fff', 'test-secret-ggg', 'test-key-123'];

    private string $ignoreArgs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ignoreArgs = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0'); // traces carry their arguments: that is what these tests inspect
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
    }

    private static function secretSpec(array $over = []): ConnectorSpec
    {
        return new ConnectorSpec('examplepbx', [
            'host' => 'pbx.example.com',
            'api_key' => 'test-secret-aaa',
            'Pwd' => 'test-secret-bbb',
            'nested' => ['deeper' => ['access_token' => 'test-secret-ccc']],
            'auth' => ['user' => 'u', 'note' => 'test-secret-ddd'],
            'list' => [['name' => 'a', 'Credential' => 'test-secret-eee'], ['passwd' => 'test-secret-fff']],
            'client_secret' => 'test-secret-ggg',
        ] + $over, name: 'Phones');
    }

    private function assertClean(string $text, string $where): void
    {
        foreach (self::SECRETS as $s) {
            self::assertStringNotContainsString($s, $text, "$where shows $s");
        }
    }

    public function testVarDump(): void
    {
        ob_start();
        var_dump(self::secretSpec());
        $out = (string) ob_get_clean();
        $this->assertClean($out, 'var_dump');
        self::assertStringContainsString('pbx.example.com', $out);
        self::assertStringContainsString('***', $out);
    }

    public function testPrintR(): void
    {
        $this->assertClean(print_r(self::secretSpec(), true), 'print_r');
    }

    public function testVarExport(): void
    {
        $out = var_export(self::secretSpec(), true);
        $this->assertClean($out, 'var_export');
        $this->assertClean(var_export(self::secretSpec(['x' => 'y']), true), 'var_export');
    }

    public function testJsonEncode(): void
    {
        $out = json_encode(self::secretSpec(), JSON_THROW_ON_ERROR);
        $this->assertClean($out, 'json_encode');
        $decoded = json_decode($out, true);
        self::assertSame('pbx.example.com', $decoded['config']['host']);
        self::assertSame('***', $decoded['config']['api_key']);
        self::assertSame('***', $decoded['config']['nested']['deeper']['access_token']);
        self::assertSame('***', $decoded['config']['auth']); // the whole "auth" setting is hidden
        self::assertSame('***', $decoded['config']['list'][0]['Credential']);
        self::assertSame('a', $decoded['config']['list'][0]['name']);
    }

    public function testStringCast(): void
    {
        $this->assertClean((string) self::secretSpec(), 'string cast');
        self::assertStringContainsString('pbx.example.com', (string) self::secretSpec());
        $this->assertClean((string) ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'd.example.com', 'test-key-123'), 'string cast');
    }

    public function testSerialization(): void
    {
        $this->assertClean(serialize(self::secretSpec()), 'serialize');
        try {
            unserialize(serialize(self::secretSpec()));
            self::fail('a spec must not be restorable from its serialized form');
        } catch (\LogicException $e) {
            $this->assertClean($e->getMessage() . $e->getTraceAsString(), 'unserialize error');
        }
    }

    public function testCustomerSpecContainingAConnector(): void
    {
        $cust = self::secretSpec();
        $outer = new \IntelligenceCloud\Accounts\CustomerSpec(companyName: 'x', admin: self::person(1), team: self::east(), connector: $cust);
        ob_start();
        var_dump($outer);
        $dump = (string) ob_get_clean();
        $this->assertClean($dump . print_r($outer, true) . var_export($outer, true) . json_encode($outer) . serialize($outer), 'CustomerSpec');
    }

    public function testRealConfigIsStillAvailableForSending(): void
    {
        $c = self::secretSpec()->config();
        self::assertSame('test-secret-aaa', $c['api_key']);
        self::assertSame('test-secret-ccc', $c['nested']['deeper']['access_token']);
        self::assertSame('test-secret-eee', $c['list'][0]['Credential']);
        self::assertSame('test-key-123', self::conn()->config()['api_key']);
    }

    public function testClonesShareTheConfig(): void
    {
        $a = self::secretSpec();
        $b = clone $a;
        self::assertSame($a->config(), $b->config());
        $this->assertClean(print_r($b, true), 'clone');
    }

    public function testConstructorAndFactoryParametersAreSensitive(): void
    {
        foreach ([[ConnectorSpec::class, '__construct', 'config'], [ConnectorSpec::class, 'netsapiens', 'apiKey']] as [$class, $method, $param]) {
            $p = array_values(array_filter((new \ReflectionMethod($class, $method))->getParameters(), fn ($x) => $x->getName() === $param))[0];
            self::assertNotEmpty($p->getAttributes(\SensitiveParameter::class), "$class::$method($param) is not #[SensitiveParameter]");
        }
    }

    public function testAnErrorInsideTheConstructorKeepsTheConfigOutOfTheTrace(): void
    {
        try {
            new ConnectorSpec('  ', ['api_key' => 'test-secret-aaa', 'nested' => ['x_token' => 'test-secret-ccc']]);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            $this->assertClean($this->everything($e) . print_r($e->getTrace()[0]['args'] ?? null, true) . var_export($e->getTrace()[0]['args'] ?? null, true), 'constructor error');
        }
    }

    /**
     * Everything an exception chain shows: messages, trace text and every frame's arguments (scalars and
     * arrays in full; objects by class, with our own value objects through print_r).
     */
    private function everything(\Throwable $e): string
    {
        $out = '';
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            $out .= $x->getMessage() . "\n" . $x->getTraceAsString() . "\n";
            foreach ($x->getTrace() as $frame) {
                $out .= ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '(' . self::render($frame['args'] ?? []) . ")\n";
            }
        }
        return $out;
    }

    private static function render(mixed $v): string
    {
        if (is_array($v)) {
            return '[' . implode(', ', array_map(fn ($k, $x) => $k . '=>' . self::render($x), array_keys($v), $v)) . ']';
        }
        if ($v instanceof ConnectorSpec || $v instanceof \IntelligenceCloud\Accounts\CustomerSpec) {
            return print_r($v, true) . var_export($v, true);
        }
        if ($v instanceof \Psr\Http\Message\RequestInterface) {
            return 'Request(' . $v->getMethod() . ' ' . $v->getUri() . ')';
        }
        return is_object($v) ? get_class($v) : var_export($v, true);
    }

    public function testErrorFromAnUnlistedTypeShowsNoSecret(): void
    {
        // a strict fake refuses the type on the server side (422): the stop carries no secret
        $this->api = new \IntelligenceCloud\Tests\Unit\Support\FakeServer(strict: true);
        $this->client = $this->faked($this->api);
        try {
            $this->client->accounts->createCustomer(self::specFor(self::secretSpec()));
            self::fail('expected AccountError');
        } catch (\IntelligenceCloud\Exception\AccountError $e) {
            $this->assertClean($this->everything($e), 'unknown connector type');
        }
    }

    /** The customer spec used with the secret-bearing connector (a type the fake accepts). */
    private static function specFor(ConnectorSpec $c): \IntelligenceCloud\Accounts\CustomerSpec
    {
        return AccountsTestCase::spec(['connector' => new ConnectorSpec('nosuchpbx', $c->config())]);
    }

    public function testNoWriteOfACreateRunLeaksTheKeyWhenItFails(): void
    {
        $secretSpec = new ConnectorSpec('examplepbx', ['host' => 'pbx.example.com', 'domain' => 'rb.example', 'api_key' => 'test-secret-aaa', 'auth' => ['token' => 'test-secret-ccc']]);
        $total = (function () use ($secretSpec): int {
            $this->setUp();
            $this->client->accounts->createCustomer(AccountsTestCase::spec(['connector' => $secretSpec]));
            return count($this->api->writes());
        })();
        self::assertGreaterThan(5, $total);
        $sawConnectorWrite = false;
        for ($k = 0; $k < $total; $k++) {
            $this->setUp();
            $this->api->armFailure($k);
            $failure = null;
            try {
                $this->client->accounts->createCustomer(AccountsTestCase::spec(['connector' => $secretSpec]));
            } catch (\Throwable $e) {
                $failure = $e;
            }
            self::assertNotNull($failure, "write $k: expected a failure");
            $this->assertClean($this->everything($failure), "failure at write $k");
            $sawConnectorWrite = $sawConnectorWrite || $this->api->count('POST', '/locations/[^/]+/connectors') > 0;
        }
        self::assertTrue($sawConnectorWrite);
    }

    public function testANetworkFailureOnTheConnectorWriteLeaksNoKey(): void
    {
        $secretSpec = new ConnectorSpec('examplepbx', ['host' => 'pbx.example.com', 'domain' => 'rb.example', 'api_key' => 'test-secret-aaa', 'auth' => ['token' => 'test-secret-ccc']]);
        $this->api->failNetwork('#^POST /locations/[^/]+/connectors$#');
        $err = $this->accountError(fn () => $this->client->accounts->createCustomer(AccountsTestCase::spec(['connector' => $secretSpec])));
        self::assertInstanceOf(ApiError::class, $err->cause());
        self::assertSame(0, $err->cause()->status);
        self::assertContains($err->cause()->errorCode, ['network_error', 'timeout']);
        $this->assertClean($this->everything($err), 'network failure');
        // the secret did travel: the failure above is after the request was built
        self::assertSame('connectors', $err->step);
    }

    public function testServerSideConnectorFailureKeepsTheKeyOutOfTheErrorChain(): void
    {
        $this->api->connectorOutcome = 'error';
        $err = $this->accountError(fn () => $this->client->accounts->createCustomer(AccountsTestCase::spec(['connector' => self::conn()])));
        $this->assertClean($this->everything($err) . print_r($err->result, true), 'connector error');
    }
}
