<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Conversations;

use IntelligenceCloud\Client;
use IntelligenceCloud\Conversations\Conversations;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Tests\Unit\Support\FakeServer;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The conversation-layer regression tests from the 0.2.0 review: masking in names, ids, links, time zones. */
final class ConversationsReviewTest extends TestCase
{
    private FakeServer $api;
    private string $zone;
    private string $cid;
    private string $aid;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        $this->api = new FakeServer(role: 'frontline_user');
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->cid = FakeServer::newId();
        $this->aid = FakeServer::newId();
        $this->api->callRows = [['id' => $this->cid, 'call_date' => $now, 'caller_name' => '+1 555 867 5309', 'caller_number' => '+15558675309',
            'callee_name' => 'WIRELESS 5558675309', 'callee_number' => '5558675309']];
        $this->api->alertRows = [['id' => $this->aid, 'call_id' => $this->cid, 'call_date' => $now, 'caller_name' => 'CALLER 555-867-5309',
            'caller_number' => '+15558675309', 'summary' => 'billing question', 'keywords' => ['Upset Customer']]];
        $this->api->callDetails[$this->cid] = $this->api->callRows[0];
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    private function conv(array $opts = []): Conversations
    {
        return $this->faked($this->api, $opts)->conversations;
    }

    public function testNumbersInsideNamesAreMasked(): void
    {
        $b = $this->conv()->calls()[0];
        self::assertSame(['***5309', 'WIRELESS ***5309', '***5309'], [$b->callerName, $b->calleeName, $b->calleeNumber]);
        self::assertSame('CALLER ***5309', $this->conv()->alerts()[0]->callerName);
        self::assertSame('Suite 1200 Desk', Conversations::maskName('Suite 1200 Desk')); // four digits are kept
        self::assertSame('+1 555 867 5309', $this->conv(['maskNumbers' => false])->calls()[0]->callerName);
    }

    public function testAlertSearchMatchesTextAndAnExactId(): void
    {
        $conv = $this->conv();
        self::assertSame($this->aid, $conv->alert($this->aid)->id); // the spec: search matches an exact lowercase alert id
        self::assertCount(1, $this->faked($this->api)->alerts->listAlerts(['search' => 'billing'])->items);
    }

    public function testAppLinks(): void
    {
        $conv = $this->conv();
        $b = $conv->calls()[0];
        $a = $conv->alerts()[0];
        self::assertSame("https://app.intelligence.cloud/after-call-copilot/calls/{$this->cid}", $b->link);
        self::assertSame("https://app.intelligence.cloud/first-alert-copilot/alerts/{$this->aid}", $a->link);
        self::assertSame($b->link, $conv->reference($b)->link);
        self::assertSame($a->link, $conv->reference($a)->link);
        self::assertSame('call', $conv->reference($this->cid)->kind);
        $custom = $this->conv(['appUrl' => 'https://portal.example.com/']);
        self::assertSame("https://portal.example.com/after-call-copilot/calls/{$this->cid}", $custom->reference($this->cid)->link);
        self::assertStringStartsWith('https://portal.example.com/after-call-copilot/calls/', $custom->calls()[0]->link);
        foreach (['http://portal.example.com', 'portal.example.com', ''] as $bad) {
            try {
                new Client(email: 'x@example.com', password: 'pw', appUrl: $bad);
                self::fail("expected InvalidRequestError for '$bad'");
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertStringNotContainsString('5309', print_r($b, true));
        self::assertStringNotContainsString('billing', print_r($a, true));
    }

    /** @return array<string,array{0:string,1:int}> */
    public static function dayOffsets(): array
    {
        return ['summer' => ['2026-07-01', -4], 'winter' => ['2026-01-15', -5]];
    }

    #[DataProvider('dayOffsets')]
    public function testDayWindowUsesThatDatesOffset(string $day, int $offsetHours): void
    {
        date_default_timezone_set('America/New_York');
        [$start, $end] = $this->conv()->window($day, null, null);
        self::assertSame($offsetHours * 3600, $start->getOffset());
        self::assertSame('00:00', $start->format('H:i'));
        self::assertSame($start->getTimestamp() + 86400 - 1, $end->getTimestamp());
    }

    public function testDayWindowAcrossAClockChange(): void
    {
        date_default_timezone_set('America/New_York');
        [$start, $end] = $this->conv()->window('2026-03-08', null, null); // clocks go forward: a 23-hour day
        self::assertSame('23:59:59', $end->format('H:i:s'));
        self::assertSame(23 * 3600 - 1, $end->getTimestamp() - $start->getTimestamp());
        [$start, $end] = $this->conv()->window('2026-11-01', null, null); // clocks go back: a 25-hour day
        self::assertSame('23:59:59', $end->format('H:i:s'));
        self::assertSame(25 * 3600 - 1, $end->getTimestamp() - $start->getTimestamp());
    }

    public function testTodayIsWorkedOutPerDateInTheDefaultZone(): void
    {
        date_default_timezone_set('America/New_York');
        // "now" is the next morning in UTC but still the previous evening in New York
        $until = new \DateTimeImmutable('2026-03-09T03:30:00Z');
        [$start, $end] = $this->conv()->window(null, null, $until);
        self::assertSame('2026-03-08 00:00:00', $start->format('Y-m-d H:i:s'));
        self::assertSame(-5 * 3600, $start->getOffset());
        self::assertSame($until->getTimestamp(), $end->getTimestamp());
    }

    public function testADayGivenAsADateTimeKeepsItsOwnZone(): void
    {
        date_default_timezone_set('UTC');
        $day = new \DateTimeImmutable('2026-07-01 15:00:00', new \DateTimeZone('America/New_York'));
        [$start, $end] = $this->conv()->window($day, null, null);
        self::assertSame(-4 * 3600, $start->getOffset());
        self::assertSame('2026-07-01 00:00:00', $start->format('Y-m-d H:i:s'));
        self::assertSame('2026-07-01 23:59:59', $end->format('Y-m-d H:i:s'));
    }
}
