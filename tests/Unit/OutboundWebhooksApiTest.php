<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Api\WebhooksApi;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\NotFoundError;
use IntelligenceCloud\Exception\RateLimitError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Page;
use IntelligenceCloud\Tests\Unit\Support\TestCase;

/**
 * The webhook, signing secret, test send and delivery routes of IDB-2901 (backend PR #1578, PR 3b),
 * on `$ic->webhooks` (IDB-3485), and the deprecation of the After Call automation methods.
 */
final class OutboundWebhooksApiTest extends TestCase
{
    private const LOC = '0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02';
    private const HOOK = '0193f2a0-0000-7000-8000-000000000001';
    private const SECRET_ID = '0193f2a1-0000-7000-8000-000000000002';
    private const DELIVERY = '0193f2a4-5b6c-7d8e-9f00-112233445566';
    private const URL = 'https://hooks.example.com/ic/after-call';
    private const VALUE = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    /** @return array<string,mixed> */
    private static function webhook(array $extra = []): array
    {
        return $extra + [
            'id' => self::HOOK,
            'owner' => ['type' => 'location', 'location_id' => self::LOC],
            'url' => self::URL,
            'events' => ['end_of_call_summary'],
            'enabled' => true,
            'receiver_drops_duplicates' => false,
            'signing_secret_last4' => 'LaSw',
            'created_at' => '2026-12-18T09:00:00Z',
            'updated_at' => '2026-12-18T09:00:00Z',
        ];
    }

    /** @return array<string,mixed> */
    private static function delivery(array $extra = []): array
    {
        return $extra + [
            'id' => self::DELIVERY,
            'webhook_id' => self::HOOK,
            'event_type' => 'end_of_call_summary',
            'subject_id' => '0193f2a3-aaaa-7bbb-8ccc-dddddddddddd',
            'status' => 'failed',
            'attempt_count' => 8,
            'last_attempt_at' => '2026-12-19T15:02:11Z',
            'next_attempt_at' => null,
            'last_http_status' => 503,
            'last_error_class' => 'http_5xx',
            'body_cleared' => false,
            'created_at' => '2026-12-18T09:00:00Z',
            'updated_at' => '2026-12-19T15:02:11Z',
        ];
    }

    private static function error(int $status, string $code, string $message): \GuzzleHttp\Psr7\Response
    {
        return self::json($status, ['error' => ['code' => $code, 'message' => $message]]);
    }

    // ------------------------------------------------------------------ webhooks

    public function testListLocationWebhooks(): void
    {
        $ic = $this->scripted([self::login(), self::json(200, ['data' => [self::webhook(['unpublished' => 'x'])]])]);
        $out = $ic->webhooks->listLocationWebhooks(self::LOC);
        self::assertSame(['GET /locations/' . self::LOC . '/webhooks'], array_slice($this->sent(), 1));
        self::assertSame([self::webhook()], $out['data'], 'fields outside the published shape are dropped');
    }

    public function testCreateLocationWebhookSendsTheBodyAndReturnsTheFirstSecretOnce(): void
    {
        $ic = $this->scripted([self::login(), self::json(201, ['data' => self::webhook(['signing_secret' => self::VALUE])], ['Location' => '/api/v1/webhooks/' . self::HOOK])]);
        $out = $ic->webhooks->createLocationWebhook(self::LOC, ['url' => self::URL, 'events' => ['end_of_call_summary'], 'receiver_drops_duplicates' => true]);
        self::assertSame('POST', $this->request(1)->getMethod());
        self::assertSame('/api/v1/locations/' . self::LOC . '/webhooks', $this->request(1)->getUri()->getPath());
        self::assertSame(['url' => self::URL, 'events' => ['end_of_call_summary'], 'receiver_drops_duplicates' => true], $this->bodyOf(1));
        self::assertSame(self::VALUE, $out['data']['signing_secret']);
        self::assertSame(['type' => 'location', 'location_id' => self::LOC], $out['data']['owner']);
    }

    public function testCreateRefusesAnUnknownBodyFieldBeforeSending(): void
    {
        $ic = $this->scripted([]);
        try {
            $ic->webhooks->createLocationWebhook(self::LOC, ['webhook_url' => self::URL, 'events' => ['end_of_call_summary']]);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertSame([], $this->history, 'nothing was sent');
        }
    }

    public function testCreateMapsConflictAndEventNotSupported(): void
    {
        $ic = $this->scripted([
            self::login(),
            self::error(409, 'CONFLICT', 'This location already has a webhook for that event'),
            self::error(422, 'EVENT_NOT_SUPPORTED', 'first_alert_triggered is not available on this API yet'),
        ]);
        try {
            $ic->webhooks->createLocationWebhook(self::LOC, ['url' => self::URL, 'events' => ['end_of_call_summary']]);
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame(409, $e->status);
        }
        try {
            $ic->webhooks->createLocationWebhook(self::LOC, ['url' => self::URL, 'events' => ['first_alert_triggered']]);
            self::fail('expected ValidationError');
        } catch (ValidationError $e) {
            self::assertSame('EVENT_NOT_SUPPORTED', $e->errorCode);
        }
    }

    public function testTheUrlIsKeptOutOfTraces(): void
    {
        $ic = $this->scripted([self::login(), self::error(422, 'VALIDATION_ERROR', 'Invalid webhook URL')]);
        $prev = ini_set('zend.exception_ignore_args', '0');
        try {
            $ic->webhooks->createLocationWebhook(self::LOC, ['url' => 'https://hooks.example.com/ic/after-call/sekr3t-token', 'events' => ['end_of_call_summary']]);
            self::fail('expected ValidationError');
        } catch (ValidationError $e) {
            self::assertStringNotContainsString('sekr3t-token', print_r($e->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $prev);
        }
    }

    public function testGetUpdateAndDeleteWebhook(): void
    {
        $ic = $this->scripted([
            self::login(),
            self::json(200, ['data' => self::webhook()]),
            self::json(200, ['data' => self::webhook(['enabled' => false])]),
            new \GuzzleHttp\Psr7\Response(204),
        ]);
        self::assertSame(self::webhook(), $ic->webhooks->getWebhook(self::HOOK)['data']);
        self::assertFalse($ic->webhooks->updateWebhook(self::HOOK, ['enabled' => false])['data']['enabled']);
        self::assertNull($ic->webhooks->deleteWebhook(self::HOOK));
        self::assertSame([
            'GET /webhooks/' . self::HOOK,
            'PATCH /webhooks/' . self::HOOK,
            'DELETE /webhooks/' . self::HOOK,
        ], array_slice($this->sent(), 1));
        self::assertSame(['enabled' => false], $this->bodyOf(2));
    }

    public function testUpdateAcceptsEveryPublishedField(): void
    {
        $ic = $this->scripted([self::login(), self::json(200, ['data' => self::webhook()])]);
        $body = ['url' => self::URL, 'events' => ['end_of_call_summary'], 'enabled' => true, 'receiver_drops_duplicates' => true];
        $ic->webhooks->updateWebhook(self::HOOK, $body);
        self::assertSame($body, $this->bodyOf(1));
    }

    public function testAWebhookYouCannotSeeIsNotFound(): void
    {
        $ic = $this->scripted([self::login(), self::error(404, 'NOT_FOUND', 'Webhook not found')]);
        $this->expectException(NotFoundError::class);
        $ic->webhooks->getWebhook(self::HOOK);
    }

    public function testPathIdsAreCheckedBeforeSending(): void
    {
        $ic = $this->scripted([]);
        try {
            $ic->webhooks->getWebhook('../locations');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertSame([], $this->history);
        }
    }

    // ------------------------------------------------------------------ signing secrets

    public function testListSigningSecretsNeverCarriesAValue(): void
    {
        $row = ['id' => self::SECRET_ID, 'last4' => 'LaSw', 'created_via' => 'api', 'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null];
        $ic = $this->scripted([self::login(), self::json(200, ['data' => [$row]])]);
        self::assertSame([$row], $ic->webhooks->listWebhookSigningSecrets(self::HOOK)['data']);
        self::assertSame(['GET /webhooks/' . self::HOOK . '/signing-secrets'], array_slice($this->sent(), 1));
    }

    public function testCreateSigningSecretReturnsTheValueAndThePreviousSecret(): void
    {
        $data = [
            'id' => self::SECRET_ID, 'signing_secret' => self::VALUE, 'last4' => 'LaSw', 'created_via' => 'api',
            'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null,
            'previous' => ['id' => '0193f2a1-0000-7000-8000-000000000009', 'last4' => 'Qx9=', 'expires_at' => '2026-12-19T09:00:00Z'],
        ];
        $ic = $this->scripted([self::login(), self::json(201, ['data' => $data])]);
        self::assertSame($data, $ic->webhooks->createWebhookSigningSecret(self::HOOK)['data']);
        self::assertSame('POST', $this->request(1)->getMethod());
        self::assertSame('/api/v1/webhooks/' . self::HOOK . '/signing-secrets', $this->request(1)->getUri()->getPath());
        self::assertSame('', (string) $this->request(1)->getBody(), 'no body');
    }

    public function testViewSigningSecret(): void
    {
        $data = ['id' => self::SECRET_ID, 'signing_secret' => self::VALUE, 'last4' => 'LaSw', 'created_via' => 'backfill', 'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null];
        $ic = $this->scripted([self::login(), self::json(200, ['data' => $data])]);
        self::assertSame($data, $ic->webhooks->getWebhookSigningSecret(self::HOOK, self::SECRET_ID)['data']);
        self::assertSame(['GET /webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID], array_slice($this->sent(), 1));
    }

    /** @return array<string,mixed> */
    private static function createdSecret(): array
    {
        return [
            'id' => self::SECRET_ID, 'signing_secret' => self::VALUE, 'last4' => 'LaSw', 'created_via' => 'api',
            'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null, 'previous' => null,
        ];
    }

    private static function alreadyCreated(): \GuzzleHttp\Psr7\Response
    {
        return self::json(409, ['error' => [
            'code' => 'SECRET_ALREADY_CREATED',
            'message' => 'A signing secret was already created for this Idempotency-Key. Its value is shown only once; view it at the address in the Location header.',
        ]], ['Location' => '/api/v1/webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID, 'Cache-Control' => 'no-store']);
    }

    public function testCreatingASecretSendsAnIdempotencyKey(): void
    {
        $ic = $this->scripted([self::login(), self::json(201, ['data' => self::createdSecret()]), self::json(201, ['data' => self::createdSecret()])]);
        $ic->webhooks->createWebhookSigningSecret(self::HOOK);
        $ic->webhooks->createWebhookSigningSecret(self::HOOK, 'my-key-1');
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $this->request(1)->getHeaderLine('Idempotency-Key'));
        self::assertSame('my-key-1', $this->request(2)->getHeaderLine('Idempotency-Key'));
    }

    /** @return iterable<string,array{string}> */
    public static function unusableKeys(): iterable
    {
        // A blank header is no key to the API: a retry after a 5xx could then make a second secret.
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'a line break' => ["key\r\nX-Other: 1"];
        yield 'a control character' => ["key\x00"];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unusableKeys')]
    public function testAnUnusableIdempotencyKeyIsRefusedBeforeSending(string $key): void
    {
        $ic = $this->scripted([self::login(), new \GuzzleHttp\Psr7\Response(502), self::json(201, ['data' => self::createdSecret()])]);
        try {
            $ic->webhooks->createWebhookSigningSecret(self::HOOK, $key);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('idempotencyKey', $e->getMessage());
        }
        self::assertSame([], array_values(array_filter($this->sent(), static fn (string $s) => str_starts_with($s, 'POST /webhooks/'))), 'nothing is sent');
    }

    public function testAKeyWithInnerSpacesIsSentAsGiven(): void
    {
        $ic = $this->scripted([self::login(), self::json(201, ['data' => self::createdSecret()])]);
        $ic->webhooks->createWebhookSigningSecret(self::HOOK, 'rotation 2026-12-21');
        self::assertSame('rotation 2026-12-21', $this->request(1)->getHeaderLine('Idempotency-Key'));
    }

    public function testCreatingASecretRetriesA5xxWithTheSameKey(): void
    {
        // The request carries an Idempotency-Key, so the API never makes a second secret for it.
        $ic = $this->scripted([self::login(), new \GuzzleHttp\Psr7\Response(502), self::json(201, ['data' => self::createdSecret()])]);
        $out = $ic->webhooks->createWebhookSigningSecret(self::HOOK);
        self::assertSame(self::VALUE, $out['data']['signing_secret']);
        self::assertSame(['POST /webhooks/' . self::HOOK . '/signing-secrets', 'POST /webhooks/' . self::HOOK . '/signing-secrets'], array_slice($this->sent(), 1));
        $k1 = $this->request(1)->getHeaderLine('Idempotency-Key');
        self::assertNotSame('', $k1);
        self::assertSame($k1, $this->request(2)->getHeaderLine('Idempotency-Key'));
    }

    public function testCreatingASecretRetriesANetworkFailureWithTheSameKey(): void
    {
        $ic = $this->scripted([
            self::login(),
            new \GuzzleHttp\Exception\ConnectException('connection refused', new \GuzzleHttp\Psr7\Request('POST', '/')),
            self::json(201, ['data' => self::createdSecret()]),
        ]);
        self::assertSame(self::SECRET_ID, $ic->webhooks->createWebhookSigningSecret(self::HOOK)['data']['id']);
        self::assertCount(3, $this->history);
        self::assertSame($this->request(1)->getHeaderLine('Idempotency-Key'), $this->request(2)->getHeaderLine('Idempotency-Key'));
    }

    public function testARetryTheApiAlreadyAnsweredReturnsTheSecretItMade(): void
    {
        // The first try made the secret but its reply was lost (here a 502); the retry gets 409
        // SECRET_ALREADY_CREATED, so the SDK reads the secret at the Location the API names.
        $viewed = ['id' => self::SECRET_ID, 'signing_secret' => self::VALUE, 'last4' => 'LaSw', 'created_via' => 'api', 'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null];
        $ic = $this->scripted([self::login(), new \GuzzleHttp\Psr7\Response(502), self::alreadyCreated(), self::json(200, ['data' => $viewed])]);
        $out = $ic->webhooks->createWebhookSigningSecret(self::HOOK);
        self::assertSame(self::SECRET_ID, $out['data']['id']);
        self::assertSame(self::VALUE, $out['data']['signing_secret']);
        self::assertSame('GET /webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID, $this->sent()[3]);
        self::assertCount(4, $this->history);
    }

    public function testOtherConflictsOnSecretCreateAreRaised(): void
    {
        $ic = $this->scripted([self::login(), self::json(409, ['error' => 'request is already in progress'])]);
        try {
            $ic->webhooks->createWebhookSigningSecret(self::HOOK);
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame(409, $e->status);
            self::assertNull($e->errorCode);
            self::assertNull($e->location);
        }
        self::assertCount(2, $this->history, 'nothing is read after an in-progress conflict');
    }

    public function testAnAlreadyCreatedConflictWithoutASecretAddressIsRaised(): void
    {
        $ic = $this->scripted([self::login(), self::json(409, ['error' => ['code' => 'SECRET_ALREADY_CREATED', 'message' => 'm']], ['Location' => '/api/v1/webhooks/' . self::HOOK])]);
        try {
            $ic->webhooks->createWebhookSigningSecret(self::HOOK);
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame('SECRET_ALREADY_CREATED', $e->errorCode);
        }
        self::assertCount(2, $this->history);
    }

    /** @return iterable<string,array{string}> */
    public static function foreignLocations(): iterable
    {
        $base = '/api/v1/webhooks/' . self::HOOK . '/signing-secrets/';
        yield 'another webhook' => ['/api/v1/webhooks/0193f2a0-0000-7000-8000-000000000999/signing-secrets/' . self::SECRET_ID];
        yield 'ending in ..' => [$base . '..'];
        yield 'ending in an encoded slash' => [$base . 'a%2Fb'];
        yield 'no secret id' => [$base];
        yield 'a secret id that is not a UUID' => [$base . 'not-a-uuid'];
        yield 'a UUID without hyphens' => [$base . str_replace('-', '', self::SECRET_ID)];
        yield 'not under /webhooks' => ['/api/v1/hooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('foreignLocations')]
    public function testAnAlreadyCreatedConflictNamingAnotherAddressIsRaised(string $location): void
    {
        $ic = $this->scripted([self::login(), self::json(409, ['error' => ['code' => 'SECRET_ALREADY_CREATED', 'message' => 'm']], ['Location' => $location])]);
        try {
            $ic->webhooks->createWebhookSigningSecret(self::HOOK);
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame('SECRET_ALREADY_CREATED', $e->errorCode);
            self::assertSame($location, $e->location);
        }
        self::assertCount(2, $this->history, 'no secret is read');
    }

    /** @return iterable<string,array{string}> */
    public static function ownLocations(): iterable
    {
        yield 'the webhook id in upper case' => ['/api/v1/webhooks/' . strtoupper(self::HOOK) . '/signing-secrets/' . self::SECRET_ID];
        yield 'without the /api/v1 prefix' => ['/webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID];
        yield 'an absolute URL with a query' => ['https://api.example.com/api/v1/webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID . '?x=1'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownLocations')]
    public function testAnAlreadyCreatedConflictForThisWebhookRecovers(string $location): void
    {
        $viewed = ['id' => self::SECRET_ID, 'signing_secret' => self::VALUE, 'last4' => 'LaSw', 'created_via' => 'api', 'created_at' => '2026-12-18T09:00:00Z', 'expires_at' => null];
        $ic = $this->scripted([self::login(), self::json(409, ['error' => ['code' => 'SECRET_ALREADY_CREATED', 'message' => 'm']], ['Location' => $location]), self::json(200, ['data' => $viewed])]);
        self::assertSame(self::VALUE, $ic->webhooks->createWebhookSigningSecret(self::HOOK)['data']['signing_secret']);
        self::assertSame('GET /webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID, $this->sent()[2]);
    }

    public function testAConflictKeepsTheLocationHeader(): void
    {
        $ic = $this->scripted([self::login(), self::alreadyCreated(), self::error(404, 'NOT_FOUND', 'gone'), self::alreadyCreated()]);
        try {
            $ic->webhooks->createWebhookSigningSecret(self::HOOK);
            self::fail('expected NotFoundError');
        } catch (NotFoundError) {
            self::assertTrue(true);
        }
        try {
            $ic->call('createWebhookSigningSecret', ['webhookId' => self::HOOK]);
            self::fail('expected ConflictError');
        } catch (ConflictError $e) {
            self::assertSame('/api/v1/webhooks/' . self::HOOK . '/signing-secrets/' . self::SECRET_ID, $e->location);
        }
    }

    public function testSecretLimitsAreRateLimitErrors(): void
    {
        // A Retry-After longer than the wait limit is thrown at once (README "Retries").
        $ic = $this->scripted([self::login(), self::json(429, ['error' => ['code' => 'RATE_LIMITED', 'message' => 'Too many requests for this webhook. Try again later.']], ['Retry-After' => '3600'])]);
        try {
            $ic->webhooks->getWebhookSigningSecret(self::HOOK, self::SECRET_ID);
            self::fail('expected RateLimitError');
        } catch (RateLimitError $e) {
            self::assertSame(3600.0, $e->retryAfter);
            self::assertSame('RATE_LIMITED', $e->errorCode);
        }
    }

    // ------------------------------------------------------------------ test send

    public function testTestWebhook(): void
    {
        $ic = $this->scripted([self::login(), self::json(200, ['data' => ['status' => 'failed', 'http_status' => null, 'duration_ms' => 10003, 'error_class' => 'timeout', 'raw' => 'x']])]);
        $out = $ic->webhooks->testWebhook(self::HOOK);
        self::assertSame(['status' => 'failed', 'http_status' => null, 'duration_ms' => 10003, 'error_class' => 'timeout'], $out['data']);
        self::assertSame(['POST /webhooks/' . self::HOOK . '/test-deliveries'], array_slice($this->sent(), 1));
    }

    // ------------------------------------------------------------------ deliveries

    public function testListDeliveriesIsAPage(): void
    {
        $ic = $this->scripted([self::login(), self::json(200, ['data' => [self::delivery()], 'pagination' => ['next_cursor' => 'eyJjIjoi', 'has_more' => true]])]);
        $page = $ic->webhooks->listWebhookDeliveries(self::HOOK, ['status' => 'failed', 'limit' => 20]);
        self::assertInstanceOf(Page::class, $page);
        self::assertSame([self::delivery()], $page->items);
        self::assertTrue($page->hasMore);
        self::assertSame('eyJjIjoi', $page->nextCursor);
        self::assertSame(['GET /webhooks/' . self::HOOK . '/deliveries?status=failed&limit=20'], array_slice($this->sent(), 1));
    }

    public function testIterDeliveriesFollowsTheCursor(): void
    {
        $ic = $this->scripted([
            self::login(),
            self::json(200, ['data' => [self::delivery(['id' => 'd1'])], 'pagination' => ['next_cursor' => 'c2', 'has_more' => true]]),
            self::json(200, ['data' => [self::delivery(['id' => 'd2'])], 'pagination' => ['next_cursor' => null, 'has_more' => false]]),
        ]);
        $ids = array_map(static fn (array $d) => $d['id'], iterator_to_array($ic->webhooks->iterWebhookDeliveries(self::HOOK, ['status' => 'delivered']), false));
        self::assertSame(['d1', 'd2'], $ids);
        self::assertSame([
            'GET /webhooks/' . self::HOOK . '/deliveries?status=delivered&limit=100',
            'GET /webhooks/' . self::HOOK . '/deliveries?status=delivered&limit=100&cursor=c2',
        ], array_slice($this->sent(), 1));
    }

    public function testDeliveryFiltersAreCheckedBeforeSending(): void
    {
        $ic = $this->scripted([]);
        foreach ([['event_type' => 'x'], ['limit' => 101], ['limit' => 0]] as $bad) {
            try {
                $ic->webhooks->listWebhookDeliveries(self::HOOK, $bad);
                self::fail('expected InvalidRequestError for ' . json_encode($bad));
            } catch (InvalidRequestError) {
            }
        }
        try {
            $ic->webhooks->iterWebhookDeliveries(self::HOOK, ['cursor' => 'c']);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
        }
        self::assertSame([], $this->history);
    }

    public function testGetDeliveryWithItsAttempts(): void
    {
        $attempts = [
            ['id' => 'a1', 'attempted_at' => '2026-12-18T09:00:01Z', 'http_status' => 503, 'duration_ms' => 120, 'error_class' => 'http_5xx', 'resent_by' => null],
            ['id' => 'a2', 'attempted_at' => '2026-12-18T09:00:05Z', 'http_status' => 200, 'duration_ms' => 95, 'error_class' => null, 'resent_by' => '0193f2a9-0000-7000-8000-000000000003'],
        ];
        $ic = $this->scripted([self::login(), self::json(200, ['data' => self::delivery(['status' => 'delivered', 'attempts' => $attempts, 'body' => '{"never":"returned"}'])])]);
        $out = $ic->webhooks->getWebhookDelivery(self::HOOK, self::DELIVERY)['data'];
        self::assertSame($attempts, $out['attempts']);
        self::assertSame('delivered', $out['status']);
        self::assertArrayNotHasKey('body', $out);
        self::assertSame(['GET /webhooks/' . self::HOOK . '/deliveries/' . self::DELIVERY], array_slice($this->sent(), 1));
    }

    public function testResendDelivery(): void
    {
        $ic = $this->scripted([self::login(), self::json(202, ['data' => ['id' => self::DELIVERY, 'status' => 'waiting']], ['Location' => '/api/v1/webhooks/' . self::HOOK . '/deliveries/' . self::DELIVERY])]);
        self::assertSame(['id' => self::DELIVERY, 'status' => 'waiting'], $ic->webhooks->resendWebhookDelivery(self::HOOK, self::DELIVERY)['data']);
        self::assertSame(['POST /webhooks/' . self::HOOK . '/deliveries/' . self::DELIVERY . '/attempts'], array_slice($this->sent(), 1));
        self::assertSame('', (string) $this->request(1)->getBody(), 'no body');
    }

    public function testResendOfADeliveryStillWaitingIsAConflict(): void
    {
        $ic = $this->scripted([self::login(), self::error(409, 'CONFLICT', 'The delivery is still waiting')]);
        $this->expectException(ConflictError::class);
        $ic->webhooks->resendWebhookDelivery(self::HOOK, self::DELIVERY);
    }

    public function testResendIsNotRetriedAfterA5xx(): void
    {
        // Webhook create, the test send and resend are sent once. Creating a signing secret carries
        // an Idempotency-Key, so it is retried (see the signing secret tests above).
        $ic = $this->scripted([self::login(), self::error(500, 'INTERNAL_ERROR', 'boom')]);
        try {
            $ic->webhooks->resendWebhookDelivery(self::HOOK, self::DELIVERY);
            self::fail('expected an ApiError');
        } catch (\IntelligenceCloud\Exception\ApiError $e) {
            self::assertSame(500, $e->status);
        }
        self::assertCount(2, $this->history);
    }

    public function testTheNewRoutesWorkWithAnApiKey(): void
    {
        $ic = $this->scripted([self::json(200, ['data' => []])], null, ['apiKey' => \IntelligenceCloud\Testing\FakeApi::FAKE_API_KEY, 'email' => null, 'password' => null]);
        $ic->webhooks->listLocationWebhooks(self::LOC);
        self::assertSame(['GET /locations/' . self::LOC . '/webhooks'], $this->sent());
    }

    // ------------------------------------------------------------------ deprecation of the After Call routes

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

    public function testTheAfterCallMethodsAreDeprecatedWithOneSilencedNoticePerProcess(): void
    {
        WebhooksApi::resetDeprecationNoticeForTests();
        $ok = fn () => self::json(200, ['data' => ['id' => 'w', 'webhook_url' => self::URL, 'enabled' => true]]);
        $ic = $this->scripted([self::login(), $ok(), $ok(), self::json(200, ['data' => ['success' => true, 'http_status' => 200]]), $ok(), $ok()]);
        $seen = $this->notices(function () use ($ic): void {
            $ic->webhooks->getAfterCallWebhook(self::LOC);
            $ic->webhooks->saveAfterCallWebhook(self::LOC, ['webhook_url' => self::URL, 'enabled' => true]);
            $ic->webhooks->testAfterCallWebhook(self::LOC);
            $ic->intelligence->getAfterCallWebhook(self::LOC);
            $ic->intelligence->setAfterCallWebhook(self::LOC, self::URL);
        });
        self::assertSame([[E_USER_DEPRECATED, WebhooksApi::AFTER_CALL_DEPRECATION, true]], $seen, 'one notice, raised with @');
        self::assertStringContainsString('5 April 2027', WebhooksApi::AFTER_CALL_DEPRECATION);
        self::assertStringContainsString('createLocationWebhook', WebhooksApi::AFTER_CALL_DEPRECATION);
        self::assertSame([
            'GET /locations/' . self::LOC . '/after-call/automation',
            'PUT /locations/' . self::LOC . '/after-call/automation',
            'POST /locations/' . self::LOC . '/after-call/automation/test',
            'GET /locations/' . self::LOC . '/after-call/automation',
            'PUT /locations/' . self::LOC . '/after-call/automation',
        ], array_slice($this->sent(), 1), 'the old routes still work exactly as before');
    }

    public function testEachDeprecatedMethodRaisesTheNoticeOnItsOwn(): void
    {
        $calls = [
            'webhooks->getAfterCallWebhook' => fn ($ic) => $ic->webhooks->getAfterCallWebhook(self::LOC),
            'webhooks->saveAfterCallWebhook' => fn ($ic) => $ic->webhooks->saveAfterCallWebhook(self::LOC, ['webhook_url' => self::URL]),
            'webhooks->testAfterCallWebhook' => fn ($ic) => $ic->webhooks->testAfterCallWebhook(self::LOC),
            'intelligence->getAfterCallWebhook' => fn ($ic) => $ic->intelligence->getAfterCallWebhook(self::LOC),
            'intelligence->setAfterCallWebhook' => fn ($ic) => $ic->intelligence->setAfterCallWebhook(self::LOC, self::URL),
            'intelligence->testAfterCallWebhook' => fn ($ic) => $ic->intelligence->testAfterCallWebhook(self::LOC),
        ];
        foreach ($calls as $name => $call) {
            WebhooksApi::resetDeprecationNoticeForTests();
            $ic = $this->scripted([self::login(), self::json(200, ['data' => ['webhook_url' => self::URL, 'enabled' => true, 'success' => true]])]);
            self::assertCount(1, $this->notices(fn () => $call($ic)), $name);
        }
    }

    public function testTheDeprecatedMethodsCarryTheDocblockTag(): void
    {
        foreach (['getAfterCallWebhook', 'saveAfterCallWebhook', 'testAfterCallWebhook'] as $m) {
            $doc = (string) (new \ReflectionMethod(WebhooksApi::class, $m))->getDocComment();
            self::assertStringContainsString('@deprecated', $doc, "WebhooksApi::$m");
        }
        foreach (['getAfterCallWebhook', 'setAfterCallWebhook', 'testAfterCallWebhook'] as $m) {
            $doc = (string) (new \ReflectionMethod(\IntelligenceCloud\Intelligence\Intelligence::class, $m))->getDocComment();
            self::assertStringContainsString('@deprecated', $doc, "Intelligence::$m");
        }
    }

    /**
     * The published spec (docs IDB-3483): reseller admins, customer admins and location admins for their
     * own locations may use every webhook route; frontline and reseller support logins get 403. The
     * operation table and the generated method docblocks carry the published summaries.
     */
    public function testTheWebhookRoutesCarryThePublishedSummaries(): void
    {
        $published = [
            'listLocationWebhooks' => "List a location's webhooks",
            'createLocationWebhook' => 'Create a location webhook',
            'getWebhook' => 'Read a webhook',
            'updateWebhook' => 'Change a webhook',
            'deleteWebhook' => 'Delete a webhook',
            'listWebhookSigningSecrets' => "List a webhook's signing secrets",
            'createWebhookSigningSecret' => 'Create a new signing secret',
            'getWebhookSigningSecret' => 'Read a signing secret',
            'testWebhook' => 'Send a test event',
            'listWebhookDeliveries' => "List a webhook's deliveries",
            'getWebhookDelivery' => 'Read a delivery and its attempts',
            'resendWebhookDelivery' => 'Resend a delivery',
        ];
        foreach ($published as $op => $summary) {
            self::assertSame($summary, \IntelligenceCloud\Internal\SpecTables::OPERATIONS[$op]['summary'], $op);
            $doc = (string) (new \ReflectionMethod(\IntelligenceCloud\Api\Generated\WebhooksApiBase::class, $op))->getDocComment();
            self::assertStringStartsWith("/** $summary. `", $doc, "WebhooksApiBase::$op");
        }
    }

    public function testOffboardingDoesNotRaiseTheNotice(): void
    {
        // The account helpers still read the After Call webhook through the old route (the new routes
        // answer 404 until the platform turns them on), without bothering the caller with a notice.
        WebhooksApi::resetDeprecationNoticeForTests();
        $server = new \IntelligenceCloud\Testing\FakeApi();
        $seeded = $server->seedCustomer();
        $ic = $server->client('admin');
        $seen = $this->notices(fn () => $ic->accounts->offboardCustomer($seeded->companyId));
        self::assertSame([], array_values(array_filter($seen, static fn ($n) => $n[1] === WebhooksApi::AFTER_CALL_DEPRECATION)));
    }
}
