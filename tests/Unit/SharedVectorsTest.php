<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use IntelligenceCloud\Exception\IntelligenceCloudError;
use IntelligenceCloud\Internal\CanonicalJson;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Webhook\AfterCallEvent;
use IntelligenceCloud\Webhook\UnknownEvent;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The vector files the Python SDK and this SDK share (tests/Unit/fixtures/*_vectors.json, copied unchanged).
 * Every entry of every file is asserted, one data-set per entry.
 */
final class SharedVectorsTest extends TestCase
{
    /** @return list<array<string,mixed>> */
    private static function load(string $file): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/' . $file . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    private static function sets(string $file, string $label): array
    {
        $out = [];
        foreach (self::load($file) as $i => $v) {
            $out[$i . ' ' . ($v[$label] === '' ? '(empty)' : $v[$label])] = [$v];
        }
        return $out;
    }

    public static function deliveryKeys(): array { return self::sets('delivery_key_vectors', 'name'); }
    public static function canonical(): array { return self::sets('canonical_vectors', 'name'); }
    public static function retryAfter(): array { return self::sets('retry_after_vectors', 'header'); }
    public static function afterCall(): array { return self::sets('after_call_parse_vectors', 'name'); }
    public static function strictness(): array { return self::sets('fake_strictness_vectors', 'name'); }
    public static function lines(): array { return self::sets('line_vectors', 'value'); }

    /** @param array<string,mixed> $v */
    #[DataProvider('lines')]
    public function testLine(array $v): void
    {
        $m = new \ReflectionMethod(\IntelligenceCloud\Accounts\Accounts::class, 'line');
        if ($v['accepted']) {
            self::assertSame($v['value'], $m->invoke(null, $v['value']));
            return;
        }
        $this->expectException(\IntelligenceCloud\Exception\InvalidRequestError::class);
        $m->invoke(null, $v['value']);
    }

    public static function paths(): array
    {
        $out = [];
        foreach (self::load('path_argument_vectors') as $i => $v) {
            $out[$i . ' ' . json_encode($v['value'])] = [$v];
        }
        return $out;
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('paths')]
    public function testPathArgument(array $v): void
    {
        self::assertSame($v['accepted'], \IntelligenceCloud\Internal\Ids::isPathSafe($v['value']));
        if ($v['accepted']) {
            self::assertSame($v['value'], \IntelligenceCloud\Internal\Ids::requirePath($v['value'], 'x'));
        } else {
            $this->expectException(\IntelligenceCloud\Exception\InvalidRequestError::class);
            \IntelligenceCloud\Internal\Ids::requirePath($v['value'], 'x');
        }
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('deliveryKeys')]
    public function testDeliveryKey(array $v): void
    {
        if ($v['error']) {
            $this->expectException(IntelligenceCloudError::class);
            Webhooks::deliveryKey($v['raw']);
            return;
        }
        self::assertSame($v['key'], Webhooks::deliveryKey($v['raw']));
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('canonical')]
    public function testCanonicalJson(array $v): void
    {
        if ($v['error']) {
            $this->expectException(IntelligenceCloudError::class);
            Webhooks::canonicalJson($v['value_json']);
            return;
        }
        self::assertSame($v['canonical'], Webhooks::canonicalJson($v['value_json']));
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('retryAfter')]
    public function testRetryAfter(array $v): void
    {
        $m = new \ReflectionMethod(\IntelligenceCloud\Client::class, 'retryAfterSeconds');
        // a stub, because the PSR-7 message class trims the whitespace around a header value before the SDK sees it
        $res = $this->createStub(\Psr\Http\Message\ResponseInterface::class);
        $res->method('getHeaderLine')->willReturn($v['header']);
        $got = $m->invoke(null, $res);
        if ($v['seconds'] === null) {
            self::assertNull($got);
        } else {
            self::assertEqualsWithDelta($v['seconds'], $got, 1e-9);
        }
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('afterCall')]
    public function testAfterCallParse(array $v): void
    {
        if ($v['result'] === 'refused') {
            try {
                Webhooks::parseAfterCallEvent($v['raw']);
                self::fail('expected a refusal: ' . $v['reason']);
            } catch (IntelligenceCloudError) {
                self::assertTrue(true);
            }
            return;
        }
        $ev = Webhooks::parseAfterCallEvent($v['raw']);
        self::assertInstanceOf($v['result'] === 'ok' ? AfterCallEvent::class : UnknownEvent::class, $ev, $v['reason']);
    }

    /** @param array<string,mixed> $v */
    #[DataProvider('strictness')]
    public function testFakeStrictness(array $v): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $loc = $seeded->customer->teams[0]->locationId;
        $path = str_replace('{location_id}', $loc, $v['path']);
        $opts = ['http_errors' => false];
        if ($v['query'] !== null) {
            $opts['query'] = $v['query'];
        }
        if ($v['body'] !== null) {
            $opts['json'] = $v['body'];
        }
        $http = new GuzzleClient(['base_uri' => 'https://app.intelligence.cloud/api/v1', 'handler' => HandlerStack::create($api->httpHandler())]);
        $login = json_decode((string) $http->post('/auth/login', ['json' => ['email' => 'admin.1@example.com', 'password' => 'fake-password'], 'http_errors' => false])->getBody(), true);
        $opts['headers'] = ['Authorization' => 'Bearer ' . $login['access_token']];
        $r = $http->request($v["method"], "/api/v1" . $path, $opts);
        self::assertSame($v['status'], $r->getStatusCode());
    }
}
