<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Accounts\Secrets;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Internal\Dates;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FinalCheckTest extends TestCase
{
    private const SAMPLE = '{"version":"1.0","type":"end_of_call_summary","is_test":false,"location_id":"%s","timestamp":"2026-11-02T16:46:12Z","call":{"id":"%s","call_type":"inbound","duration_seconds":5,"call_date":"2026-11-02"},"location":{}}';

    private static function nested(int $levels): string
    {
        return '{"type":"other","x":' . str_repeat('[', $levels - 2) . '1' . str_repeat(']', $levels - 2) . '}';
    }

    public function testNestingOf64LevelsIsAcceptedAnd65Refused(): void
    {
        self::assertNotNull(Webhooks::parseAfterCallEvent(self::nested(64)));
        $this->expectException(WebhookPayloadError::class);
        Webhooks::parseAfterCallEvent(self::nested(65));
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function badIds(): array
    {
        $ok = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
        return [
            'call id with a dot' => [$ok, 'a.b'], 'call id with a space' => [$ok, ' a'], 'call id with a newline' => [$ok, "a\n"],
            'call id too long' => [$ok, str_repeat('a', 129)], 'location id with a slash' => ['a/b', $ok], 'location id padded' => [' ' . $ok, $ok],
        ];
    }

    #[DataProvider('badIds')]
    public function testAfterCallIdsMustBePlain(string $loc, string $call): void
    {
        $this->expectException(WebhookPayloadError::class);
        Webhooks::parseAfterCallEvent(sprintf(self::SAMPLE, $loc, $call));
    }

    public function testFirstAlertIdIsNotTrimmed(): void
    {
        foreach ([' a1', "a1\n", 'a.1'] as $id) {
            try {
                Webhooks::parseFirstAlertEvent(json_encode(['alert_id' => $id]));
                self::fail("accepted [$id]");
            } catch (WebhookPayloadError) {
                self::assertTrue(true);
            }
        }
        self::assertSame('a1', Webhooks::parseFirstAlertEvent('{"alert_id":"a1"}')->alertId);
    }

    public function testAnUnknownEventWithoutATypeIsKeyedUnknown(): void
    {
        self::assertStringStartsWith('unknown:', Webhooks::deliveryKey('{"a":1}'));
        self::assertStringStartsWith('unknown:', Webhooks::deliveryKey('{"type":5}'));
        self::assertStringStartsWith('other:', Webhooks::deliveryKey('{"type":"other"}'));
    }

    /** @return array<string,array{0:string}> */
    public static function whitespace(): array
    {
        return ['leading space' => [' a'], 'trailing newline' => ["a\n"], 'tab' => ["\ta"]];
    }

    #[DataProvider('whitespace')]
    public function testSurroundingWhitespaceIsRefusedNotTrimmed(string $id): void
    {
        $api = new FakeApi();
        $c = $api->client('user');
        foreach ([fn () => $c->intelligence->getCall($id), fn () => $c->conversations->reference($id), fn () => $c->conversations->brief($id)] as $f) {
            try {
                $f();
                self::fail('accepted');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertSame([], $api->requests);
    }

    public function testIdsThatAreWhatPhpMakesOfABoolOrAFloatAreRefused(): void
    {
        foreach (['1', '1.5', '-2.25', ''] as $id) {
            self::assertFalse(Ids::isPathSafe($id), $id);
        }
        self::assertTrue(Ids::isPathSafe('123'));
        self::assertTrue(Ids::isPathSafe('0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02'));
    }

    public function testDateTimeNeedsCapitalTAndZ(): void
    {
        self::assertNull(Dates::parseTimestamp('2026-11-01t10:00:00Z'));
        self::assertNull(Dates::parseTimestamp('2026-11-01T10:00:00z'));
        self::assertNull(Dates::parseTimestamp("2026-11-01T10:00:00Z\n"));
        self::assertNotNull(Dates::parseTimestamp('2026-11-01T10:00:00Z'));
    }

    public function testUuidCheckRefusesATrailingNewline(): void
    {
        self::assertFalse(Ids::isUuid("0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02\n"));
    }

    public function testWebhookAddressesAreMaskedInTheRequestLog(): void
    {
        $api = new FakeApi();
        $tree = Secrets::mask(['url' => 'https://hooks.example.com/ic/after-call/tok123?x=1', 'webhook_url' => 'https://hooks.example.com:8443/a', 'api_url' => 'https://pbx.example.com', 'name' => 'x', 'nested' => [['callback_url' => 'https://h.example.com/p/q']]]);
        self::assertSame('https://hooks.example.com/***', $tree['url']);
        self::assertSame('https://hooks.example.com:8443/***', $tree['webhook_url']);
        self::assertSame('https://pbx.example.com', $tree['api_url']);
        self::assertSame('https://h.example.com/***', $tree['nested'][0]['callback_url']);
        $api->client();
        self::assertSame('***', Secrets::mask(['url' => 'not a url'])['url']);
    }

    public function testANonStrictCallerHasItsNumbersAndBooleansCoercedAndTheDamagingOnesRefused(): void
    {
        // eval'd code declares no strict_types, like a caller file without the declaration
        $call = eval('return fn ($c, $id) => $c->intelligence->getCall($id);');
        $api = new FakeApi();
        $c = $api->client('user');
        try {
            $call($c, 123); // PHP turns 123 into "123": sent
        } catch (\IntelligenceCloud\Exception\ApiError) {
            // the fake has no such call: a 404 is fine, the point is that it was sent
        }
        self::assertSame('/calls/123', $api->requests[count($api->requests) - 1]->path);
        $before = count($api->requests);
        foreach ([true, 1.5] as $bad) {
            try {
                $call($c, $bad);
                self::fail('accepted');
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertCount($before, $api->requests);
    }
}
