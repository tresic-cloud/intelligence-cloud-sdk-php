<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Conversations;

use IntelligenceCloud\Client;
use IntelligenceCloud\Conversations\CallBrief;
use IntelligenceCloud\Conversations\Conversations;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Tests\Unit\Support\FakeServer;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use IntelligenceCloud\Webhook\Webhooks;

/** The conversation layer against the in-memory fake API. */
final class ConversationsTest extends TestCase
{
    private const LOC = '0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a02';
    private const MGMT = '0193b6c2-6b29-7a51-b0e4-1c8f3d5e7a03';
    private const CALL = '0193b6d0-1e2f-7a3b-8c4d-5e6f7a8b9c01';
    private const ALERT = '0193b6e1-1e2f-7a3b-8c4d-5e6f7a8b9c02';
    private const SUMMARY = 'Caller asked about a billing question.';

    private FakeServer $api;
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        $this->api = new FakeServer(role: 'frontline_user');
        $a = $this->api;
        $a->meExtra = ['email' => 'jordan.reyes@example.com', 'first_name' => 'Jordan', 'last_name' => 'Reyes',
            'company_id' => FakeServer::newId(), 'location_ids' => [self::LOC]];
        $a->visibleLocations = [['id' => self::LOC, 'location_name' => 'Riverbend - Main'],
            ['id' => self::MGMT, 'location_name' => 'Riverbend Auto Group - Management']];
        $a->callRows = [self::callRow()];
        $a->callDetails[self::CALL] = self::callRow() + [
            'analysis' => [
                'summary' => ['text' => self::SUMMARY, 'key_points' => ['Billed twice'], 'action_items' => ['Refund']],
                'sentiment' => ['overall' => 'negative'], 'topics' => [['name' => 'Billing']],
            ],
            'tasks' => [['id' => FakeServer::newId(), 'title' => 'Call back', 'status' => 'pending', 'due_date' => '2026-11-03']],
            'vcon' => ['recording_url' => 'https://media.example.com/rec?sig=SECRET', 'recording_url_expires_at' => '2026-11-02T18:41:07Z'],
        ];
        $a->alertRows = [['id' => self::ALERT, 'call_id' => self::CALL, 'call_date' => '2026-11-02T16:41:07Z', 'caller_name' => 'Morgan Diaz',
            'caller_number' => '+15555550142', 'callee_name' => 'Jordan Reyes', 'callee_number' => '2102', 'summary' => self::SUMMARY,
            'sentiment' => 'negative', 'sentiment_score' => -46, 'keywords' => ['Upset Customer'], 'topics' => []]];
        $a->taskRows = [['id' => FakeServer::newId(), 'title' => 'Call back', 'status' => 'pending', 'due_date' => '2026-11-03', 'call_id' => self::CALL],
            ['id' => FakeServer::newId(), 'title' => 'Done', 'status' => 'done', 'call_id' => self::CALL]];
        $a->insights = ['stats' => ['total_calls' => 10, 'answered_calls' => 8, 'unanswered_calls' => 2],
            'topic_call_volumes' => [['name' => 'Billing', 'slug' => 'billing', 'call_count' => 4]],
            'trending_topics' => [
                ['name' => 'Billing', 'slug' => 'billing', 'call_count' => 4, 'percentage_change' => 50, 'previous_call_count' => 2, 'trend_data' => []],
                ['name' => 'Hours', 'slug' => 'hours', 'call_count' => 1, 'percentage_change' => -20],
            ]];
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /** @return array<string,mixed> */
    private static function callRow(int $i = 0, array $over = []): array
    {
        return $over + ['id' => $i === 0 ? self::CALL : FakeServer::newId(), 'call_date' => '2026-11-02T16:41:07Z', 'call_type' => 'inbound',
            'status' => 'completed', 'duration' => 284, 'caller_name' => 'Morgan Diaz', 'caller_number' => '+15555550142',
            'callee_name' => 'Jordan Reyes', 'callee_number' => '2102', 'location_id' => self::LOC, 'summary' => self::SUMMARY,
            'sentiment' => 'negative', 'sentiment_score' => -46, 'task_count' => 1];
    }

    private function conv(array $opts = []): Conversations
    {
        return $this->faked($this->api, $opts)->conversations;
    }

    /** @return list<string> */
    private function dataRequests(): array
    {
        return array_values(array_map(fn ($c) => $c[1], array_filter($this->api->calls, fn ($c) => !str_ends_with($c[1], '/me'))));
    }

    public function testCallerNumbersAreMaskedByDefault(): void
    {
        $b = $this->conv()->calls()[0];
        self::assertSame('***0142', $b->callerNumber);
        self::assertSame('2102', $b->calleeNumber);
        self::assertSame('+15555550142', $this->conv(['maskNumbers' => false])->calls()[0]->callerNumber);
        self::assertSame('***0199', Conversations::maskNumber('+1 (555) 555-0199'));
        self::assertNull(Conversations::maskNumber(null));
    }

    public function testBriefPrintsOnlyIdAndTime(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'iclog');
        $old = ini_set('error_log', $log);
        try {
            $c = $this->conv();
            $b = $c->brief(self::CALL);
            self::assertSame("CallBrief(id='" . self::CALL . "', when='2026-11-02T16:41:07+00:00')", (string) $b);
            $a = $c->alert(self::ALERT);
            self::assertSame("AlertBrief(id='" . self::ALERT . "', when='2026-11-02T16:41:07+00:00')", (string) $a);
            ob_start();
            var_dump($b, $a, $c->calls());
            $dump = (string) ob_get_clean();
            foreach ([(string) $b, (string) $a, print_r($b, true), print_r($a, true), print_r($c->calls(), true), $dump, (string) file_get_contents($log)] as $text) {
                self::assertStringNotContainsString(self::SUMMARY, $text);
                self::assertStringNotContainsString('5555550142', $text);
                self::assertStringNotContainsString('Morgan', $text);
            }
        } finally {
            ini_set('error_log', $old === false ? '' : $old);
            unlink($log);
        }
    }

    public function testBriefFields(): void
    {
        $b = $this->conv()->brief(self::CALL);
        self::assertSame(1793637667, $b->when->getTimestamp()); // 2026-11-02T16:41:07Z
        self::assertSame(['inbound', 284, 'Morgan Diaz', '2102'], [$b->direction, $b->durationSeconds, $b->callerName, $b->calleeNumber]);
        self::assertSame(self::SUMMARY, $b->summary);
        self::assertSame(['Billed twice'], $b->keyPoints);
        self::assertSame(['Billing'], $b->topics);
        self::assertSame(['Call back'], array_map(fn ($t) => $t->title, $b->tasks));
        self::assertSame(self::CALL, $b->tasks[0]->callId);
        self::assertSame(['negative', -46, ['Upset Customer']], [$b->sentiment, $b->sentimentScore, $b->alerts]);
    }

    public function testLimitsAreEnforcedBeforeAnyRequest(): void
    {
        $conv = $this->conv();
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $ago = static fn (int $days, int $extra = 0): \DateTimeImmutable => $now->modify(sprintf('-%d seconds', $days * 86400 + $extra));
        $cases = [
            'limit 201' => fn () => $conv->calls(limit: 201),
            'limit 0' => fn () => $conv->calls(limit: 0),
            'window 32 days' => fn () => $conv->calls(since: $ago(32)),
            'until before since' => fn () => $conv->calls(since: $ago(1), until: $ago(2)),
            'day with since' => fn () => $conv->calls(day: '2026-11-02', since: $now),
            'date only' => fn () => $conv->calls(since: '2026-11-01'),
            'number and search' => fn () => $conv->calls(number: '5555550142', search: 'billing'),
            'alerts limit' => fn () => $conv->alerts(limit: 500),
            'alerts window' => fn () => $conv->alerts(since: $ago(40)),
            'alerts status' => fn () => $conv->alerts(status: 'open'),
            'history limit' => fn () => $conv->callerHistory('5555550142', limit: 51),
            'team view window' => fn () => $conv->teamView(self::LOC, since: $ago(31, 1)),
            'topics window' => fn () => $conv->topics(since: $ago(60)),
        ];
        foreach ($cases as $name => $case) {
            try {
                $case();
                self::fail("$name: expected InvalidRequestError");
            } catch (InvalidRequestError) {
                self::assertTrue(true);
            }
        }
        self::assertSame([], $this->dataRequests());
        self::assertNotEmpty($conv->calls(since: $ago(31), until: $now)); // 31 days is allowed
    }

    public function testCallsFollowPagesUpToTheLimit(): void
    {
        $this->api->callRows = array_map(fn ($i) => self::callRow($i), range(0, 259));
        $conv = $this->conv();
        self::assertCount(150, $conv->calls(limit: 150));
        self::assertSame(2, $this->api->count('GET', '/calls'));
        self::assertCount(200, $conv->calls(limit: 200));
    }

    public function testDayWindow(): void
    {
        $this->conv()->calls(day: '2026-11-02', team: self::LOC);
        [, $path] = $this->api->calls[count($this->api->calls) - 1];
        self::assertStringEndsWith('/calls', $path);
    }

    public function testAdministratorLoginGetsWrongLoginError(): void
    {
        $this->api->role = 'reseller_admin';
        $conv = $this->conv();
        $calls = [
            fn () => $conv->calls(), fn () => $conv->me(), fn () => $conv->teams(), fn () => $conv->openTasks(), fn () => $conv->alerts(),
            fn () => $conv->brief(self::CALL), fn () => $conv->transcript(self::CALL), fn () => $conv->callerHistory('5555550142'),
            fn () => $conv->teamView(self::LOC), fn () => $conv->topics(), fn () => $conv->recordingLink(self::CALL),
        ];
        foreach ($calls as $fn) {
            try {
                $fn();
                self::fail('expected WrongLoginError');
            } catch (WrongLoginError $e) {
                self::assertStringContainsString('user login', $e->getMessage());
            }
        }
        self::assertSame([], $this->dataRequests());
    }

    public function testMeAndTeams(): void
    {
        $me = $this->conv()->me();
        self::assertSame('jordan.reyes@example.com', $me->email);
        self::assertSame('Jordan Reyes', $me->name);
        self::assertNull($me->lines);
        self::assertSame([['Riverbend - Main', 'team'], ['Riverbend Auto Group - Management', 'management']], array_map(fn ($t) => [$t->name, $t->kind], $me->teams));
    }

    public function testTranscriptRecordingHistoryTasksAlerts(): void
    {
        $conv = $this->conv();
        self::assertSame('Speaker 1', $conv->transcript(self::CALL)[0]['speaker']);
        $link = $conv->recordingLink(self::CALL);
        self::assertStringStartsWith('https://media.example.com/', $link->url);
        self::assertStringNotContainsString('SECRET', print_r($link, true));
        self::assertSame([self::CALL], array_map(fn ($b) => $b->id, $conv->callerHistory('5555550142')));
        $tasks = $conv->openTasks(team: 'Riverbend - Main');
        self::assertSame(['Call back'], array_map(fn ($t) => $t->title, $tasks));
        self::assertSame(self::CALL, $tasks[0]->callId);
        $alerts = $conv->alerts(since: new \DateTimeImmutable('2026-11-01T00:00:00Z'), until: new \DateTimeImmutable('2026-11-20T00:00:00Z'));
        self::assertSame(['Upset Customer'], $alerts[0]->alerts);
        self::assertSame('***0142', $alerts[0]->callerNumber);
        self::assertNull($alerts[0]->holder);
        $one = $conv->alert(self::ALERT);
        self::assertSame(self::CALL, $one->call->id);
        self::assertSame(['Billed twice'], $one->call->keyPoints);
        self::assertNull($conv->alert(FakeServer::newId()));
    }

    public function testTeamViewAndTopics(): void
    {
        $conv = $this->conv();
        $view = $conv->teamView(self::LOC, day: '2026-11-02');
        self::assertSame(1, $view->counts['total_calls']);
        self::assertSame([self::CALL], array_map(fn ($b) => $b->id, $view->briefs));
        self::assertCount(1, $view->alerts);
        self::assertSame(['Call back'], array_map(fn ($t) => $t->title, $view->openTasks));
        $topics = $conv->topics();
        self::assertSame(['total' => 10, 'answered' => 8, 'unanswered' => 2], $topics->calls);
        self::assertSame(['billing'], array_map(fn ($t) => $t['slug'], $topics->rising));
        self::assertArrayNotHasKey('trend_data', $topics->rising[0]);
    }

    public function testReferenceCarriesTheIdAndItsPage(): void
    {
        $conv = $this->conv();
        $ref = $conv->reference($conv->brief(self::CALL));
        self::assertSame(['call', self::CALL], [$ref->kind, $ref->id]);
        self::assertSame('https://app.intelligence.cloud/after-call-copilot/calls/' . self::CALL, $ref->link);
        self::assertSame('alert', $conv->reference($conv->alert(self::ALERT))->kind);
        self::assertSame(self::CALL, $conv->reference(self::CALL)->id);
    }

    // ------------------------------------------------------------------ First Alert event

    public function testParseFirstAlertEventShapes(): void
    {
        $flat = ['alert_id' => strtoupper(self::ALERT), 'rule_name' => 'Customer Threat', 'location_id' => self::LOC, 'call_id' => self::CALL,
            'timestamp' => '2026-11-02T16:46:12Z'];
        $ev = Conversations::parseFirstAlertEvent(json_encode($flat));
        self::assertSame([strtoupper(self::ALERT), 'Customer Threat', self::LOC, self::CALL], [$ev->alertId, $ev->rule, $ev->locationId, $ev->callId]); // ids are kept as sent
        self::assertSame(1793637972, $ev->timestamp->getTimestamp()); // 2026-11-02T16:46:12Z
        self::assertSame("FirstAlertEvent(alertId='" . strtoupper(self::ALERT) . "', timestamp='2026-11-02T16:46:12+00:00')", (string) $ev);
        self::assertSame($flat, $ev->raw); // the whole payload, as received
        // the payload is not final: any plain id is accepted
        self::assertSame('fa-12345', Conversations::parseFirstAlertEvent('{"alert_id": "fa-12345"}')->alertId);
        $nested = ['alert' => ['id' => self::ALERT], 'rule' => ['name' => 'Upset Customer'], 'location' => ['id' => self::LOC],
            'call' => ['id' => self::CALL, 'caller_number' => '+15555550142'], 'fired_at' => '2026-11-02T16:46:12Z'];
        $ev2 = (new Client(email: 'x@example.com', password: 'pw'))->conversations::parseFirstAlertEvent(json_encode($nested));
        self::assertSame([self::ALERT, 'Upset Customer', self::CALL], [$ev2->alertId, $ev2->rule, $ev2->callId]);
        self::assertStringNotContainsString('5555550142', (string) $ev2 . print_r($ev2, true));
        self::assertNull(Conversations::parseFirstAlertEvent(['id' => self::ALERT])->rule);
    }

    public function testParseFirstAlertEventRefusesBadBodies(): void
    {
        foreach (['not json', '[1]', '{"alert_id": ""}', '{"alert_id": 5}', '{}'] as $bad) {
            try {
                Conversations::parseFirstAlertEvent($bad);
                self::fail("expected WebhookPayloadError for $bad");
            } catch (WebhookPayloadError) {
                self::assertTrue(true);
            }
        }
        $this->expectException(PayloadTooLargeError::class);
        Conversations::parseFirstAlertEvent('{"alert_id": "' . self::ALERT . '", "pad": "' . str_repeat('x', Webhooks::MAX_EVENT_BYTES) . '"}');
    }
}
