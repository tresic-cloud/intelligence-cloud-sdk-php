<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\ExtensionMappingError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A value is a read-only property, an action is a method; the older zero-argument methods agree. */
final class AccessorsTest extends TestCase
{
    public function testFakeApiValuesAreProperties(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $api->client('admin')->accounts->addBaseUser($seeded->customer, new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $seeded->customer->teams[0], '2999');
        self::assertNotSame([], $api->writes);
        self::assertSame($api->writes(), $api->writes);
        self::assertSame($api->writesSince(0), $api->writes);
        self::assertSame($api->authLog(), $api->authLog);
        self::assertSame('login', $api->authLog[0][0]);
        self::assertTrue(isset($api->writes));
        self::assertFalse(isset($api->nothing));
        $this->expectException(\Error::class);
        $api->nothing;
    }

    public function testSeededCustomerValuesAreProperties(): void
    {
        $seeded = (new FakeApi())->seedCustomer();
        self::assertSame($seeded->customer->companyId, $seeded->companyId);
        self::assertSame($seeded->companyId(), $seeded->companyId);
        self::assertNotSame([], $seeded->baseUsers);
        self::assertNotSame([], $seeded->managers);
    }

    public function testTheCauseIsAProperty(): void
    {
        $api = new ApiError(500, 'x', 'boom');
        $e = new AccountError('connectors', null, $api);
        self::assertSame($api, $e->cause);
        self::assertSame($e->cause(), $e->cause);
        self::assertSame($e->getPrevious(), $e->cause);
        $m = new ExtensionMappingError('u1', $api);
        self::assertSame($api, $m->cause);
        self::assertSame($m->cause(), $m->cause);
    }

    public function testAfterCallEventValuesAreProperties(): void
    {
        $e = Webhooks::parseAfterCallEvent('{"version":"1.0","type":"end_of_call_summary","is_test":false,"location_id":"loc1","timestamp":"2026-11-02T16:46:12Z","call":{"id":"c1","call_type":"inbound","caller_number":"+15555550101","duration_seconds":284,"call_date":"2026-11-02"},"summary":{"text":"Car not ready.","sentiment":"negative"},"location":{}}');
        self::assertSame('inbound', $e->callType);
        self::assertSame('+15555550101', $e->callerNumber);
        self::assertNull($e->calleeNumber);
        self::assertSame(284, $e->durationSeconds);
        self::assertSame('Car not ready.', $e->summaryText);
        self::assertSame('negative', $e->sentiment);
        self::assertSame($e->callType(), $e->callType);
        self::assertTrue(isset($e->sentiment));
        self::assertFalse(isset($e->calleeNumber));
    }

    /** @return array<string,array{0:callable,1:list<string>}> */
    public static function messages(): array
    {
        return [
            'searchCalls phone and text' => [fn ($c) => $c->intelligence->searchCalls(phone: '2101', text: 'refund'), ['phone', 'text']],
            'calls number and search' => [fn ($c) => $c->conversations->calls(number: '2101', search: 'refund'), ['number', 'search']],
            'calls short search' => [fn ($c) => $c->conversations->calls(search: 'a'), ['search:']],
            'calls short number' => [fn ($c) => $c->conversations->calls(number: '1'), ['number:']],
            'getAlert id' => [fn ($c) => $c->intelligence->getAlert('nope'), ['alertId']],
            'hasOpenTasks false' => [fn ($c) => $c->intelligence->searchCalls(hasOpenTasks: false), ['hasOpenTasks']],
            'taskId with dueOn' => [fn ($c) => $c->intelligence->listTasks(taskId: 't1', dueOn: '2026-11-02'), ['taskId', 'dueOn']],
            'webhook url' => [fn ($c) => $c->intelligence->setAfterCallWebhook('00000000-0000-4000-8000-000000000001', 'http://x.example.com/a'), ['url:']],
        ];
    }

    /** @param list<string> $names */
    #[DataProvider('messages')]
    public function testMessagesNameTheParametersAsWritten(callable $call, array $names): void
    {
        $api = new FakeApi();
        try {
            $call($api->client('user'));
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            foreach ($names as $n) {
                self::assertStringContainsString($n, $e->getMessage());
            }
            self::assertStringNotContainsString('has_open_tasks', $e->getMessage());
            self::assertStringNotContainsString('task_id', $e->getMessage());
        }
    }
}
