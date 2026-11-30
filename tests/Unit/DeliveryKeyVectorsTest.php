<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Webhook\Deduplicator;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Cross-language test vectors. fixtures/events.json holds three events (an After Call event with
 * non-ASCII text, slashes, quotes, control characters and fields the schema does not define; the sample
 * After Call event; a First Alert event in its nested shape). fixtures/event_keys.json holds the keys the
 * Python SDK 0.3.0 computed for them with `delivery_key(raw_bytes)` and `upsert_key(raw_bytes)`. The PHP
 * keys must be the same text, byte for byte: the key is event type, location id, call id and the SHA-256
 * of the canonical JSON (sorted keys, no whitespace, characters not escaped).
 */
final class DeliveryKeyVectorsTest extends TestCase
{
    /** @return array<string,array{0:string}> */
    public static function vectors(): array
    {
        return ['non-ASCII After Call event' => ['a'], 'the sample After Call event' => ['b'], 'nested First Alert event' => ['c']];
    }

    #[DataProvider('vectors')]
    public function testTheKeyIsTheSameAsPythons(string $name): void
    {
        $events = json_decode((string) file_get_contents(__DIR__ . '/fixtures/events.json'), true, 512, JSON_THROW_ON_ERROR);
        $keys = json_decode((string) file_get_contents(__DIR__ . '/fixtures/event_keys.json'), true, 512, JSON_THROW_ON_ERROR);
        $raw = json_encode($events[$name], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        self::assertSame($keys[$name]['key'], Webhooks::deliveryKey($raw));
        self::assertSame($keys[$name]['key'], Webhooks::deliveryKey($events[$name]));
        self::assertSame($keys[$name]['key'], Webhooks::deliveryKey(json_encode($events[$name]))); // escaped unicode and slashes in the raw body
        self::assertSame($keys[$name]['upsert'], Deduplicator::upsertKey($raw));
    }
}
