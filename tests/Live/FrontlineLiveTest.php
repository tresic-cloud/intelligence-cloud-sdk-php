<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Live;

use IntelligenceCloud\Client;
use IntelligenceCloud\Conversations\AlertBrief;
use IntelligenceCloud\Conversations\CallBrief;
use IntelligenceCloud\Conversations\TaskBrief;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\FrontlineRequiredError;

/** Read-only checks with a frontline data login. Shapes and counts only. */
final class FrontlineLiveTest extends LiveTestCase
{
    private const CALL_KEYS = ['id', 'location_id', 'call_date', 'caller_timezone', 'caller_name', 'caller_number', 'callee_name', 'callee_number',
        'call_type', 'status', 'sentiment', 'sentiment_score', 'sentiment_label', 'summary', 'top_highlight', 'highlights', 'duration', 'leg_count',
        'task_count', 'completed_task_count'];

    public function testWhoamiIsFrontline(): void
    {
        $me = self::frontline()->intelligence->requireFrontline();
        self::assertSame('frontline_user', $me['role']);
        self::assertOnlyKeys($me, ['id', 'email', 'first_name', 'last_name', 'display_name', 'user_type', 'role', 'status', 'scopes',
            'reseller_id', 'company_id', 'location_ids', 'enabled_products', 'mfa_available'], '/me');
        foreach (array_keys($me) as $k) {
            self::assertStringEndsNotWith('_enabled', $k);
        }
    }

    public function testAdminLoginIsRefusedForConversationData(): void
    {
        $this->expectException(FrontlineRequiredError::class);
        self::admin()->intelligence->searchCalls(limit: 1);
    }

    public function testVisibleLocations(): void
    {
        $page = self::frontline()->account->listVisibleLocations(['limit' => 5]);
        self::assertNotEmpty($page->items);
        self::assertArrayHasKey('location_name', $page->items[0]);
    }

    public function testSearchCallsAndPaging(): void
    {
        $ic = self::frontline();
        $page = $ic->intelligence->searchCalls(dateFrom: new \DateTimeImmutable('-7 days'), limit: 5);
        self::assertLessThanOrEqual(5, count($page));
        self::assertIsArray($page->summary);
        self::assertArrayHasKey('total_calls', $page->summary);
        if ($page->items === []) {
            self::markTestIncomplete('No calls in the last 7 days for this login.');
        }
        self::assertOnlyKeys($page->items[0], self::CALL_KEYS, 'call list row');

        $ids = [];
        foreach ($ic->intelligence->iterCalls(dateFrom: new \DateTimeImmutable('-7 days'), status: 'completed') as $row) {
            $ids[] = $row['id'];
            if (count($ids) >= 150) {
                break; // two pages of 100 is enough to prove cursor paging
            }
        }
        self::assertSame(count($ids), count(array_unique($ids)), 'paging returned duplicates');
    }

    public function testCallDetailTranscriptAndRecording(): void
    {
        $ic = self::frontline();
        $page = $ic->calls->listCalls(['status' => 'completed', 'limit' => 1]);
        if ($page->items === []) {
            self::markTestIncomplete('No completed calls in the default window.');
        }
        $id = $page->items[0]['id'];
        $detail = $ic->intelligence->getCall($id);
        self::assertSame($id, $detail['id']);
        self::assertArrayNotHasKey('vcon', $detail);
        $raw = $ic->calls->getCall($id)['data'];
        if (isset($raw['vcon'])) {
            self::assertSame([], array_values(array_diff(array_keys($raw['vcon']), ['recording_url', 'recording_url_expires_at', 'recording_mime_type'])));
        }
        self::assertArrayNotHasKey('overall_confidence', $detail);
        self::assertArrayNotHasKey('subject', $detail);

        $lines = $ic->intelligence->getTranscript($id);
        self::assertIsArray($lines);
        if ($lines !== []) {
            self::assertOnlyKeys($lines[0], ['time', 'speaker', 'name', 'text'], 'transcript line');
            self::assertMatchesRegularExpression('/^Speaker \d+$/', (string) $lines[0]['speaker']);
        }

        $rec = $ic->intelligence->getRecordingUrl($id);
        if ($rec !== null) {
            self::assertTrue(str_starts_with($rec->url, 'https://'), 'recording link is https');
            self::assertNotNull($rec->expiresAt);
        }
    }

    public function testAlertsAndGetAlert(): void
    {
        $ic = self::frontline();
        $page = $ic->intelligence->searchAlerts(dateFrom: new \DateTimeImmutable('-30 days'), limit: 5);
        self::assertArrayHasKey('total', $page->summary ?? []);
        if ($page->items === []) {
            self::markTestIncomplete('No alerts in 30 days.');
        }
        $a = $page->items[0];
        self::assertOnlyKeys($a, ['id', 'call_id', 'call_date', 'caller_timezone', 'caller_name', 'caller_number', 'callee_name', 'callee_number',
            'summary', 'sentiment', 'sentiment_score', 'sentiment_label', 'keywords', 'topics'], 'alert row');
        $one = $ic->intelligence->getAlert(strtoupper($a['id']));
        self::assertNotNull($one);
        self::assertSame($a['id'], $one['id']);

        $rule = $a['keywords'][0] ?? null;
        if (is_string($rule)) {
            $byRule = $ic->intelligence->searchAlerts(alertName: $rule, dateFrom: new \DateTimeImmutable('-30 days'), limit: 10);
            foreach ($byRule->items as $row) {
                self::assertContains($rule, $row['keywords']);
            }
        }
        $dash = $ic->intelligence->getAlertsDashboard(dateFrom: new \DateTimeImmutable('-7 days'));
        self::assertArrayHasKey('kpis', $dash);
    }

    public function testTasksAndInsights(): void
    {
        $ic = self::frontline();
        $tasks = $ic->intelligence->listTasks(status: 'open', dateFrom: new \DateTimeImmutable('-30 days'), limit: 5);
        self::assertIsArray($tasks->summary);
        self::assertArrayHasKey('total', $tasks->summary);

        $dash = $ic->intelligence->getInsightsDashboard(new \DateTimeImmutable('-7 days'), new \DateTimeImmutable('now'), 3);
        self::assertArrayHasKey('stats', $dash);
        $slug = $dash['topic_call_volumes'][0]['slug'] ?? null;
        if (is_string($slug)) {
            $calls = $ic->intelligence->listTopicCalls($slug, sentiment: 'negative', limit: 3);
            self::assertLessThanOrEqual(3, count($calls));
        }
    }

    public function testFiltersAreCheckedBeforeSending(): void
    {
        $this->expectException(InvalidRequestError::class);
        self::frontline()->calls->listCalls(['call_type' => 'inbound']);
    }

    // ------------------------------------------------------------ conversation layer on the login's own data
    //
    // This runs against a real customer's data. It never prints, logs or writes a value, and every
    // assertion is a boolean with a fixed label, so a failure reports the label and no call content.

    private const APP = 'https://app.intelligence.cloud';

    /** No run of five or more digits is left in a name or number field. */
    private static function masked(?string ...$values): bool
    {
        foreach ($values as $v) {
            if ($v !== null && preg_match('/\p{Nd}{5,}/u', $v) === 1) {
                return false;
            }
        }
        return true;
    }

    private static function briefOk(mixed $b): void
    {
        self::assertTrue($b instanceof CallBrief && $b->id !== '', 'brief is a CallBrief with an id');
        self::assertTrue(self::masked($b->callerNumber, $b->calleeNumber, $b->callerName, $b->calleeName), 'brief has no unmasked long digit run');
        self::assertTrue($b->link === self::APP . '/after-call-copilot/calls/' . rawurlencode($b->id), 'brief link is the app page');
        self::assertTrue(str_starts_with((string) $b, 'CallBrief(id=') && ($b->summary === null || !str_contains((string) $b, $b->summary)), 'brief string form shows no content');
        foreach ([...$b->keyPoints, ...$b->topics, ...$b->alerts] as $x) {
            self::assertTrue(is_string($x), 'brief text lists hold strings');
        }
        foreach ($b->tasks as $t) {
            self::assertTrue($t instanceof TaskBrief, 'brief tasks are TaskBriefs');
        }
    }

    private static function alertOk(mixed $a): void
    {
        self::assertTrue($a instanceof AlertBrief && $a->id !== '', 'alert is an AlertBrief with an id');
        self::assertTrue(self::masked($a->callerNumber, $a->calleeNumber, $a->callerName, $a->calleeName), 'alert has no unmasked long digit run');
        self::assertTrue($a->link === self::APP . '/first-alert-copilot/alerts/' . rawurlencode($a->id), 'alert link is the app page');
        foreach ([...$a->alerts, ...$a->topics] as $x) {
            self::assertTrue(is_string($x), 'alert text lists hold strings');
        }
        self::assertTrue($a->holder === null, 'alert holder is not published');
    }

    /**
     * Every conversation helper against the login's own data. Compares types, counts, masking and
     * links only. Returns false when the login has no calls in the last 7 days.
     */
    public static function conversationLayerChecks(Client $ic): bool
    {
        $conv = $ic->conversations;
        $steps = []; // step name => a count or a fixed word: printed at the end, never any content
        $now = new \DateTimeImmutable('now');
        $ago = static fn (int $days): \DateTimeImmutable => $now->modify("-{$days} days");
        $teams = $conv->teams();
        $me = $conv->me();
        self::assertTrue($me->userId !== '' && $me->lines === null, 'me has an id and no readable lines');
        foreach ($teams as $t) {
            self::assertTrue($t->locationId !== '' && $t->name !== '', 'team has an id and a name');
        }

        $briefs = $conv->calls(since: $ago(7), limit: 10);
        self::assertTrue(count($briefs) <= 10, 'calls respects the limit');
        foreach ($briefs as $b) {
            self::assertTrue($b instanceof CallBrief, 'calls returns CallBriefs');
            self::briefOk($b);
            self::assertTrue($b->keyPoints === [] && $b->tasks === [], 'list results carry the summary fields only');
        }
        $steps['teams'] = count($teams);
        $steps['calls'] = count($briefs);
        if ($briefs === []) {
            fwrite(STDERR, "\nsteps: teams: " . count($teams) . ", calls: 0\n");
            return false;
        }
        $whens = array_map(static fn (CallBrief $b) => $b->when->getTimestamp(), array_values(array_filter($briefs, static fn (CallBrief $b) => $b->when !== null)));
        $sorted = $whens;
        rsort($sorted);
        self::assertTrue($whens === $sorted, 'calls are newest first');

        // open a call the list says has tasks or a summary, so the detail mapping is exercised
        $chosen = $briefs[0];
        $why = 'first';
        foreach ($briefs as $b) {
            if ($b->taskCount > 0) {
                [$chosen, $why] = [$b, 'with tasks'];
                break;
            }
        }
        if ($why === 'first') {
            foreach ($briefs as $b) {
                if ($b->summary !== null && $b->summary !== '') {
                    [$chosen, $why] = [$b, 'with summary'];
                    break;
                }
            }
        }
        $steps['brief chosen'] = $why;
        $first = $conv->brief($chosen->id);
        self::briefOk($first);
        self::assertTrue($first->id === $chosen->id, 'brief is the call asked for');
        self::assertTrue($why !== 'with tasks' || count($first->tasks) >= 1, 'a call the list says has tasks carries at least one task');
        $steps['brief'] = 'ran';
        $steps['brief key points'] = count($first->keyPoints);
        $steps['brief tasks'] = count($first->tasks);
        $steps['brief topics'] = count($first->topics);
        $steps['brief alerts'] = count($first->alerts);
        $ref = $conv->reference($first);
        self::assertTrue($ref->kind === 'call' && $ref->id === $first->id && $ref->link === $first->link, 'call reference carries the id and link');
        $transcript = $conv->transcript($first->id);
        foreach ($transcript as $seg) {
            self::assertTrue(is_array($seg) && array_diff(array_keys($seg), ['time', 'speaker', 'name', 'text']) === [], 'transcript segments carry only the published fields');
        }
        $steps['transcript segments'] = count($transcript);
        $link = $conv->recordingLink($first->id);
        $steps['recording link'] = $link === null ? 'none' : 'ran';
        self::assertTrue($link === null || (str_starts_with($link->url, 'https://')
            && !str_contains(print_r($link, true), $link->url) && !str_contains(var_export($link, true), $link->url)), 'recording link is https and not printed');

        // caller history needs a full number: read one with the lower-level helper and keep it in memory only
        $raw = $ic->intelligence->searchCalls(dateFrom: $ago(7), limit: 10)->items;
        $number = null;
        foreach ($raw as $row) {
            if (preg_match('/\p{Nd}{5,}/u', (string) ($row['caller_number'] ?? '')) === 1) {
                $number = $row['caller_number'];
                break;
            }
        }
        if ($number !== null) {
            $history = $conv->callerHistory($number, limit: 3);
            self::assertTrue(count($history) <= 3, 'caller history respects the limit');
            foreach ($history as $b) {
                self::briefOk($b);
            }
        }
        $steps['caller history'] = $number !== null ? count($history) : 'no full number found';
        unset($number, $raw);

        $alerts = $conv->alerts(since: $ago(14), limit: 10);
        self::assertTrue(count($alerts) <= 10, 'alerts respects the limit');
        foreach ($alerts as $a) {
            self::alertOk($a);
        }
        $steps['alerts'] = count($alerts);
        $steps['alert by id'] = 'no alerts';
        if ($alerts !== []) {
            $one = $conv->alert($alerts[0]->id);
            self::assertTrue($one !== null && $one->id === $alerts[0]->id, 'alert is the alert asked for');
            self::alertOk($one);
            if ($one->call !== null) {
                self::briefOk($one->call);
            }
            $steps['alert by id'] = $one->call !== null ? 'ran, with call' : 'ran, no call';
            $ref = $conv->reference($one);
            self::assertTrue($ref->kind === 'alert' && $ref->id === $one->id && $ref->link === $one->link, 'alert reference carries the id and link');
        }
        $refused = false;
        try {
            $conv->alerts(status: 'open'); // the API has no status filter
        } catch (InvalidRequestError) {
            $refused = true;
        }
        self::assertTrue($refused, 'alerts refuses a status');

        $tasks = $conv->openTasks();
        self::assertTrue(count($tasks) <= 200, 'open tasks respects the cap');
        foreach ($tasks as $t) {
            self::assertTrue($t instanceof TaskBrief && $t->id !== '', 'open tasks are TaskBriefs with an id');
        }

        $steps['open tasks'] = count($tasks);
        $steps['team view'] = 'no teams';
        $own = array_slice(array_values(array_filter($teams, static fn ($t) => $t->kind === 'team')), 0, 5);
        $tried = 0;
        foreach ($own as $team) {
            $tried++;
            $view = $conv->teamView($team, since: $ago(2));
            self::assertTrue($view->team === $team->locationId, 'team view is the team asked for');
            foreach ($view->counts as $v) {
                self::assertTrue(is_int($v), 'team view counts are integers');
            }
            foreach ($view->briefs as $b) {
                self::briefOk($b);
            }
            foreach ($view->alerts as $a) {
                self::alertOk($a);
            }
            $steps['team view'] = sprintf('ran, %d briefs, %d alerts, %d tried', count($view->briefs), count($view->alerts), $tried);
            if ($view->briefs !== []) {
                break;
            }
        }

        try {
            $topics = $conv->topics(since: $ago(7));
            foreach ($topics->calls as $v) {
                self::assertTrue(is_int($v), 'topic call counts are integers');
            }
            foreach ($topics->topics as $t) {
                self::assertTrue(isset($t['name'], $t['call_count']), 'topics carry a name and a count');
            }
            $steps['topics'] = sprintf('ran, %d topics, %d rising', count($topics->topics), count($topics->rising));
        } catch (ApiError $e) { // the login has no Insights Hub access
            self::assertTrue(in_array($e->status, [403, 404], true), 'topics without access answers 403 or 404');
            $steps['topics'] = sprintf('refused (%d)', $e->status);
        }

        $bad = [
            fn () => $conv->calls(since: $ago(40)),
            fn () => $conv->calls(limit: 201),
            fn () => $conv->calls(day: $now->format('Y-m-d'), since: $now),
        ];
        foreach ($bad as $call) {
            $refused = false;
            try {
                $call();
            } catch (InvalidRequestError) {
                $refused = true;
            }
            self::assertTrue($refused, 'calls refuses a window over 31 days, a limit over 200, and day with since');
        }
        $steps['refused inputs'] = count($bad) + 1; // the three above and the alert status
        fwrite(STDERR, "\nsteps: " . implode(', ', array_map(static fn ($k, $v) => "$k: $v", array_keys($steps), $steps)) . "\n");
        return true;
    }

    public function testConversationLayerOnRealData(): void
    {
        if (!self::conversationLayerChecks(self::frontline())) {
            self::markTestIncomplete('No calls in the last 7 days for this login.');
        }
    }
}
