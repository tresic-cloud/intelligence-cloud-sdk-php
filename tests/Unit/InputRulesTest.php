<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Exception\ConnectException;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/** Path arguments and dates are checked strictly, before any request. */
final class InputRulesTest extends TestCase
{
    /** @return array{0:Client,1:\Closure():int} a client whose every request fails, and the request counter */
    private function down(): array
    {
        $n = 0;
        $c = $this->handled(function (RequestInterface $r) use (&$n) {
            $n++;
            return new ConnectException('down', $r, null, ['errno' => 7]);
        }, ['maxRetries' => 0]);
        return [$c, static fn (): int => $n];
    }

    /** @return array<string,array{0:string}> */
    public static function badPathArguments(): array
    {
        return [
            'dot dot' => ['..'], 'dot' => ['.'], 'slash' => ['a/b'], 'backslash' => ['a\\b'], 'question mark' => ['a?x=1'], 'hash' => ['a#b'],
            'percent' => ['a%2e%2e'], 'space' => ['a b'], 'newline' => ["a\nb"], 'control character' => ["a\x01b"], 'delete' => ["a\x7fb"],
            'too long' => [str_repeat('a', 129)],
        ];
    }

    #[DataProvider('badPathArguments')]
    public function testABadPathArgumentIsRefusedBeforeAnyRequest(string $bad): void
    {
        [$c, $count] = $this->down();
        $calls = [
            'generated method' => fn () => $c->users->updateCompanyUser('company-1', $bad, ['department' => 'x']),
            'generated method, first argument' => fn () => $c->companies->getCompany($bad),
            'intelligence helper' => fn () => $c->intelligence->getCall($bad),
            'intelligence transcript' => fn () => $c->intelligence->getTranscript($bad),
            'intelligence webhook helper' => fn () => $c->intelligence->getAfterCallWebhook($bad),
            'accounts helper (user id)' => fn () => $c->accounts->removeUser('company-1', $bad),
            'accounts helper (company id)' => fn () => $c->accounts->getCustomer($bad),
            'conversations helper' => fn () => $c->conversations->brief($bad),
            'conversations transcript' => fn () => $c->conversations->transcript($bad),
        ];
        foreach ($calls as $name => $call) {
            try {
                $call();
                self::fail("$name accepted '$bad'");
            } catch (InvalidRequestError) {
                self::assertSame(0, $count(), "$name sent a request");
            }
        }
    }

    public function testOrdinaryIdsAreStillAccepted(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer(people: false);
        $ids = ['0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02', 'company-1', 'a_b-C.9', str_repeat('a', 128)];
        foreach ($ids as $id) {
            self::assertTrue(\IntelligenceCloud\Internal\Ids::isPathSafe($id), $id);
        }
        self::assertNotNull($api->client()->accounts->getCustomer($s->companyId()));
    }

    /** @return array<string,array{0:array<string,mixed>}> */
    public static function badDates(): array
    {
        return [
            'day 30 February' => [['day' => '2026-02-30']],
            'day month 13' => [['day' => '2026-13-45']],
            'day with a time' => [['day' => '2026-02-03T10:00:00Z']],
            'since 30 February' => [['since' => '2026-02-30T10:00:00Z']],
            'since hour 25' => [['since' => '2026-11-02T25:00:00Z']],
            'since minute 61' => [['since' => '2026-11-02T10:61:00Z']],
            'since no seconds' => [['since' => '2026-11-02T10:00Z']],
            'since a space' => [['since' => '2026-11-02 10:00:00Z']],
            'since no zone' => [['since' => '2026-11-02T10:00:00']],
            'since offset 25:00' => [['since' => '2026-11-02T10:00:00+25:00']],
            'until 30 February' => [['until' => '2026-02-30T10:00:00Z']],
        ];
    }

    /** @param array<string,mixed> $args */
    #[DataProvider('badDates')]
    public function testABadDateIsRefusedBeforeAnyRequestWithInvalidRequestError(array $args): void
    {
        [$c, $count] = $this->down();
        try {
            $c->conversations->calls(...$args);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertSame(0, $count());
        }
    }

    public function testTheLowLevelDateFiltersAreStrictToo(): void
    {
        [$c, $count] = $this->down();
        foreach (['2026-02-30T10:00:00Z', '2026-11-02T10:00Z'] as $bad) {
            try {
                $c->calls->listCalls(['date_from' => $bad]);
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError) {
                self::assertSame(0, $count());
            }
        }
        try {
            $c->tasks->listTasks(['due_on' => '2026-02-30']);
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError) {
            self::assertSame(0, $count());
        }
    }

    public function testRealDatesAndOffsetsAreAccepted(): void
    {
        $api = new FakeApi();
        $api->seedCalls(1);
        $conv = $api->client(role: 'user')->conversations;
        self::assertIsArray($conv->calls(day: '2024-02-29')); // a leap day
        self::assertIsArray($conv->calls(since: '2026-11-02T10:00:00+05:30', until: '2026-11-03T10:00:00.250Z'));
        self::assertIsArray($conv->openTasks(due: '2026-11-02'));
    }
}
