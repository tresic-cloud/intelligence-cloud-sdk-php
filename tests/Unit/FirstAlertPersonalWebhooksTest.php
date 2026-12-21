<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Api\FirstAlertApi;
use IntelligenceCloud\Exception\ApiKeyNotAllowedError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Internal\CanonicalJson;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use IntelligenceCloud\Webhook\AfterCallEvent;
use IntelligenceCloud\Webhook\EventRecipient;
use IntelligenceCloud\Webhook\FirstAlertEvent;
use IntelligenceCloud\Webhook\FirstAlertRule;
use IntelligenceCloud\Webhook\Webhooks;

/**
 * First Alert on the webhook model (IDB-3509; platform IDB-3067, design Appendix B): the fired rules,
 * the restricted body and the recipient in First Alert and After Call events, the personal webhook
 * routes, 422 WEBHOOK_OWNER_NOT_ELIGIBLE, and the deprecation of the First Alert configuration's
 * webhook methods.
 */
final class FirstAlertPersonalWebhooksTest extends TestCase
{
    private const LOC = '0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02';
    private const USER = '0193b6c2-8b2f-7a51-b0e4-1c8f3d5e7a03';
    private const HOOK = '0193f1c2-0a1b-7c2d-8e3f-4a5b6c7d8e90';
    private const ALERT = '0195a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';
    private const CALL = '0195a1b2-0000-7e5f-8a9b-0c1d2e3f4a5c';
    private const COMPANY = '41aa0000-0000-7000-8000-000000000001';
    private const CONNECTOR = 'c09d0000-0000-7000-8000-000000000002';
    private const RULE_1 = '0195a1b2-1111-7e5f-8a9b-0c1d2e3f4a5d';
    private const RULE_2 = '0195a1b2-2222-7e5f-8a9b-0c1d2e3f4a5e';
    private const URL = 'https://hooks.example.com/me/abc';
    private const VALUE = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** Design Appendix B: a First Alert event sent to a personal webhook (ids made concrete). */
    private static function personal(): array
    {
        return [
            'version' => '1.0',
            'type' => 'first_alert_triggered',
            'is_test' => false,
            'timestamp' => '2026-12-18T09:00:00Z',
            'recipient' => ['user_id' => self::USER],
            'location' => ['id' => self::LOC, 'company_id' => self::COMPANY, 'connector_id' => self::CONNECTOR],
            'alert' => [
                'id' => self::ALERT,
                'status' => 'open',
                'created_at' => '2026-12-18T09:00:00Z',
                'link' => 'https://app.partner.example.com/first-alert-copilot/alerts/' . self::ALERT,
                'rule_name' => 'Unhappy customer',
                'rules' => [
                    ['id' => self::RULE_1, 'name' => 'Unhappy customer', 'priority' => 'high', 'matched' => ['Sentiment < -40', 'Keyword = "cancel"']],
                    ['id' => self::RULE_2, 'name' => 'Cancellation', 'priority' => 'medium', 'matched' => ['Keyword = "cancel"']],
                ],
            ],
            'call' => [
                'id' => self::CALL,
                'caller_name' => 'Jane Doe',
                'caller_number' => '+15551234567',
                'callee_name' => 'Front desk',
                'callee_number' => '201',
                'direction' => 'inbound',
                'duration_seconds' => 312,
                'started_at' => '2026-12-18T08:52:10Z',
            ],
            'sentiment' => ['label' => 'negative', 'score' => -55],
            'summary' => ['subject' => 'Billing complaint', 'text' => 'The caller asked to cancel.'],
            'keywords' => ['cancel', 'refund'],
            'topics' => ['Billing'],
        ];
    }

    /** Design Appendix B: the same event for a company whose email content policy is restricted. */
    private static function restricted(): array
    {
        return [
            'version' => '1.0',
            'type' => 'first_alert_triggered',
            'is_test' => false,
            'content' => 'restricted',
            'timestamp' => '2026-12-18T09:00:00Z',
            'recipient' => ['user_id' => self::USER],
            'location' => ['id' => self::LOC, 'company_id' => self::COMPANY, 'connector_id' => self::CONNECTOR],
            'alert' => [
                'id' => self::ALERT,
                'status' => 'open',
                'created_at' => '2026-12-18T09:00:00Z',
                'link' => 'https://app.partner.example.com/first-alert-copilot/alerts/' . self::ALERT,
                'rule_name' => 'Unhappy customer',
                'rules' => [['id' => self::RULE_1, 'name' => 'Unhappy customer', 'priority' => 'high']],
            ],
            'call' => ['id' => self::CALL, 'direction' => 'inbound', 'duration_seconds' => 312, 'started_at' => '2026-12-18T08:52:10Z'],
        ];
    }

    /** The shape the parser read before First Alert moved onto the webhook model. */
    private const OLD = ['alert_id' => self::ALERT, 'rule_name' => 'Customer Threat', 'location_id' => self::LOC, 'call_id' => self::CALL, 'timestamp' => '2026-11-02T16:46:12Z'];

    private static function afterCall(): array
    {
        return [
            'version' => '1.0',
            'type' => 'end_of_call_summary',
            'is_test' => false,
            'location_id' => self::LOC,
            'timestamp' => '2026-11-02T16:46:12Z',
            'call' => ['id' => self::CALL, 'caller_name' => 'Morgan Diaz', 'caller_number' => '+15555550142', 'call_type' => 'inbound', 'duration_seconds' => 284, 'call_date' => '2026-11-02'],
            'summary' => ['text' => 'Car not ready.', 'sentiment' => 'negative'],
            'location' => ['id' => self::LOC, 'company_id' => self::COMPANY, 'connector_id' => self::CONNECTOR],
        ];
    }

    private static function sha(array $body): string
    {
        return hash('sha256', CanonicalJson::serialize(CanonicalJson::fromArray($body)));
    }

    // ------------------------------------------------------------------ First Alert events

    public function testThePersonalBodyKeepsWhatWasReadAndAddsRulesRecipientAndContent(): void
    {
        $ev = Webhooks::parseFirstAlertEvent(json_encode(self::personal(), JSON_THROW_ON_ERROR));
        self::assertSame([self::ALERT, 'Unhappy customer', self::LOC, self::CALL], [$ev->alertId, $ev->rule, $ev->locationId, $ev->callId]);
        self::assertSame('2026-12-18T09:00:00+00:00', $ev->timestamp?->format(DATE_ATOM));
        self::assertFalse($ev->isTest);
        self::assertSame(self::personal(), $ev->raw);
        self::assertEquals([
            new FirstAlertRule(self::RULE_1, 'Unhappy customer', 'high', ['Sentiment < -40', 'Keyword = "cancel"']),
            new FirstAlertRule(self::RULE_2, 'Cancellation', 'medium', ['Keyword = "cancel"']),
        ], $ev->rules);
        self::assertEquals(new EventRecipient(self::USER), $ev->recipient);
        self::assertSame(FirstAlertEvent::CONTENT_FULL, $ev->content);
        self::assertFalse($ev->isRestricted());
        self::assertSame("FirstAlertEvent(alertId='" . self::ALERT . "', timestamp='2026-12-18T09:00:00+00:00')", (string) $ev);
        self::assertSame(['alertId', 'timestamp'], array_keys($ev->__debugInfo()));
    }

    public function testTheRestrictedBody(): void
    {
        $ev = Webhooks::parseFirstAlertEvent(json_encode(self::restricted(), JSON_THROW_ON_ERROR));
        self::assertSame('restricted', $ev->content);
        self::assertTrue($ev->isRestricted());
        self::assertSame([self::ALERT, 'Unhappy customer', self::CALL], [$ev->alertId, $ev->rule, $ev->callId]);
        self::assertEquals([new FirstAlertRule(self::RULE_1, 'Unhappy customer', 'high', [])], $ev->rules);
        self::assertSame(self::USER, $ev->recipient?->userId);
    }

    public function testALocationBodyHasNoRecipient(): void
    {
        $body = self::personal();
        unset($body['recipient']);
        $ev = Webhooks::parseFirstAlertEvent($body);
        self::assertNull($ev->recipient);
        self::assertSame('full', $ev->content);
        self::assertCount(2, $ev->rules);
        self::assertSame(self::LOC, $ev->locationId);
    }

    public function testTheOldShapeParsesAsBeforeWithTheSameKeys(): void
    {
        $ev = Webhooks::parseFirstAlertEvent(json_encode(self::OLD, JSON_THROW_ON_ERROR));
        self::assertSame([self::ALERT, 'Customer Threat', self::LOC, self::CALL], [$ev->alertId, $ev->rule, $ev->locationId, $ev->callId]);
        self::assertSame('2026-11-02T16:46:12+00:00', $ev->timestamp?->format(DATE_ATOM));
        self::assertSame([], $ev->rules);
        self::assertNull($ev->recipient);
        self::assertSame('full', $ev->content);
        self::assertSame(self::OLD, $ev->raw);
        self::assertSame('first_alert:' . self::ALERT . ':' . self::sha(self::OLD), Webhooks::deliveryKey($ev));
        self::assertSame(self::ALERT, Webhooks::upsertKey(json_encode(self::OLD, JSON_THROW_ON_ERROR)));
        // the constructor takes what it took; the new values default
        $made = new FirstAlertEvent(self::ALERT);
        self::assertSame([[], null, 'full'], [$made->rules, $made->recipient, $made->content]);
    }

    public function testRuleEntriesThatAreNotObjectsAreSkippedAndWrongTypesReadAsNull(): void
    {
        $body = self::personal();
        $body['alert']['rules'] = ['not an object', null, ['id' => 7, 'name' => '', 'priority' => null, 'matched' => ['ok', 3, null]], ['name' => 'Only a name'], [1, 2]];
        self::assertEquals([
            new FirstAlertRule(null, null, null, ['ok']),
            new FirstAlertRule(null, 'Only a name', null, []),
        ], Webhooks::parseFirstAlertEvent($body)->rules);
        $body['alert']['rules'] = ['not' => 'a list'];
        self::assertSame([], Webhooks::parseFirstAlertEvent($body)->rules);
    }

    public function testOddRecipientAndContentValues(): void
    {
        foreach ([[], ['user_id' => 5], ['user_id' => 'a/b'], 'u', null] as $recipient) {
            self::assertNull(Webhooks::parseFirstAlertEvent(['recipient' => $recipient] + self::personal())->recipient);
        }
        foreach ([[null, 'full'], [3, 'full'], ['', 'full'], ['full', 'full'], ['restricted', 'restricted'], ['summary_only', 'summary_only']] as [$content, $expected]) {
            $ev = Webhooks::parseFirstAlertEvent(['content' => $content] + self::personal());
            self::assertSame($expected, $ev->content);
            self::assertSame($expected === 'restricted', $ev->isRestricted());
        }
    }

    // ------------------------------------------------------------------ After Call events

    public function testAPersonalAfterCallEventCarriesItsRecipient(): void
    {
        $ev = Webhooks::parseAfterCallEvent(json_encode(self::afterCall() + ['recipient' => ['user_id' => self::USER]], JSON_THROW_ON_ERROR));
        self::assertInstanceOf(AfterCallEvent::class, $ev);
        self::assertEquals(new EventRecipient(self::USER), $ev->recipient);
        self::assertSame('full', $ev->content);
        self::assertFalse($ev->isRestricted());
        self::assertSame(['user_id' => self::USER], $ev->raw['recipient']);
    }

    public function testARestrictedAfterCallEvent(): void
    {
        $body = self::afterCall();
        unset($body['summary'], $body['call']['caller_name'], $body['call']['caller_number']);
        $ev = Webhooks::parseAfterCallEvent($body + ['content' => 'restricted', 'recipient' => ['user_id' => self::USER]]);
        self::assertInstanceOf(AfterCallEvent::class, $ev);
        self::assertSame('restricted', $ev->content);
        self::assertTrue($ev->isRestricted());
        self::assertNull($ev->summary);
        self::assertNull($ev->callerNumber);
    }

    public function testALocationAfterCallEventAndItsKeyAreUnchanged(): void
    {
        $ev = Webhooks::parseAfterCallEvent(self::afterCall());
        self::assertInstanceOf(AfterCallEvent::class, $ev);
        self::assertSame(self::afterCall(), $ev->raw);
        self::assertNull($ev->recipient);
        self::assertSame('full', $ev->content);
        self::assertSame('end_of_call_summary:' . self::LOC . ':' . self::CALL . ':' . self::sha(self::afterCall()), Webhooks::deliveryKey($ev));
    }

    // ------------------------------------------------------------------ personal webhook routes

    /** @return array<string,mixed> */
    private static function userHook(array $extra = []): array
    {
        return $extra + [
            'id' => self::HOOK,
            'owner' => ['type' => 'user', 'user_id' => self::USER],
            'url' => self::URL,
            'events' => ['first_alert_triggered'],
            'enabled' => true,
            'receiver_drops_duplicates' => false,
            'signing_secret_last4' => 'LaSw',
            'created_at' => '2026-12-21T09:00:00Z',
            'updated_at' => '2026-12-21T09:00:00Z',
        ];
    }

    private const KEY = ['apiKey' => FakeApi::FAKE_API_KEY, 'email' => null, 'password' => null];

    private static function refused(): \GuzzleHttp\Psr7\Response
    {
        return self::json(422, ['error' => ['code' => 'WEBHOOK_OWNER_NOT_ELIGIBLE', 'message' => 'Personal webhooks are available to frontline users only.', 'request_id' => 'rq']]);
    }

    public function testAnAdminListsAndCreatesAPersonsWebhooksWithAKey(): void
    {
        $ic = $this->scripted([
            self::json(200, ['data' => [self::userHook(['internal_note' => 'x'])]]),
            self::json(201, ['data' => self::userHook(['signing_secret' => self::VALUE])], ['Location' => '/api/v1/webhooks/' . self::HOOK]),
        ], null, self::KEY);
        $list = $ic->webhooks->listUserWebhooks(self::LOC, self::USER);
        self::assertSame([self::userHook()], $list['data'], 'fields outside the published shape are dropped');
        $made = $ic->webhooks->createUserWebhook(self::LOC, self::USER, ['url' => self::URL, 'events' => ['first_alert_triggered']]);
        self::assertSame([
            'GET /locations/' . self::LOC . '/users/' . self::USER . '/webhooks',
            'POST /locations/' . self::LOC . '/users/' . self::USER . '/webhooks',
        ], $this->sent());
        self::assertSame(['url' => self::URL, 'events' => ['first_alert_triggered']], $this->bodyOf(1));
        self::assertSame(self::VALUE, $made['data']['signing_secret']);
        self::assertSame(['type' => 'user', 'user_id' => self::USER], $made['data']['owner']);
    }

    public function testASignedInPersonListsAndCreatesTheirOwn(): void
    {
        $ic = $this->scripted([
            self::login(),
            self::json(200, ['data' => [self::userHook()]]),
            self::json(201, ['data' => self::userHook(['events' => ['end_of_call_summary'], 'signing_secret' => self::VALUE])]),
        ]);
        $mine = $ic->webhooks->listMyWebhooks();
        $made = $ic->webhooks->createMyWebhook(['url' => self::URL, 'events' => ['end_of_call_summary'], 'receiver_drops_duplicates' => true]);
        self::assertSame(['GET /me/webhooks', 'POST /me/webhooks'], array_slice($this->sent(), 1));
        self::assertSame('Bearer at1', $this->request(1)->getHeaderLine('Authorization'));
        self::assertSame('user', $mine['data'][0]['owner']['type']);
        self::assertSame(['url' => self::URL, 'events' => ['end_of_call_summary'], 'receiver_drops_duplicates' => true], $this->bodyOf(2));
        self::assertSame(self::VALUE, $made['data']['signing_secret']);
    }

    public function testMyWebhooksAreRefusedWithAnApiKeyBeforeSending(): void
    {
        $ic = $this->scripted([], null, self::KEY);
        foreach ([
            'GET /me/webhooks' => fn () => $ic->webhooks->listMyWebhooks(),
            'POST /me/webhooks' => fn () => $ic->webhooks->createMyWebhook(['url' => self::URL, 'events' => ['first_alert_triggered']]),
        ] as $op => $call) {
            try {
                $call();
                self::fail("$op was sent");
            } catch (ApiKeyNotAllowedError $e) {
                self::assertSame($op, $e->operation);
            }
        }
        self::assertSame([], $this->sent());
    }

    public function testIdsAndBodiesAreCheckedBeforeSending(): void
    {
        $ic = $this->scripted([], null, self::KEY);
        foreach ([
            fn () => $ic->webhooks->listUserWebhooks(self::LOC, '../x'),
            fn () => $ic->webhooks->createUserWebhook(self::LOC, self::USER, ['url' => self::URL, 'events' => ['first_alert_triggered'], 'owner' => 'x']),
        ] as $call) {
            try {
                $call();
                self::fail('sent');
            } catch (InvalidRequestError) {
            }
        }
        self::assertSame([], $this->sent());
    }

    public function testAnOwnerWhoIsNotFrontlineIsAValidationErrorAndACreateIsSentOnce(): void
    {
        $ic = $this->scripted([self::refused()], null, self::KEY);
        try {
            $ic->webhooks->createUserWebhook(self::LOC, self::USER, ['url' => self::URL, 'events' => ['first_alert_triggered']]);
            self::fail('no error');
        } catch (ValidationError $e) {
            self::assertSame([422, 'WEBHOOK_OWNER_NOT_ELIGIBLE', 'rq'], [$e->status, $e->errorCode, $e->requestId]);
        }
        self::assertCount(1, $this->sent());
        $ic = $this->scripted([self::login(), self::refused()]);
        try {
            $ic->webhooks->createMyWebhook(['url' => self::URL, 'events' => ['first_alert_triggered']]);
            self::fail('no error');
        } catch (ValidationError $e) {
            self::assertSame('WEBHOOK_OWNER_NOT_ELIGIBLE', $e->errorCode);
        }
    }

    public function testTheRoutesCarryThePublishedSummaries(): void
    {
        foreach ([
            'listUserWebhooks' => "List a person's webhooks",
            'createUserWebhook' => 'Create a personal webhook for a person',
            'listMyWebhooks' => 'List your own webhooks',
            'createMyWebhook' => 'Create your own personal webhook',
        ] as $op => $summary) {
            self::assertSame($summary, \IntelligenceCloud\Internal\SpecTables::OPERATIONS[$op]['summary'], $op);
            $doc = (string) (new \ReflectionMethod(\IntelligenceCloud\Api\Generated\WebhooksApiBase::class, $op))->getDocComment();
            self::assertStringStartsWith("/** $summary. `", $doc, $op);
        }
    }

    // ------------------------------------------------------------------ deprecated First Alert webhook methods

    /** @return list<array{int,string,bool}> notices raised by $f: [level, message, silenced] */
    private function notices(callable $f): array
    {
        $seen = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen): bool {
            $seen[] = [$no, $msg, (error_reporting() & E_USER_DEPRECATED) === 0];
            return true;
        }, E_USER_DEPRECATED);
        try {
            $f();
        } finally {
            restore_error_handler();
        }
        return $seen;
    }

    private function faClient(): \IntelligenceCloud\Client
    {
        $cfg = fn () => self::json(200, ['data' => ['webhook_url' => 'https://hooks.example.com/fa', 'connector_mappings' => []]]);
        $test = fn () => self::json(200, ['data' => ['success' => true, 'status_code' => 204]]);
        return $this->scripted([self::login(), $cfg(), $cfg(), $cfg(), $test(), $cfg(), $test()]);
    }

    public function testEachDeprecatedMethodStillWorksAndRaisesOneSilencedNotice(): void
    {
        $calls = [
            'intelligence->getFirstAlertWebhook' => fn ($ic) => $ic->intelligence->getFirstAlertWebhook(self::LOC),
            'intelligence->setFirstAlertWebhook' => fn ($ic) => $ic->intelligence->setFirstAlertWebhook(self::LOC, 'https://hooks.example.com/fa2'),
            'intelligence->testFirstAlertWebhook' => fn ($ic) => $ic->intelligence->testFirstAlertWebhook(self::LOC),
            'firstAlert->testFirstAlertWebhook' => fn ($ic) => $ic->firstAlert->testFirstAlertWebhook(self::LOC, ['url' => 'https://hooks.example.com/fa']),
        ];
        foreach ($calls as $name => $call) {
            FirstAlertApi::resetDeprecationNoticeForTests();
            $ic = $this->faClient();
            $seen = $this->notices(function () use ($ic, $call): void {
                $call($ic);
                $call($ic);
            });
            self::assertSame([[E_USER_DEPRECATED, FirstAlertApi::WEBHOOK_URL_DEPRECATION, true]], $seen, $name);
            foreach (array_slice($this->sent(), 1) as $s) {
                self::assertStringContainsString('/first-alert/config', $s, $name);
            }
        }
        self::assertStringContainsString('no sooner than 90 days after the notice', FirstAlertApi::WEBHOOK_URL_DEPRECATION);
        self::assertStringNotContainsString('5 April 2027', FirstAlertApi::WEBHOOK_URL_DEPRECATION);
        self::assertStringContainsString('first_alert_triggered', FirstAlertApi::WEBHOOK_URL_DEPRECATION);
        self::assertStringContainsString('createLocationWebhook', FirstAlertApi::WEBHOOK_URL_DEPRECATION);
        self::assertStringContainsString('testWebhook', FirstAlertApi::WEBHOOK_URL_DEPRECATION);
    }

    public function testTheDeprecatedMethodsCarryTheDocblockTag(): void
    {
        self::assertStringContainsString('@deprecated', (string) (new \ReflectionMethod(FirstAlertApi::class, 'testFirstAlertWebhook'))->getDocComment());
        foreach (['getFirstAlertWebhook', 'setFirstAlertWebhook', 'testFirstAlertWebhook'] as $m) {
            $doc = (string) (new \ReflectionMethod(\IntelligenceCloud\Intelligence\Intelligence::class, $m))->getDocComment();
            self::assertStringContainsString('@deprecated', $doc, "Intelligence::$m");
        }
    }

    public function testTheMonitoredNumberHelpersDoNotRaiseTheNotice(): void
    {
        FirstAlertApi::resetDeprecationNoticeForTests();
        $cfg = fn () => self::json(200, ['data' => ['webhook_url' => null, 'connector_mappings' => []]]);
        $ic = $this->scripted([self::login(), $cfg(), $cfg(), $cfg()]);
        $seen = $this->notices(function () use ($ic): void {
            $ic->firstAlert->getFirstAlertConfig(self::LOC);
            $ic->firstAlert->addMonitoredNumbers(self::LOC, self::CONNECTOR, ['2101']);
        });
        self::assertSame([], $seen);
    }

    public function testOffboardingDoesNotRaiseTheNotice(): void
    {
        FirstAlertApi::resetDeprecationNoticeForTests();
        $server = new FakeApi();
        $seeded = $server->seedCustomer();
        $ic = $server->client('admin');
        $seen = $this->notices(fn () => $ic->accounts->offboardCustomer($seeded->companyId));
        self::assertSame([], array_values(array_filter($seen, static fn ($n) => $n[1] === FirstAlertApi::WEBHOOK_URL_DEPRECATION)));
    }
}
