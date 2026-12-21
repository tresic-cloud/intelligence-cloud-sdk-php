<?php

declare(strict_types=1);

namespace IntelligenceCloud\Intelligence;

use IntelligenceCloud\Api\Mappings;
use IntelligenceCloud\Internal\Text;
use IntelligenceCloud\Client;
use IntelligenceCloud\Api\FirstAlertApi;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\FrontlineRequiredError;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Internal\Query;
use IntelligenceCloud\Internal\SpecTables;
use IntelligenceCloud\Page;

/**
 * Conversation intelligence: read calls, alerts, tasks and insights with a **frontline** login (the
 * frontline user's own API key), and configure the webhooks with an admin login.
 *
 * Admin logins and admin keys get empty lists from the conversation-data endpoints. The read methods check the
 * role once and throw FrontlineRequiredError instead of returning empty data.
 * Reads return the record (the response's `data`); lists return a Page.
 */
final class Intelligence
{
    /** @var array<string,mixed>|null */
    private ?array $me = null;

    public function __construct(private readonly Client $c)
    {
    }

    // ================================================================ account

    /** The signed-in user (GET /me): role, company, locations, products. @return array<string,mixed> */
    public function whoami(): array
    {
        $this->me = Client::unwrap($this->c->account->getMe()) ?? [];
        return $this->me;
    }

    /** Throw FrontlineRequiredError unless this is a frontline login. @return array<string,mixed> */
    public function requireFrontline(): array
    {
        $me = $this->me ?? $this->whoami();
        $role = $me['role'] ?? null;
        if ($role !== 'frontline_user') {
            throw new FrontlineRequiredError(is_string($role) ? $role : null);
        }
        return $me;
    }

    // ================================================================ calls

    /**
     * One page of calls, newest first. `$phone` and `$text` both map to the API's one search
     * field: pass one or the other. Phone numbers match in any format, partial digits too.
     * Without `$dateFrom` the window starts at 00:00 UTC seven days ago.
     *
     * @param list<string>|string|null $locationIds up to 50
     */
    public function searchCalls(
        ?string $phone = null,
        ?string $text = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $status = null,
        ?string $sentiment = null,
        ?bool $hasOpenTasks = null,
        ?bool $multiLeg = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): Page {
        $f = $this->callFilters($phone, $text, $dateFrom, $dateTo, $status, $sentiment, $hasOpenTasks, $multiLeg, $locationIds, $companyId);
        return $this->c->calls->listCalls($this->checked('listCalls', $f + self::paging($limit, $cursor)));
    }

    /**
     * Every matching call, following cursors 100 at a time.
     *
     * @param list<string>|string|null $locationIds
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterCalls(
        ?string $phone = null,
        ?string $text = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $status = null,
        ?string $sentiment = null,
        ?bool $hasOpenTasks = null,
        ?bool $multiLeg = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
    ): \Generator {
        $f = $this->callFilters($phone, $text, $dateFrom, $dateTo, $status, $sentiment, $hasOpenTasks, $multiLeg, $locationIds, $companyId);
        return $this->c->calls->iterCalls($this->checked('listCalls', $f));
    }

    /** Call detail: summary, analysis, sentiment, tasks. @return array<string,mixed> */
    public function getCall(string $callId): array
    {
        Ids::requirePath($callId, 'callId');
        $this->requireFrontline();
        $call = Client::unwrap($this->c->calls->getCall($callId)) ?? [];
        unset($call['vcon']); // the recording link comes only from getRecordingUrl()
        return $call;
    }

    /** Transcript lines: time, speaker ("Speaker 1" …), name, text. @return list<array<string,mixed>> */
    public function getTranscript(string $callId): array
    {
        Ids::requirePath($callId, 'callId');
        $this->requireFrontline();
        return (Client::unwrap($this->c->calls->getCallTranscript($callId)) ?? [])['transcript'] ?? [];
    }

    /**
     * The call's recording link and its expiry, or null when the call has no recording. Only the
     * link and expiry are returned. Ask for a fresh link when it expires (120 minutes).
     */
    public function getRecordingUrl(string $callId): ?RecordingLink
    {
        Ids::requirePath($callId, 'callId');
        $this->requireFrontline();
        $rec = (Client::unwrap($this->c->calls->getCall($callId)) ?? [])['vcon'] ?? null;
        $url = is_array($rec) ? ($rec['recording_url'] ?? null) : null;
        if (!is_string($url) || $url === '') {
            return null;
        }
        $exp = $rec['recording_url_expires_at'] ?? null;
        $when = null;
        if (is_string($exp) && $exp !== '') {
            try {
                $when = new \DateTimeImmutable($exp);
            } catch (\Exception) {
                $when = null;
            }
        }
        return new RecordingLink($url, $when);
    }

    // ================================================================ alerts

    /**
     * One page of First Alert hits, newest first. `$alertName` is the exact, case-sensitive rule
     * name. `$numbers` (up to 25) match caller or callee by substring; formatting is stripped and a North American number is sent as its last 10 digits.
     *
     * @param list<string>|string|null $numbers
     * @param list<string>|string|null $locationIds
     */
    public function searchAlerts(
        ?string $alertName = null,
        array|string|null $numbers = null,
        ?string $text = null,
        ?string $sentiment = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        array|string|null $locationIds = null,
        ?string $topic = null,
        ?string $companyId = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): Page {
        $f = $this->alertFilters($alertName, $numbers, $text, $sentiment, $dateFrom, $dateTo, $locationIds, $topic, $companyId);
        return $this->c->alerts->listAlerts($this->checked('listAlerts', $f + self::paging($limit, $cursor)));
    }

    /**
     * @param list<string>|string|null $numbers
     * @param list<string>|string|null $locationIds
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterAlerts(
        ?string $alertName = null,
        array|string|null $numbers = null,
        ?string $text = null,
        ?string $sentiment = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        array|string|null $locationIds = null,
        ?string $topic = null,
        ?string $companyId = null,
    ): \Generator {
        $f = $this->alertFilters($alertName, $numbers, $text, $sentiment, $dateFrom, $dateTo, $locationIds, $topic, $companyId);
        return $this->c->alerts->iterAlerts($this->checked('listAlerts', $f));
    }

    /**
     * One alert by id (searched by the lowercase id, with no date window). With $withCall the call
     * detail is added under 'call'. Null when the alert is not visible.
     *
     * @return array<string,mixed>|null
     */
    public function getAlert(string $alertId, bool $withCall = false): ?array
    {
        if (Text::length($alertId) > 200) {
            throw new InvalidRequestError('alertId: at most 200 characters');
        }
        $id = strtolower($alertId); // whitespace around it is refused by the UUID check
        if (!Query::isUuid($id)) {
            throw new InvalidRequestError('alertId: a UUID');
        }
        $this->requireFrontline();
        foreach ($this->c->alerts->listAlerts(['search' => $id, 'limit' => 10])->items as $a) {
            if (($a['id'] ?? null) === $id) {
                if ($withCall && isset($a['call_id'])) {
                    $a['call'] = $this->getCall((string) $a['call_id']);
                }
                return $a;
            }
        }
        return null;
    }

    /**
     * @param list<string>|string|null $locationIds
     * @return array<string,mixed>
     */
    public function getAlertsDashboard(
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
    ): array {
        $this->requireFrontline();
        $f = self::compact(['date_from' => $dateFrom, 'date_to' => $dateTo, 'location_id' => $locationIds, 'company_id' => $companyId]);
        return Client::unwrap($this->c->alerts->getAlertsDashboard($f)) ?? [];
    }

    // ================================================================ tasks

    /**
     * One page of follow-up tasks. `$dateFrom`/`$dateTo` filter on creation time; there is no
     * default window. `$todayStart` is your local midnight, e.g. 2026-11-02T00:00:00-06:00.
     *
     * @param list<string>|string|null $locationIds
     */
    public function listTasks(
        ?string $status = null,
        ?string $callId = null,
        ?string $taskId = null,
        \DateTimeInterface|string|null $dueOn = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $search = null,
        array|string|null $locationIds = null,
        \DateTimeInterface|string|null $todayStart = null,
        ?string $companyId = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): Page {
        $f = $this->taskFilters($status, $callId, $taskId, $dueOn, $dateFrom, $dateTo, $search, $locationIds, $todayStart, $companyId);
        return $this->c->tasks->listTasks($this->checked('listTasks', $f + self::paging($limit, $cursor)));
    }

    /**
     * @param list<string>|string|null $locationIds
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterTasks(
        ?string $status = null,
        ?string $callId = null,
        ?string $taskId = null,
        \DateTimeInterface|string|null $dueOn = null,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $search = null,
        array|string|null $locationIds = null,
        \DateTimeInterface|string|null $todayStart = null,
        ?string $companyId = null,
    ): \Generator {
        $f = $this->taskFilters($status, $callId, $taskId, $dueOn, $dateFrom, $dateTo, $search, $locationIds, $todayStart, $companyId);
        return $this->c->tasks->iterTasks($this->checked('listTasks', $f));
    }

    // ================================================================ insights

    /**
     * Insights Hub dashboard for a window (both ends required, at most 366 days apart).
     *
     * @param list<string>|string|null $locationIds
     * @return array<string,mixed>
     */
    public function getInsightsDashboard(
        \DateTimeInterface|string $start,
        \DateTimeInterface|string $end,
        ?int $trendingLimit = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
    ): array {
        $this->requireFrontline();
        $f = self::compact(['start' => $start, 'end' => $end, 'trending_limit' => $trendingLimit, 'location_id' => $locationIds, 'company_id' => $companyId]);
        return Client::unwrap($this->c->insights->getInsightsDashboard($f)) ?? [];
    }

    /**
     * Calls for one topic (slug from the dashboard's `topic_call_volumes`).
     *
     * @param list<string>|string|null $locationIds
     */
    public function listTopicCalls(
        string $slug,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $sentiment = null,
        ?string $outcome = null,
        ?string $search = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
        ?int $limit = null,
        ?string $cursor = null,
    ): Page {
        Ids::requirePath($slug, 'slug');
        $this->requireFrontline();
        $f = self::compact(['date_from' => $dateFrom, 'date_to' => $dateTo, 'sentiment' => $sentiment, 'outcome' => $outcome,
            'search' => self::searchTerm(null, $search, 'phone', 'search'), 'location_id' => $locationIds, 'company_id' => $companyId]);
        return $this->c->insights->listTopicCalls($slug, $f + self::paging($limit, $cursor));
    }

    /**
     * @param list<string>|string|null $locationIds
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterTopicCalls(
        string $slug,
        \DateTimeInterface|string|null $dateFrom = null,
        \DateTimeInterface|string|null $dateTo = null,
        ?string $sentiment = null,
        ?string $outcome = null,
        ?string $search = null,
        array|string|null $locationIds = null,
        ?string $companyId = null,
    ): \Generator {
        Ids::requirePath($slug, 'slug');
        $this->requireFrontline();
        $f = self::compact(['date_from' => $dateFrom, 'date_to' => $dateTo, 'sentiment' => $sentiment, 'outcome' => $outcome,
            'search' => self::searchTerm(null, $search, 'phone', 'search'), 'location_id' => $locationIds, 'company_id' => $companyId]);
        return $this->c->insights->iterTopicCalls($slug, $f);
    }

    // ================================================================ webhook configuration (admin)

    /**
     * The location's After Call webhook (webhook_url, enabled), or null when not set.
     *
     * @deprecated Use `$ic->webhooks->listLocationWebhooks($locationId)`. Removed in the next major version.
     * @return array<string,mixed>|null
     */
    public function getAfterCallWebhook(string $locationId): ?array
    {
        return Client::unwrap($this->c->webhooks->getAfterCallWebhook($locationId));
    }

    /**
     * Set the After Call webhook (HTTPS). It receives every call at the location. Pause with
     * $enabled = false; there is no delete. Treat the URL as a secret.
     *
     * @deprecated Use `$ic->webhooks->createLocationWebhook($locationId, ['url' => $url, 'events' => ['end_of_call_summary']])`,
     *             then `updateWebhook($webhookId, ['enabled' => false])` to pause or `deleteWebhook($webhookId)`.
     *             Removed in the next major version.
     * @return array<string,mixed>|null
     */
    public function setAfterCallWebhook(string $locationId, #[\SensitiveParameter] string $url, bool $enabled = true): ?array
    {
        self::https($url);
        return Client::unwrap($this->c->webhooks->saveAfterCallWebhook($locationId, ['webhook_url' => $url, 'enabled' => $enabled]));
    }

    /**
     * Send the test payload to the saved URL.
     *
     * @deprecated Use `$ic->webhooks->testWebhook($webhookId)`. Removed in the next major version.
     */
    public function testAfterCallWebhook(string $locationId): WebhookTestResult
    {
        $d = Client::unwrap($this->c->webhooks->testAfterCallWebhook($locationId)) ?? [];
        return new WebhookTestResult((bool) ($d['success'] ?? false), isset($d['http_status']) ? (int) $d['http_status'] : null);
    }

    /**
     * The First Alert location webhook URL, or null.
     *
     * @deprecated Use `$ic->webhooks->listLocationWebhooks($locationId)` (the webhook whose `events` has
     *             `first_alert_triggered`). Removed in the next major version.
     */
    public function getFirstAlertWebhook(string $locationId): ?string
    {
        FirstAlertApi::webhookUrlNotice();
        return $this->firstAlertWebhookUrl($locationId);
    }

    /**
     * getFirstAlertWebhook without the deprecation notice, for the SDK's own helpers.
     *
     * @internal
     */
    public function firstAlertWebhookUrl(string $locationId): ?string
    {
        $url = (Client::unwrap($this->c->firstAlert->getFirstAlertConfig($locationId)) ?? [])['webhook_url'] ?? null;
        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Set (or clear with null) the First Alert location webhook. Monitored numbers are kept.
     *
     * @deprecated Use `$ic->webhooks->createLocationWebhook($locationId, ['url' => $url, 'events' => ['first_alert_triggered']])`,
     *             then `updateWebhook($webhookId, [...])` or `deleteWebhook($webhookId)`. Removed in the next major version.
     * @return array<string,mixed>|null
     */
    public function setFirstAlertWebhook(string $locationId, #[\SensitiveParameter] ?string $url): ?array
    {
        FirstAlertApi::webhookUrlNotice();
        return $this->saveFirstAlertWebhookUrl($locationId, $url);
    }

    /**
     * setFirstAlertWebhook without the deprecation notice, for the SDK's own helpers.
     *
     * @internal
     * @return array<string,mixed>|null
     */
    public function saveFirstAlertWebhookUrl(string $locationId, #[\SensitiveParameter] ?string $url): ?array
    {
        if ($url !== null) {
            self::https($url);
        }
        $cfg = Client::unwrap($this->c->firstAlert->getFirstAlertConfig($locationId)) ?? [];
        $mappings = [];
        foreach ($cfg['connector_mappings'] ?? [] as $m) {
            $mappings = Mappings::edit($mappings, (string) $m['connector_id'], $m['monitored_numbers'] ?? []);
        }
        return Client::unwrap($this->c->firstAlert->saveFirstAlertConfig($locationId, ['webhook_url' => $url, 'connector_mappings' => $mappings]));
    }

    /**
     * Send a test to $url (default: the saved URL).
     *
     * @deprecated Use `$ic->webhooks->testWebhook($webhookId)`. Removed in the next major version.
     */
    public function testFirstAlertWebhook(string $locationId, #[\SensitiveParameter] ?string $url = null): WebhookTestResult
    {
        FirstAlertApi::webhookUrlNotice();
        $target = $url ?? $this->firstAlertWebhookUrl($locationId);
        if ($target === null || $target === '') {
            throw new InvalidRequestError('No First Alert webhook URL is set for this location.');
        }
        self::https($target);
        $d = Client::unwrap($this->c->firstAlert->testFirstAlertWebhook($locationId, ['url' => $target])) ?? [];
        return new WebhookTestResult((bool) ($d['success'] ?? false), isset($d['status_code']) ? (int) $d['status_code'] : null);
    }

    // ================================================================ internals

    /** @return array<string,mixed> */
    private function callFilters(?string $phone, ?string $text, mixed $dateFrom, mixed $dateTo, ?string $status, ?string $sentiment,
        ?bool $hasOpenTasks, ?bool $multiLeg, array|string|null $locationIds, ?string $companyId): array
    {
        if ($hasOpenTasks === false) {
            throw new InvalidRequestError('hasOpenTasks: only true filters; leave it out (null) otherwise');
        }
        return self::compact([
            'search' => self::searchTerm($phone, $text), 'date_from' => $dateFrom, 'date_to' => $dateTo, 'status' => $status,
            'sentiment' => $sentiment, 'has_open_tasks' => $hasOpenTasks, 'multi_leg' => $multiLeg,
            'location_id' => $locationIds, 'company_id' => $companyId,
        ]);
    }

    /** @return array<string,mixed> */
    private function alertFilters(?string $alertName, array|string|null $numbers, ?string $text, ?string $sentiment, mixed $dateFrom,
        mixed $dateTo, array|string|null $locationIds, ?string $topic, ?string $companyId): array
    {
        if (is_string($numbers)) {
            $numbers = [$numbers];
        }
        foreach ((array) $numbers as $n) {
            self::text($n, 'numbers');
        }
        if ($alertName !== null) {
            $alertName = self::text($alertName, 'alertName');
        }
        return self::compact([
            'keyword' => $alertName, 'numbers' => $numbers, 'search' => self::searchTerm(null, $text, 'phone', 'text'), 'sentiment' => $sentiment,
            'date_from' => $dateFrom, 'date_to' => $dateTo, 'location_id' => $locationIds, 'topic' => $topic, 'company_id' => $companyId,
        ]);
    }

    /** @return array<string,mixed> */
    private function taskFilters(?string $status, ?string $callId, ?string $taskId, mixed $dueOn, mixed $dateFrom, mixed $dateTo,
        ?string $search, array|string|null $locationIds, mixed $todayStart, ?string $companyId): array
    {
        if ($taskId !== null && $dueOn !== null) {
            throw new InvalidRequestError('taskId cannot be combined with dueOn');
        }
        return self::compact([
            'status' => $status, 'call_id' => $callId, 'task_id' => $taskId, 'due_on' => $dueOn, 'date_from' => $dateFrom,
            'date_to' => $dateTo, 'search' => self::searchTerm(null, $search, 'phone', 'search'), 'location_id' => $locationIds,
            'today_start' => $todayStart, 'company_id' => $companyId,
        ]);
    }

    /**
     * Check filters against the spec (nothing is sent for a bad filter), then the role.
     *
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    private function checked(string $operationId, array $filters): array
    {
        Query::build($operationId, SpecTables::OPERATIONS[$operationId]['query'], $filters);
        $this->requireFrontline();
        return $filters;
    }

    /** A free-text or number argument: a real string of 1 to 200 characters once trimmed. */
    private static function text(mixed $value, string $name): string
    {
        if (!is_string($value)) {
            throw new InvalidRequestError($name . ': a string');
        }
        $v = trim($value);
        if ($v === '' || Text::length($v) > 200) {
            throw new InvalidRequestError($name . ': 1 to 200 characters');
        }
        return $v;
    }

    /** @internal */
    public static function searchTerm(?string $phone, ?string $text, string $phoneName = 'phone', string $textName = 'text'): ?string
    {
        if ($phone !== null && $text !== null) {
            throw new InvalidRequestError(sprintf('Pass %s or %s, not both: the API has one search field', $phoneName, $textName));
        }
        $term = $phone ?? $text;
        if ($term === null) {
            return null;
        }
        $name = $phone !== null ? $phoneName : $textName;
        $term = trim($term);
        if (Text::length($term) < 2) {
            throw new InvalidRequestError(sprintf('%s: at least 2 characters (shorter ones are ignored by the API)', $name));
        }
        if (Text::length($term) > 200) {
            throw new InvalidRequestError(sprintf('%s: at most 200 characters', $name));
        }
        return $term;
    }

    /** @return array<string,mixed> */
    private static function paging(?int $limit, ?string $cursor): array
    {
        return self::compact(['limit' => $limit, 'cursor' => $cursor]);
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private static function compact(array $a): array
    {
        return array_filter($a, static fn ($v) => $v !== null);
    }

    private static function https(#[\SensitiveParameter] string $url): void
    {
        if (stripos($url, 'https://') !== 0) {
            throw new InvalidRequestError('url: must start with https://');
        }
    }
}
