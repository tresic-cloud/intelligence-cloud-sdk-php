<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\IntelligenceCloudError;
use IntelligenceCloud\Exception\WebhookSignatureError;
use IntelligenceCloud\Webhook\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Webhooks::verify (Standard Webhooks, IDB-3485). The vectors are the example in the Standard Webhooks
 * specification ("Signature scheme") and the cases of the platform's own signing library
 * (intelligence-cloud backend/internal/shared/whsign, whsign_test.go and whsign_review_test.go), so the
 * SDK accepts exactly what the platform signs and refuses what it refuses.
 */
final class WebhookVerifyTest extends TestCase
{
    // https://github.com/standard-webhooks/standard-webhooks/blob/main/spec/standard-webhooks.md
    private const SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
    private const ID = 'msg_p5jXN8AQM9LWM0D4loKWxJek';
    private const TS = 1614265330;
    private const BODY = '{"test": 2432232314}';
    private const SIGNATURE = 'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=';

    /** @return array<string,string> */
    private static function headers(array $override = []): array
    {
        $h = ['webhook-id' => self::ID, 'webhook-timestamp' => (string) self::TS, 'webhook-signature' => self::SIGNATURE];
        foreach ($override as $k => $v) {
            if ($v === null) {
                unset($h[$k]);
            } else {
                $h[$k] = $v;
            }
        }
        return $h;
    }

    /** An independent signature (not the SDK's code): base64(HMAC-SHA256(key, "id.ts.body")). */
    private static function sign(string $secret, string $id, int $ts, string $body): string
    {
        $key = base64_decode(substr($secret, strlen('whsec_')), true);
        return 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $ts . '.' . $body, (string) $key, true));
    }

    private static function newSecret(): string
    {
        return 'whsec_' . base64_encode(random_bytes(32));
    }

    private static function reasonOf(callable $f): string
    {
        try {
            $f();
        } catch (WebhookSignatureError $e) {
            return $e->reason;
        }
        self::fail('expected WebhookSignatureError');
    }

    // ------------------------------------------------------------------ accepts

    public function testTheStandardWebhooksVectorVerifies(): void
    {
        self::assertSame(self::SIGNATURE, self::sign(self::SECRET, self::ID, self::TS, self::BODY), 'independent HMAC matches the published vector');
        self::assertSame(self::ID, Webhooks::verify(self::BODY, self::headers(), self::SECRET, now: self::TS), 'returns the webhook-id to de-duplicate on');
    }

    public function testTheSecretWorksWithoutItsPrefix(): void
    {
        self::assertSame(self::ID, Webhooks::verify(self::BODY, self::headers(), substr(self::SECRET, 6), now: self::TS));
    }

    /** @return iterable<string,array{string,int,int}> signature header, now, tolerance */
    public static function accepted(): iterable
    {
        yield 'exactly at the old edge' => [self::SIGNATURE, self::TS + 300, 300];
        yield 'exactly at the new edge' => [self::SIGNATURE, self::TS - 300, 300];
        yield '4 minutes old with the default tolerance' => [self::SIGNATURE, self::TS + 240, Webhooks::DEFAULT_TOLERANCE];
        yield 'an hour old with a 2 hour tolerance' => [self::SIGNATURE, self::TS + 3600, 7200];
        yield 'unknown version first' => ['v1a,abc ' . self::SIGNATURE, self::TS, 300];
        yield 'a wrong v1 first, the right one second' => ['v1,AAAA ' . self::SIGNATURE, self::TS, 300];
        yield 'extra spaces' => ['  ' . self::SIGNATURE . '   v1,AAAA ', self::TS, 300];
        yield 'a valid signature among junk fields' => ['v2,abc garbage ' . self::SIGNATURE, self::TS, 300];
    }

    #[DataProvider('accepted')]
    public function testAccepts(string $signature, int $now, int $tolerance): void
    {
        self::assertSame(self::ID, Webhooks::verify(self::BODY, self::headers(['webhook-signature' => $signature]), self::SECRET, $tolerance, $now));
    }

    public function testLeadingZerosAreStillWholeSeconds(): void
    {
        self::assertSame(self::ID, Webhooks::verify(self::BODY, self::headers(['webhook-timestamp' => '0' . self::TS]), self::SECRET, now: self::TS));
    }

    public function testEverySecretAndSignatureIsTriedWhenTheLastPairMatches(): void
    {
        $old = self::SECRET;
        $header = self::sign(self::newSecret(), self::ID, self::TS, self::BODY) . ' ' . self::sign(self::newSecret(), self::ID, self::TS, self::BODY) . ' ' . self::SIGNATURE;
        self::assertSame(self::ID, Webhooks::verify(self::BODY, self::headers(['webhook-signature' => $header]), [self::newSecret(), $old], now: self::TS));
    }

    public function testTheDefaultToleranceIsFiveMinutes(): void
    {
        self::assertSame(300, Webhooks::DEFAULT_TOLERANCE);
        Webhooks::verify(self::BODY, self::headers(), self::SECRET, now: self::TS + 300);
        self::assertSame(WebhookSignatureError::TIMESTAMP_TOO_OLD, self::reasonOf(fn () => Webhooks::verify(self::BODY, self::headers(), self::SECRET, now: self::TS + 301)));
    }

    public function testHeaderNamesAreCaseInsensitiveAndTakeEveryCommonShape(): void
    {
        // PSR-7 getHeaders() and Symfony/Laravel headers->all(): name => list of values.
        $psr = ['Webhook-Id' => [self::ID], 'WEBHOOK-TIMESTAMP' => [(string) self::TS], 'webhook-Signature' => [self::SIGNATURE]];
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $psr, self::SECRET, now: self::TS));
        // $_SERVER in plain PHP.
        $server = ['HTTP_WEBHOOK_ID' => self::ID, 'HTTP_WEBHOOK_TIMESTAMP' => (string) self::TS, 'HTTP_WEBHOOK_SIGNATURE' => self::SIGNATURE, 'REQUEST_METHOD' => 'POST'];
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $server, self::SECRET, now: self::TS));
    }

    public function testTwoSignaturesDuringARotation(): void
    {
        $old = self::SECRET;
        $new = self::newSecret();
        // The platform sends the newest first: "v1,<new> v1,<old>".
        $header = self::sign($new, self::ID, self::TS, self::BODY) . ' ' . self::sign($old, self::ID, self::TS, self::BODY);
        $h = self::headers(['webhook-signature' => $header]);
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $h, $old, now: self::TS), 'only the second signature matches the old secret');
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $h, $new, now: self::TS), 'the first matches the new secret');
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $h, [$old, $new], now: self::TS), 'a receiver holding both');
        self::assertSame(self::ID, Webhooks::verify(self::BODY, $h, [self::newSecret(), $old], now: self::TS), 'an unrelated secret plus the old one');
        self::assertSame(WebhookSignatureError::NO_MATCHING_SIGNATURE, self::reasonOf(fn () => Webhooks::verify(self::BODY, $h, self::newSecret(), now: self::TS)));
    }

    public function testAFreshSecretRoundTripsUnicodeBodiesByteForByte(): void
    {
        $secret = self::newSecret();
        $body = '{"call_id":"c-1","summary":"ünïcødé"}';
        $now = 1_800_000_000;
        $h = ['webhook-id' => 'dlv_123', 'webhook-timestamp' => (string) $now, 'webhook-signature' => self::sign($secret, 'dlv_123', $now, $body)];
        self::assertSame('dlv_123', Webhooks::verify($body, $h, $secret, now: $now + 240));
    }

    // ------------------------------------------------------------------ refuses

    /** @return iterable<string,array{array<string,?string>,string,int,string}> header changes, body, now, reason */
    public static function refused(): iterable
    {
        $tooOld = WebhookSignatureError::TIMESTAMP_TOO_OLD;
        $tooNew = WebhookSignatureError::TIMESTAMP_TOO_NEW;
        $nomatch = WebhookSignatureError::NO_MATCHING_SIGNATURE;
        $missing = WebhookSignatureError::MISSING_HEADERS;
        $badTs = WebhookSignatureError::INVALID_TIMESTAMP;
        yield 'tampered body' => [[], '{"test": 2432232315}', self::TS, $nomatch];
        yield 'body re-encoded with a trailing newline' => [[], self::BODY . "\n", self::TS, $nomatch];
        yield 'body re-encoded without the space' => [[], '{"test":2432232314}', self::TS, $nomatch];
        yield 'wrong id' => [['webhook-id' => 'msg_other'], self::BODY, self::TS, $nomatch];
        yield 'timestamp changed within tolerance' => [['webhook-timestamp' => (string) (self::TS + 1)], self::BODY, self::TS, $nomatch];
        yield '6 minutes old' => [[], self::BODY, self::TS + 360, $tooOld];
        yield '6 minutes in the future' => [[], self::BODY, self::TS - 360, $tooNew];
        yield '5m01s old' => [[], self::BODY, self::TS + 301, $tooOld];
        yield '5m01s ahead' => [[], self::BODY, self::TS - 301, $tooNew];
        yield 'missing id' => [['webhook-id' => null], self::BODY, self::TS, $missing];
        yield 'missing timestamp' => [['webhook-timestamp' => null], self::BODY, self::TS, $missing];
        yield 'missing signature' => [['webhook-signature' => null], self::BODY, self::TS, $missing];
        yield 'empty id' => [['webhook-id' => ''], self::BODY, self::TS, $missing];
        yield 'whitespace signature' => [['webhook-signature' => '   '], self::BODY, self::TS, $missing];
        yield 'non-numeric timestamp' => [['webhook-timestamp' => 'yesterday'], self::BODY, self::TS, $badTs];
        yield 'float timestamp' => [['webhook-timestamp' => self::TS . '.5'], self::BODY, self::TS, $badTs];
        yield 'timestamp beyond 64 bits' => [['webhook-timestamp' => '92233720368547758070'], self::BODY, self::TS, $badTs];
        yield 'millisecond timestamp' => [['webhook-timestamp' => self::TS . '000'], self::BODY, self::TS, $tooNew];
        yield 'huge timestamp does not overflow' => [['webhook-timestamp' => '9223372036854775807'], self::BODY, self::TS, $tooNew];
        // Digits only, as the platform's signer checks: no sender writes a sign.
        yield 'huge negative timestamp' => [['webhook-timestamp' => '-9223372036854775808'], self::BODY, self::TS, $badTs];
        yield 'leading plus sign' => [['webhook-timestamp' => '+' . self::TS], self::BODY, self::TS, $badTs];
        yield 'leading minus sign' => [['webhook-timestamp' => '-' . self::TS], self::BODY, self::TS, $badTs];
        yield 'minus zero' => [['webhook-timestamp' => '-0'], self::BODY, self::TS, $badTs];
        yield 'only an unknown version' => [['webhook-signature' => 'v2,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE='], self::BODY, self::TS, $nomatch];
        yield 'v1a prefix' => [['webhook-signature' => 'v1a,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE='], self::BODY, self::TS, $nomatch];
        yield 'signature without version' => [['webhook-signature' => 'g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE='], self::BODY, self::TS, $nomatch];
        yield 'signature that is not base64' => [['webhook-signature' => 'v1,!!!'], self::BODY, self::TS, $nomatch];
    }

    /** @param array<string,?string> $change */
    #[DataProvider('refused')]
    public function testRefuses(array $change, string $body, int $now, string $reason): void
    {
        self::assertSame($reason, self::reasonOf(fn () => Webhooks::verify($body, self::headers($change), self::SECRET, now: $now)));
    }

    public function testAWrongSecretIsRefused(): void
    {
        self::assertSame(WebhookSignatureError::NO_MATCHING_SIGNATURE, self::reasonOf(fn () => Webhooks::verify(self::BODY, self::headers(), self::newSecret(), now: self::TS)));
    }

    public function testNoHeadersAtAll(): void
    {
        self::assertSame(WebhookSignatureError::MISSING_HEADERS, self::reasonOf(fn () => Webhooks::verify(self::BODY, [], self::SECRET, now: self::TS)));
    }

    public function testTheTimeIsCheckedBeforeTheSignature(): void
    {
        // A replay of a genuine, correctly signed request an hour later is refused for its age.
        self::assertSame(WebhookSignatureError::TIMESTAMP_TOO_OLD, self::reasonOf(fn () => Webhooks::verify(self::BODY, self::headers(), self::SECRET, now: self::TS + 3600)));
    }

    public function testTheErrorIsTypedAndNeverCarriesTheSecretOrSignature(): void
    {
        try {
            Webhooks::verify('{"x":1}', self::headers(), self::SECRET, now: self::TS);
            self::fail('expected WebhookSignatureError');
        } catch (WebhookSignatureError $e) {
            self::assertInstanceOf(IntelligenceCloudError::class, $e);
            self::assertSame(WebhookSignatureError::NO_MATCHING_SIGNATURE, $e->reason);
            self::assertStringNotContainsString('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $e->getMessage());
            self::assertStringNotContainsString('g0hM9SsE', $e->getMessage());
            self::assertStringNotContainsString('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', $e->getTraceAsString());
        }
    }

    public function testTheErrorTraceHidesTheSecretArgument(): void
    {
        $prev = ini_set('zend.exception_ignore_args', '0');
        try {
            Webhooks::verify('{"x":1}', self::headers(), self::SECRET, now: self::TS);
            self::fail('expected WebhookSignatureError');
        } catch (WebhookSignatureError $e) {
            self::assertStringNotContainsString('MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', print_r($e->getTrace(), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $prev);
        }
    }

    // ------------------------------------------------------------------ bad configuration

    /** @return iterable<string,array{string|array<mixed>}> */
    public static function badSecrets(): iterable
    {
        yield 'empty' => [''];
        yield 'prefix only' => ['whsec_'];
        yield 'blank' => ['   '];
        yield 'not base64' => ['whsec_not*base64!'];
        yield 'url-safe alphabet is not standard base64' => ['whsec_ab-_ab-_'];
        yield 'bad padding' => ['whsec_abc'];
        yield 'missing padding' => ['whsec_YQ'];
        yield 'no secrets' => [[]];
        yield 'a non-string in the list' => [[self::SECRET, 42]];
    }

    /** @param string|array<mixed> $secret */
    #[DataProvider('badSecrets')]
    public function testABadSecretIsAConfigurationErrorNotASignatureFailure(string|array $secret): void
    {
        try {
            Webhooks::verify(self::BODY, self::headers(), $secret, now: self::TS);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringNotContainsString('base64!', $e->getMessage(), 'the error never echoes the secret');
            self::assertStringNotContainsString('ab-_', $e->getMessage());
        }
    }

    public function testAToleranceBelowOneSecondIsRefused(): void
    {
        $this->expectException(InvalidRequestError::class);
        Webhooks::verify(self::BODY, self::headers(), self::SECRET, 0, self::TS);
    }

    public function testItWorksWithoutAnInjectedClock(): void
    {
        $secret = self::newSecret();
        $now = time();
        $h = ['webhook-id' => 'msg_now', 'webhook-timestamp' => (string) $now, 'webhook-signature' => self::sign($secret, 'msg_now', $now, '{}')];
        self::assertSame('msg_now', Webhooks::verify('{}', $h, $secret));
    }
}
