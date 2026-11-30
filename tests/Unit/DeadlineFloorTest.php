<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use GuzzleHttp\Psr7\Response;
use IntelligenceCloud\Exception\NetworkError;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use Psr\Http\Message\RequestInterface;

/** Guzzle turns a timeout under a millisecond into 0 (no timeout): the deadline must never produce one. */
final class DeadlineFloorTest extends TestCase
{
    private function clockAt(float ...$readings): \Closure
    {
        $i = 0;
        return static function () use (&$i, $readings): float {
            return $readings[min($i++, count($readings) - 1)];
        };
    }

    public function testUnderFiveMillisecondsLeftStopsWithoutSending(): void
    {
        $sent = 0;
        // the deadline starts at 0 and ends at 0.1; every later reading says 0.0985, so 1.5 ms are left
        $c = $this->handled(function (RequestInterface $r) use (&$sent) {
            $sent++;
            return new Response(200, [], '{}');
        }, ['deadline' => 0.1, 'clock' => $this->clockAt(0.0, 0.0985)]);
        try {
            $c->login();
            self::fail('expected NetworkError');
        } catch (NetworkError $e) {
            self::assertSame('timeout', $e->kind);
            self::assertFalse($e->requestSent);
        }
        self::assertSame(0, $sent);
    }

    public function testWithAFewMillisecondsLeftTheTimeoutsAreAtLeastOneMillisecond(): void
    {
        $seen = [];
        $c = $this->handled(function (RequestInterface $r, int $n, array $o) use (&$seen) {
            $seen = ['timeout' => $o['timeout'], 'connect' => $o['connect_timeout']];
            return new Response(401, [], '{}');
        }, ['deadline' => 0.1, 'clock' => $this->clockAt(0.0, 0.094), 'maxRetries' => 0]);
        try {
            $c->login();
        } catch (\Throwable) {
        }
        self::assertGreaterThanOrEqual(0.001, $seen['timeout']);
        self::assertLessThan(0.0061, $seen['timeout']);
        self::assertGreaterThanOrEqual(0.001, $seen['connect']);
    }
}
