<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\FilterError;
use IntelligenceCloud\Exception\InvalidRequestError;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class ErrorsTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testACatchOfTheOldNameMatchesTheNewErrorBeforeAnythingLoadedTheOldName(): void
    {
        try {
            throw new InvalidRequestError('bad input');
        } catch (FilterError $e) {
            self::assertSame(InvalidRequestError::class, $e::class);
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheOldNameStillBuildsAnError(): void
    {
        try {
            throw new FilterError('bad input');
        } catch (InvalidRequestError $e) {
            self::assertSame('bad input', $e->getMessage());
            self::assertInstanceOf(FilterError::class, $e);
        }
    }

    public function testTheVersion(): void
    {
        self::assertSame('0.3.0', Client::VERSION);
    }

    public function testTheDefaultAppAddressAndTheMaskingDefault(): void
    {
        $c = new Client(email: 'a@example.com', password: 'pw');
        self::assertSame('https://app.intelligence.cloud', $c->appUrl);
        self::assertTrue($c->maskNumbers);
        self::assertSame('https://portal.example.com', (new Client(email: 'a@example.com', password: 'pw', appUrl: 'https://portal.example.com/'))->appUrl);
    }

    public function testARecordingLinkShowsItsUrlOnlyThroughTheProperty(): void
    {
        $l = new \IntelligenceCloud\Intelligence\RecordingLink('https://media.example.com/rec?sig=test-secret-sig', new \DateTimeImmutable('2026-11-02T18:41:07Z'));
        self::assertSame('https://media.example.com/rec?sig=test-secret-sig', $l->url);
        ob_start();
        var_dump($l);
        $text = ob_get_clean() . print_r($l, true) . var_export($l, true) . json_encode($l) . serialize($l);
        self::assertStringNotContainsString('test-secret-sig', $text);
        self::assertTrue(isset($l->url));
    }
}
