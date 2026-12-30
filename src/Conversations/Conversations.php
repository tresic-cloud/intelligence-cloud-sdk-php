<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

use IntelligenceCloud\Client;
use IntelligenceCloud\Internal\Text;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Intelligence\Intelligence;
use IntelligenceCloud\Intelligence\RecordingLink;
use IntelligenceCloud\Internal\Dates;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Page;
use IntelligenceCloud\Webhook\FirstAlertEvent;
use IntelligenceCloud\Webhook\Webhooks;

/**
 * The conversation layer: what a signed-in person does with their own calls, tasks and alerts
 * (`$ic->conversations`).
 *
 * Use the person's own API key (a user login; their email and password also work, deprecated). The
 * platform decides what each call returns: a Base User gets their own calls, a Base Manager their
 * teams'. An administrator login or key throws WrongLoginError.
 *
 * Careful defaults: caller numbers are shown as their last four digits unless the client was
 * created with `maskNumbers: false` (digit runs of five or more inside name fields are masked
 * too); windows are at most 31 days; lists are capped (`limit`); the debug form of a brief shows
 * only its id and time; nothing here writes call content to logs. There is no helper that walks
 * every call: for a bounded daily job use `$ic->intelligence->iterCalls`.
 *
 * "Today", and the day of a date, are worked out in the default time zone
 * (`date_default_timezone_get()`), with that date's own offset.
 */
final class Conversations
{
    public const MAX_WINDOW_DAYS = 31;
    public const MAX_LIMIT = 200;
    public const MAX_HISTORY = 50;
    private const PAGE = 100; // the API's largest page
    private const RFC3339 = '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/';

    /** @var array<string,mixed>|null */
    private ?array $me = null;

    public function __construct(private readonly Client $c)
    {
    }

    // ================================================================== masking

    /** "***" and the last four digits. Extensions (four digits or fewer) are shown as they are. */
    public static function maskNumber(?string $number): ?string
    {
        if ($number === null || $number === '') {
            return $number;
        }
        if (preg_match('//u', $number) !== 1) {
            return '***'; // not valid UTF-8: show nothing of it
        }
        $digits = (string) preg_replace('/\P{Nd}+/u', '', $number);
        return Text::length($digits) <= 4 ? $number : '***' . Text::tail($digits, 4);
    }

    /** A name with any phone number in it (five or more digits) shown as "***" and its last four. */
    public static function maskName(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return $name;
        }
        if (preg_match('//u', $name) !== 1) {
            return '***';
        }
        return preg_replace_callback('/\+?\p{Nd}[\p{Nd}\s().-]*\p{Nd}/u', static function (array $m): string {
            $digits = (string) preg_replace('/\P{Nd}+/u', '', $m[0]);
            return Text::length($digits) >= 5 ? '***' . Text::tail($digits, 4) : $m[0];
        }, $name);
    }

    private function mask(?string $number): ?string
    {
        return $this->c->maskNumbers ? self::maskNumber($number) : $number;
    }

    private function maskNm(?string $name): ?string
    {
        return $this->c->maskNumbers ? self::maskName($name) : $name;
    }

    // ================================================================== plumbing

    /** @return array<string,mixed> */
    private function requireUser(): array
    {
        $this->me ??= Client::unwrap($this->c->account->getMe()) ?? [];
        $role = $this->me['role'] ?? null;
        if ($role !== 'frontline_user') {
            throw new WrongLoginError(is_string($role) ? $role : null, 'user');
        }
        return $this->me;
    }

    private function link(string $kind, string $id): ?string
    {
        if (!Ids::isPlain($id)) {
            return null; // only plain ids go into an app link
        }
        $page = $kind === 'call' ? 'after-call-copilot/calls' : 'first-alert-copilot/alerts';
        return sprintf('%s/%s/%s', $this->c->appUrl, $page, rawurlencode($id));
    }

    private static function id(string $value, string $name): string
    {
        if ($value === '' || Text::length($value) > 200) {
            throw new InvalidRequestError($name . ': a non-empty id of at most 200 characters');
        }
        return Ids::requirePath($value, $name); // surrounding whitespace is refused, not trimmed
    }

    private static function checkTeam(TeamRef|string|null $team): void
    {
        if (is_string($team) && trim($team) === '') {
            throw new InvalidRequestError('team: a TeamRef, a location id or a team name');
        }
    }

    /** A date or "YYYY-MM-DD", the same on every PHP version. */
    private static function checkDue(\DateTimeInterface|string|null $due): void
    {
        if ($due === null || $due instanceof \DateTimeInterface) {
            return;
        }
        if (Dates::parseDate($due) !== null) {
            return;
        }
        throw new InvalidRequestError('due: a date (YYYY-MM-DD)');
    }

    private static function limit(int $limit, int $top): int
    {
        if ($limit < 1 || $limit > $top) {
            throw new InvalidRequestError(sprintf('limit: 1 to %d', $top));
        }
        return $limit;
    }

    private static function when(\DateTimeInterface|string $value, string $name): \DateTimeImmutable
    {
        if (is_string($value)) {
            $dt = Dates::parseTimestamp(trim($value));
            if ($dt === null) {
                throw new InvalidRequestError($name . ': an RFC 3339 date-time with a time zone that exists (2026-11-02T16:41:07Z)');
            }
            return $dt;
        }
        return \DateTimeImmutable::createFromInterface($value);
    }

    private static function midnight(\DateTimeImmutable $date, \DateTimeZone $tz): \DateTimeImmutable
    {
        return new \DateTimeImmutable($date->format('Y-m-d') . ' 00:00:00', $tz);
    }

    private static function defaultZone(): \DateTimeZone
    {
        return new \DateTimeZone(date_default_timezone_get());
    }

    /**
     * [start, end]. Default: today (default time zone), or the last `$defaultDays` days. At most 31 days.
     *
     * A string `$day` is a calendar date (YYYY-MM-DD) in the default time zone; a DateTimeInterface
     * is its own calendar date in its own time zone. Either way the day runs from 00:00 to 23:59:59
     * with the offset each end has on that date, so a clock-change day is 23 or 25 hours long.
     *
     * @internal
     * @return array{0:\DateTimeImmutable,1:\DateTimeImmutable}
     */
    public function window(\DateTimeInterface|string|null $day, \DateTimeInterface|string|null $since, \DateTimeInterface|string|null $until, ?int $defaultDays = null): array
    {
        if ($day !== null && ($since !== null || $until !== null)) {
            throw new InvalidRequestError('Pass day, or since and until, not both');
        }
        if ($day !== null) {
            if (is_string($day)) {
                $tz = self::defaultZone();
                $d = Dates::parseDate($day, $tz);
                if ($d === null) {
                    throw new InvalidRequestError('day: a date that exists (YYYY-MM-DD)');
                }
            } else {
                $d = \DateTimeImmutable::createFromInterface($day);
                $tz = $d->getTimezone();
            }
            $start = self::midnight($d, $tz);
            $next = self::midnight($d->modify('+1 day'), $tz);
            return [$start, $next->setTimestamp($next->getTimestamp() - 1)];
        }
        $zone = self::defaultZone();
        $end = $until !== null ? self::when($until, 'until') : new \DateTimeImmutable('now', $zone);
        if ($since !== null) {
            $start = self::when($since, 'since');
        } elseif ($defaultDays) {
            $start = $end->modify(sprintf('-%d seconds', $defaultDays * 86400));
        } else {
            $start = self::midnight($end->setTimezone($zone), $zone);
        }
        $span = (float) $end->format('U.u') - (float) $start->format('U.u');
        if ($span <= 0) {
            throw new InvalidRequestError('until: must be after since');
        }
        if ($span > self::MAX_WINDOW_DAYS * 86400) {
            throw new InvalidRequestError(sprintf('since and until: the window is at most %d days', self::MAX_WINDOW_DAYS));
        }
        return [$start, $end];
    }

    private function teamId(TeamRef|string|null $team): ?string
    {
        if ($team === null) {
            return null;
        }
        if ($team instanceof TeamRef) {
            return $team->locationId;
        }
        if (Ids::isUuid(trim($team))) {
            return strtolower(trim($team));
        }
        foreach ($this->teams() as $t) {
            if ($t->name === $team) {
                return $t->locationId;
            }
        }
        throw new InvalidRequestError(sprintf('Unknown team "%s": use a TeamRef, its location id or its name', $team));
    }

    /**
     * @param \Closure(int,?string):Page $fetch
     * @return list<array<string,mixed>>
     */
    private function pages(\Closure $fetch, int $limit): array
    {
        $out = [];
        $cursor = null;
        while (count($out) < $limit) {
            $page = $fetch(min(self::PAGE, $limit - count($out)), $cursor);
            array_push($out, ...$page->items);
            if (!$page->hasMore || !$page->nextCursor) {
                break;
            }
            $cursor = $page->nextCursor;
        }
        return array_slice($out, 0, $limit);
    }

    private static function parseTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return new \DateTimeImmutable($value . 'T00:00:00Z'); // a date alone is midnight UTC
            }
            // An offset in the text wins; text without one is taken as UTC.
            return new \DateTimeImmutable(preg_replace('/z$/', 'Z', $value) ?? $value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }

    private static function int(mixed $v): ?int
    {
        return is_int($v) ? $v : null;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed> constructor arguments for CallBrief
     */
    private function briefFields(array $row): array
    {
        $id = (string) ($row['id'] ?? '');
        return [
            'id' => $id,
            'when' => self::parseTime($row['call_date'] ?? null),
            'direction' => self::str($row['call_type'] ?? null),
            'status' => self::str($row['status'] ?? null),
            'durationSeconds' => self::int($row['duration'] ?? null),
            'callerName' => $this->maskNm(self::str($row['caller_name'] ?? null)),
            'callerNumber' => $this->mask(self::str($row['caller_number'] ?? null)),
            'calleeName' => $this->maskNm(self::str($row['callee_name'] ?? null)),
            'calleeNumber' => $this->mask(self::str($row['callee_number'] ?? null)),
            'summary' => self::str($row['summary'] ?? null),
            'taskCount' => self::int($row['task_count'] ?? null),
            'sentiment' => self::str($row['sentiment'] ?? null) ?: self::str($row['sentiment_label'] ?? null),
            'sentimentScore' => self::int($row['sentiment_score'] ?? null),
            'locationId' => self::str($row['location_id'] ?? null),
            'link' => $this->link('call', $id),
        ];
    }

    /** @param array<string,mixed> $row */
    private function briefFromRow(array $row): CallBrief
    {
        return new CallBrief(...$this->briefFields($row));
    }

    /** @param array<string,mixed> $row */
    private function alertFromRow(array $row): AlertBrief
    {
        $id = (string) ($row['id'] ?? '');
        return new AlertBrief(
            id: $id,
            callId: self::str($row['call_id'] ?? null),
            when: self::parseTime($row['call_date'] ?? null),
            alerts: array_values($row['keywords'] ?? []),
            callerName: $this->maskNm(self::str($row['caller_name'] ?? null)),
            callerNumber: $this->mask(self::str($row['caller_number'] ?? null)),
            calleeName: $this->maskNm(self::str($row['callee_name'] ?? null)),
            calleeNumber: $this->mask(self::str($row['callee_number'] ?? null)),
            summary: self::str($row['summary'] ?? null),
            sentiment: self::str($row['sentiment'] ?? null) ?: self::str($row['sentiment_label'] ?? null),
            sentimentScore: self::int($row['sentiment_score'] ?? null),
            topics: array_values($row['topics'] ?? []),
            link: $this->link('alert', $id),
        );
    }

    /** @param array<string,mixed> $row */
    private static function taskFromRow(array $row): TaskBrief
    {
        return new TaskBrief((string) ($row['id'] ?? ''), self::str($row['title'] ?? null), self::str($row['status'] ?? null), self::str($row['due_date'] ?? null), self::str($row['call_id'] ?? null), self::str($row['description'] ?? null));
    }

    // ================================================================== who

    /** Who is signed in, and their teams. (Their own lines are not readable with a user login yet.) */
    public function me(): Me
    {
        $me = $this->requireUser();
        $name = $me['display_name'] ?? null;
        if (!is_string($name) || $name === '') {
            $parts = array_filter([$me['first_name'] ?? null, $me['last_name'] ?? null], static fn ($x) => is_string($x) && $x !== '');
            $name = $parts !== [] ? implode(' ', $parts) : null;
        }
        return new Me((string) ($me['id'] ?? ''), self::str($me['email'] ?? null), $name, self::str($me['role'] ?? null), self::str($me['company_id'] ?? null), $this->teams());
    }

    /**
     * The teams this person can see: those with `kind === 'team'` first, in name order, then Management
     * (`kind === 'management'`) last. Pick "my team" by `kind === 'team'`.
     *
     * @return list<TeamRef>
     */
    public function teams(): array
    {
        $this->requireUser();
        $out = [];
        foreach ($this->c->account->iterVisibleLocations() as $loc) {
            $name = (string) ($loc['location_name'] ?? '');
            $out[] = new TeamRef((string) ($loc['id'] ?? ''), $name, str_ends_with($name, ' - Management') ? 'management' : 'team');
        }
        usort($out, static fn (TeamRef $a, TeamRef $b) => [$a->kind !== 'team', $a->name] <=> [$b->kind !== 'team', $b->name]);
        return $out;
    }

    // ================================================================== calls

    /**
     * Calls, newest first, as briefs. Default: today. The window is at most 31 days and `$limit`
     * at most 200. `$number` and `$search` share the API's one search field: pass one or the other.
     *
     * @return list<CallBrief>
     */
    public function calls(
        \DateTimeInterface|string|null $day = null,
        \DateTimeInterface|string|null $since = null,
        \DateTimeInterface|string|null $until = null,
        TeamRef|string|null $team = null,
        ?string $number = null,
        ?string $search = null,
        int $limit = 50,
    ): array {
        $limit = self::limit($limit, self::MAX_LIMIT);
        [$start, $end] = $this->window($day, $since, $until);
        $term = Intelligence::searchTerm($number, $search, 'number', 'search');
        self::checkTeam($team);
        $this->requireUser();
        $lid = $this->teamId($team);
        $rows = $this->pages(fn (int $n, ?string $cur) => $this->c->calls->listCalls([
            'date_from' => $start, 'date_to' => $end, 'search' => $term, 'location_id' => $lid, 'limit' => $n, 'cursor' => $cur,
        ]), $limit);
        return array_map($this->briefFromRow(...), $rows);
    }

    /**
     * One call: when, direction, parties, summary, key points, tasks, sentiment, topics and the
     * alerts it raised. No transcript and no recording.
     */
    public function brief(string $callId): CallBrief
    {
        $callId = self::id($callId, 'callId');
        $this->requireUser();
        $data = Client::unwrap($this->c->calls->getCall($callId)) ?? [];
        $f = $this->briefFields($data);
        $analysis = $data['analysis'] ?? [];
        $summ = $analysis['summary'] ?? [];
        $f['summary'] = $f['summary'] ?: self::str($summ['text'] ?? null);
        $f['keyPoints'] = array_values($summ['key_points'] ?? []);
        $f['sentiment'] = $f['sentiment'] ?: self::str(($analysis['sentiment'] ?? [])['overall'] ?? null);
        $f['topics'] = [];
        foreach ($analysis['topics'] ?? [] as $t) {
            if (is_array($t) && !empty($t['name'])) {
                $f['topics'][] = (string) $t['name'];
            }
        }
        $f['tasks'] = array_map(fn ($t) => self::taskFromRow(['call_id' => $f['id']] + $t), $data['tasks'] ?? []);
        $f['taskCount'] = array_key_exists('task_count', $data) ? self::int($data['task_count']) : count($f['tasks']);
        if ($f['when'] instanceof \DateTimeImmutable) {
            $utc = $f['when']->setTimezone(new \DateTimeZone('UTC'));
            $day0 = new \DateTimeImmutable($utc->format('Y-m-d') . ' 00:00:00', new \DateTimeZone('UTC'));
            $page = $this->c->alerts->listAlerts([
                'date_from' => $day0, 'date_to' => $day0->setTimestamp($day0->getTimestamp() + 86399), 'limit' => self::PAGE,
            ]);
            $names = [];
            foreach ($page->items as $a) {
                if (($a['call_id'] ?? null) === $f['id']) {
                    foreach ($a['keywords'] ?? [] as $k) {
                        if (!in_array($k, $names, true)) {
                            $names[] = $k;
                        }
                    }
                }
            }
            $f['alerts'] = $names;
        }
        return new CallBrief(...$f);
    }

    /**
     * The transcript of one call: segments with time, speaker, name and text.
     *
     * @return list<array<string,mixed>>
     */
    public function transcript(string $callId): array
    {
        $callId = self::id($callId, 'callId');
        $this->requireUser();
        return (Client::unwrap($this->c->calls->getCallTranscript($callId)) ?? [])['transcript'] ?? [];
    }

    /**
     * A link to the call's audio that expires, or null when the call has no recording. The SDK
     * never downloads the audio. Treat the link as a secret: never log or store it.
     */
    public function recordingLink(string $callId): ?RecordingLink
    {
        $callId = self::id($callId, 'callId');
        $this->requireUser();
        return $this->c->intelligence->getRecordingUrl($callId);
    }

    /**
     * Recent briefs for one caller (the last 31 days), for use before a callback. `$limit` at most 50.
     *
     * @return list<CallBrief>
     */
    public function callerHistory(string $number, int $limit = 10): array
    {
        $limit = self::limit($limit, self::MAX_HISTORY);
        $term = Intelligence::searchTerm($number, null, 'number', 'search'); // 2 to 200 characters
        [$start, $end] = $this->window(null, null, null, self::MAX_WINDOW_DAYS);
        $this->requireUser();
        $rows = $this->pages(fn (int $n, ?string $cur) => $this->c->calls->listCalls([
            'date_from' => $start, 'date_to' => $end, 'search' => $term, 'limit' => $n, 'cursor' => $cur,
        ]), $limit);
        return array_map($this->briefFromRow(...), $rows);
    }

    // ================================================================== tasks and alerts

    /**
     * Open tasks (up to 200), each with the id of the call it came from. `$due`: only tasks due that day.
     *
     * @return list<TaskBrief>
     */
    public function openTasks(\DateTimeInterface|string|null $due = null, TeamRef|string|null $team = null): array
    {
        self::checkDue($due);
        self::checkTeam($team);
        $this->requireUser();
        $lid = $this->teamId($team);
        $rows = $this->pages(fn (int $n, ?string $cur) => $this->c->tasks->listTasks([
            'status' => 'open', 'due_on' => $due, 'location_id' => $lid, 'limit' => $n, 'cursor' => $cur,
        ]), self::MAX_LIMIT);
        return array_map(self::taskFromRow(...), $rows);
    }

    /**
     * Alerts on this person's teams, newest first. Default: today; at most 31 days and 200 alerts.
     * `$status` is refused: filter by status or assignee with `$ic->alerts->listAlerts`.
     *
     * @return list<AlertBrief>
     */
    public function alerts(
        \DateTimeInterface|string|null $since = null,
        \DateTimeInterface|string|null $until = null,
        TeamRef|string|null $team = null,
        ?string $status = null,
        int $limit = 50,
    ): array {
        if ($status !== null) {
            throw new InvalidRequestError("status: not a filter of this helper; use \$ic->alerts->listAlerts(['status' => ...])");
        }
        $limit = self::limit($limit, self::MAX_LIMIT);
        [$start, $end] = $this->window(null, $since, $until);
        self::checkTeam($team);
        $this->requireUser();
        $lid = $this->teamId($team);
        $rows = $this->pages(fn (int $n, ?string $cur) => $this->c->alerts->listAlerts([
            'date_from' => $start, 'date_to' => $end, 'location_id' => $lid, 'limit' => $n, 'cursor' => $cur,
        ]), $limit);
        return array_map($this->alertFromRow(...), $rows);
    }

    /** One alert with its call brief, or null when this login cannot see it. */
    public function alert(string $alertId): ?AlertBrief
    {
        $aid = strtolower(self::id($alertId, 'alertId'));
        $this->requireUser();
        $page = $this->c->alerts->listAlerts(['search' => $aid, 'limit' => 10]);
        $row = null;
        foreach ($page->items as $a) {
            if (($a['id'] ?? null) === $aid) {
                $row = $a;
                break;
            }
        }
        if ($row === null) {
            return null;
        }
        $out = $this->alertFromRow($row);
        return $out->callId ? $out->withCall($this->brief($out->callId)) : $out;
    }

    /**
     * For a manager: one team's counts, alerts, open tasks and briefs (up to 200) for a day or a
     * window of at most 31 days. Default: today.
     */
    public function teamView(TeamRef|string $team, \DateTimeInterface|string|null $day = null, \DateTimeInterface|string|null $since = null, \DateTimeInterface|string|null $until = null): TeamView
    {
        self::checkTeam($team);
        [$start, $end] = $this->window($day, $since, $until);
        $this->requireUser();
        $lid = $this->teamId($team);
        if ($lid === null) {
            throw new InvalidRequestError('team: required');
        }
        $first = $this->c->calls->listCalls(['date_from' => $start, 'date_to' => $end, 'location_id' => $lid, 'limit' => self::PAGE]);
        $rows = $first->items;
        if ($first->hasMore && $first->nextCursor) {
            array_push($rows, ...$this->c->calls->listCalls(['date_from' => $start, 'date_to' => $end, 'location_id' => $lid, 'limit' => self::PAGE, 'cursor' => $first->nextCursor])->items);
        }
        $counts = [];
        foreach ($first->summary ?? [] as $k => $v) {
            if (is_int($v)) {
                $counts[$k] = $v;
            }
        }
        $alerts = $this->pages(fn (int $n, ?string $cur) => $this->c->alerts->listAlerts([
            'date_from' => $start, 'date_to' => $end, 'location_id' => $lid, 'limit' => $n, 'cursor' => $cur,
        ]), self::MAX_LIMIT);
        $tasks = $this->pages(fn (int $n, ?string $cur) => $this->c->tasks->listTasks([
            'status' => 'open', 'location_id' => $lid, 'limit' => $n, 'cursor' => $cur,
        ]), self::MAX_LIMIT);
        return new TeamView(
            $lid,
            $start,
            $end,
            $counts,
            array_map($this->alertFromRow(...), $alerts),
            array_map(self::taskFromRow(...), $tasks),
            array_map($this->briefFromRow(...), array_slice($rows, 0, self::MAX_LIMIT)),
        );
    }

    /**
     * What customers are raising and which topics are rising. Default: the last 7 days; at most
     * 31. Needs Insights Hub access.
     */
    public function topics(\DateTimeInterface|string|null $since = null, \DateTimeInterface|string|null $until = null, TeamRef|string|null $team = null): TopicsView
    {
        [$start, $end] = $this->window(null, $since, $until, 7);
        self::checkTeam($team);
        $this->requireUser();
        $lid = $this->teamId($team);
        $data = Client::unwrap($this->c->insights->getInsightsDashboard(['start' => $start, 'end' => $end, 'location_id' => $lid])) ?? [];
        $stats = $data['stats'] ?? [];
        $rising = [];
        foreach ($data['trending_topics'] ?? [] as $t) {
            if (($t['percentage_change'] ?? 0) > 0) {
                unset($t['trend_data']);
                $rising[] = $t;
            }
        }
        usort($rising, static fn ($a, $b) => ($b['percentage_change'] ?? 0) <=> ($a['percentage_change'] ?? 0));
        return new TopicsView(
            $start,
            $end,
            ['total' => $stats['total_calls'] ?? 0, 'answered' => $stats['answered_calls'] ?? 0, 'unanswered' => $stats['unanswered_calls'] ?? 0],
            array_values($data['topic_call_volumes'] ?? []),
            $rising,
        );
    }

    // ================================================================== passing on

    /**
     * The id and its page in the app, for passing to another system in place of content. A string
     * is taken as a call id. The link uses the client's `appUrl` (default https://app.intelligence.cloud).
     */
    public function reference(CallBrief|AlertBrief|FirstAlertEvent|string $callOrAlert): Reference
    {
        if ($callOrAlert instanceof CallBrief) {
            [$kind, $item] = ['call', $callOrAlert->id];
        } elseif ($callOrAlert instanceof AlertBrief) {
            [$kind, $item] = ['alert', $callOrAlert->id];
        } elseif ($callOrAlert instanceof FirstAlertEvent) {
            [$kind, $item] = ['alert', $callOrAlert->alertId];
        } elseif ($callOrAlert !== '') {
            [$kind, $item] = ['call', $callOrAlert];
        } else {
            throw new InvalidRequestError('reference: a CallBrief, an AlertBrief, a FirstAlertEvent or a call id');
        }
        if (!Ids::isPlain($item)) {
            throw new InvalidRequestError("reference: an id of letters, digits, '-' and '_' (at most 128)");
        }
        return new Reference($kind, $item, $this->link($kind, $item));
    }

    /**
     * A typed First Alert event, beside `Webhooks::parseAfterCallEvent`.
     *
     * @param string|array<string,mixed> $payload the raw request body, or the decoded JSON
     */
    public static function parseFirstAlertEvent(string|array $payload): FirstAlertEvent
    {
        return Webhooks::parseFirstAlertEvent($payload);
    }
}
