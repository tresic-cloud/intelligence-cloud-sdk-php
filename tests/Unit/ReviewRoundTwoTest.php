<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Webhook\PdoDedupStore;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReviewRoundTwoTest extends TestCase
{
    /** @return array<string,array{0:callable}> */
    public static function badText(): array
    {
        $long = str_repeat('a', 201);
        return [
            'search term over 200' => [fn ($c) => $c->intelligence->searchCalls(text: $long)],
            'alert name over 200' => [fn ($c) => $c->intelligence->searchAlerts(alertName: $long)],
            'alert number over 200' => [fn ($c) => $c->intelligence->searchAlerts(numbers: [$long])],
            'alert number not a string' => [fn ($c) => $c->intelligence->searchAlerts(numbers: [5])],
            'alert id over 200' => [fn ($c) => $c->intelligence->getAlert($long)],
            'topic slug with a slash' => [fn ($c) => $c->intelligence->listTopicCalls('a/b')],
            'topic slug iterated' => [fn ($c) => iterator_to_array($c->intelligence->iterTopicCalls('..'))],
            'caller history number over 200' => [fn ($c) => $c->conversations->callerHistory($long)],
        ];
    }

    #[DataProvider('badText')]
    public function testFreeTextIsLimitedBeforeAnyRequest(callable $call): void
    {
        $api = new FakeApi();
        $c = $api->client('user');
        try {
            $call($c);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertSame([], $api->requests);
        }
    }

    public function testAWholeNumberFloatIsAnInteger(): void
    {
        $base = '{"version":"1.0","type":"end_of_call_summary","is_test":false,"location_id":"11111111-2222-4333-8444-555555555555","timestamp":"2026-11-02T16:46:12Z","call":{"id":"aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee","call_type":"inbound","duration_seconds":%s,"call_date":"2026-11-02"},"location":{}}';
        self::assertNotNull(Webhooks::parseAfterCallEvent(sprintf($base, '184.0')));
        foreach (['184.5', 'true', '"184"'] as $bad) {
            try {
                Webhooks::parseAfterCallEvent(sprintf($base, $bad));
                self::fail("accepted duration_seconds $bad");
            } catch (\IntelligenceCloud\Exception\IntelligenceCloudError) {
                self::assertTrue(true);
            }
        }
    }

    public function testRequestLogMasksSecretNamedFields(): void
    {
        $api = new FakeApi();
        $api->client();
        $api->client()->accounts->createCustomer(new \IntelligenceCloud\Accounts\CustomerSpec(
            companyName: 'Riverbend Auto Group',
            admin: new \IntelligenceCloud\Accounts\PersonSpec('pat.lee@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
            team: new \IntelligenceCloud\Accounts\TeamSpec('Riverbend - Main', '100 River Rd', 'Springfield', 'IL', 'US', '62701', 'service-providers'),
            connector: \IntelligenceCloud\Accounts\ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend1.example.com', 'test-key-123'),
            mfaOff: true,
        ));
        self::assertStringNotContainsString('test-key-123', print_r($api->requests, true));
        self::assertStringNotContainsString('test-key-123', print_r($api, true));
    }

    public function testPdoAddIgnoresADuplicateWithoutAnError(): void
    {
        if (!in_array('sqlite', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('pdo_sqlite is not available');
        }
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $store = new PdoDedupStore($pdo, 'ic_seen');
        $store->createTable();
        $store->add('k1');
        $store->add('k1');
        self::assertTrue($store->has('k1'));
        self::assertFalse($store->has('k2'));
        self::assertFalse($pdo->inTransaction()); // a failed insert inside the caller's transaction is not poisoned
    }
}
