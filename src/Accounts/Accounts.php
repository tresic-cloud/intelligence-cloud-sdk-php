<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

use IntelligenceCloud\Api\ConnectorsApi;
use IntelligenceCloud\Internal\Text;
use IntelligenceCloud\Api\Mappings;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ApiKeyNotAllowedError;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\ConnectorError;
use IntelligenceCloud\Exception\ConnectorTimeoutError;
use IntelligenceCloud\Exception\ExtensionMappingError;
use IntelligenceCloud\Exception\IntelligenceCloudError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\NotFoundError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Internal\Ids;

/**
 * The account layer: create and maintain a customer on Base User and Base Manager licenses
 * (`$ic->accounts`, administrator login).
 *
 * A customer is one company with teams and a Management location. "Team" is the packaging word;
 * in the API each team is a location.
 *
 * - Every team has five groups (Customer Threats, Upset Customers, Low Sentiment Calls, Insights
 *   Hub Access, Insights Hub Weekly Reports), three alert rules (Customer Threat, Upset Customer,
 *   Low Sentiment), each routed to its group, and its own connector to the phone system.
 * - "<Company> - Management" holds the managers' own lines and the company-wide weekly reports
 *   group. It has no alert rules.
 * - A Base User has After Call on their own line at one team.
 * - A Base Manager has all three products, is on Management (own line there) and on each team they
 *   run, holds those teams' lines and is in their alert, Insights Hub and weekly reports groups.
 * - An integration user reads data for another system: tagged department "integration".
 *
 * Every helper finds what exists before it writes, so running it again with the same input writes
 * nothing. Lists that the API replaces in full are read, merged and written back. A helper that
 * stops part-way throws AccountError with the step it reached and the result so far. Alert email is
 * off for every person the helpers create, and Insights Hub "monitor all numbers" stays off.
 *
 * A helper that takes `$customer` accepts a Customer or a company id. A Customer is used as it is, with
 * no request (the one you got from a helper is kept up to date by `addTeam`, `setAlerts` and
 * `setConnector`); a company id makes the helper read the layout first.
 *
 * Every helper checks all its arguments before it sends anything, sign-in included: bad input throws
 * InvalidRequestError with no request made. Iterables (`teams`, `userIds`, `phrases`) are read once.
 */
final class Accounts
{
    public const AFTER_CALL = 'after-call-copilot';
    public const FIRST_ALERT = 'first-alert-copilot';
    /** What a Base User has: After Call, and First Alert for the alerts assigned to them. */
    public const BASE_USER_PRODUCTS = [self::AFTER_CALL, self::FIRST_ALERT];
    public const INSIGHTS_HUB = 'insights-hub';
    /** Every product a Base Manager (and a new company or team) has on. */
    public const PRODUCT_KEYS = [self::AFTER_CALL, self::FIRST_ALERT, self::INSIGHTS_HUB];
    public const INTEGRATION_DEPARTMENT = 'integration';
    public const MANAGEMENT_SUFFIX = ' - Management';
    /** A connector in either of these statuses is running. */
    public const RUNNING = ConnectorsApi::RUNNING;
    public const LICENSES = ['base_user', 'base_manager', 'integration', 'other'];

    /** Team group field => group name. Management has only weekly_reports. */
    public const TEAM_GROUPS = [
        'customer_threats' => 'Customer Threats',
        'upset_customers' => 'Upset Customers',
        'low_sentiment_calls' => 'Low Sentiment Calls',
        'insights_hub_access' => 'Insights Hub Access',
        'weekly_reports' => 'Insights Hub Weekly Reports',
    ];
    private const ALERT_GROUPS = ['customer_threats', 'upset_customers', 'low_sentiment_calls'];
    /** Rule key => name, priority, has phrases, default level, group field. Priorities are fixed. */
    private const RULES = [
        'customer_threat' => ['name' => 'Customer Threat', 'priority' => 'high', 'phrases' => true, 'level' => -20, 'group' => 'customer_threats'],
        'upset_customer' => ['name' => 'Upset Customer', 'priority' => 'medium', 'phrases' => true, 'level' => -20, 'group' => 'upset_customers'],
        'low_sentiment' => ['name' => 'Low Sentiment', 'priority' => 'low', 'phrases' => false, 'level' => -40, 'group' => 'low_sentiment_calls'],
    ];
    private const PHRASE_ALERTS = ['customer_threat', 'upset_customer'];
    private const RANK = ['active' => 0, 'connected' => 0, 'connecting' => 1, 'error' => 2, 'deactivating' => 3, 'inactive' => 4];

    /** @var array<string,mixed>|null */
    private ?array $me = null;
    /** @var list<array<string,mixed>>|null */
    private ?array $verticals = null;
    /** @var list<string>|null */

    private static bool $mfaOffWarned = false;

    public function __construct(private readonly Client $c)
    {
    }

    // ================================================================== plumbing

    /** @return array<string,mixed> */
    private function requireAdmin(): array
    {
        $this->me ??= Client::unwrap($this->c->account->getMe()) ?? [];
        if (($this->me['role'] ?? null) === 'frontline_user') {
            throw new WrongLoginError('frontline_user', 'admin');
        }
        return $this->me;
    }

    /** @param \Closure():mixed $snapshot */
    private function run(\Closure $snapshot): Run
    {
        return new Run($this->c, $snapshot);
    }

    /**
     * Rethrow $e as it is when nothing was written yet, or when it is already an AccountError;
     * otherwise as an AccountError with the step reached and the result so far.
     *
     */
    private function stop(Run $run, \Throwable $e): never
    {
        if ($e instanceof AccountError || $this->c->writeCount() === $run->start) {
            throw $e;
        }
        throw new AccountError($run->step, ($run->snapshot)(), $e);
    }

    /** A token unique to the helper call in progress: teams read under it count as live. */
    private ?object $callToken = null;

    private function resolve(Customer|string $customer): CustomerDraft
    {
        $this->callToken = new \stdClass();
        if ($customer instanceof Customer) {
            $d = self::draftOf($customer);
            $this->syncLive($d);
            return $d;
        }
        if (trim($customer) !== '') {
            return $this->readLayout(trim($customer));
        }
        throw new InvalidRequestError('customer: a Customer or a company id');
    }

    /**
     * One cheap live read at the start of a helper that was given a Customer: the company's location list.
     * Teams or Management that differ from the Customer's by id or active state make the helper read the
     * whole layout first; a Customer that carries a location the company does not have is refused.
     */
    private function syncLive(CustomerDraft $d): void
    {
        $all = [];
        $active = [];
        try {
            foreach ($this->c->locations->iterCompanyLocations($d->companyId) as $row) {
                $id = (string) $row['id'];
                $all[$id] = true;
                if ($row['is_active'] ?? true) {
                    $active[] = $id;
                }
            }
        } catch (NotFoundError) {
            throw new InvalidRequestError("This Customer's company is not visible to this login");
        }
        $have = array_map(static fn (TeamDraft $t) => $t->locationId, $this->locations($d));
        foreach ($have as $id) {
            if (!isset($all[$id])) {
                throw new InvalidRequestError('customer: the Customer carries a location that does not belong to its company; read it again with getCustomer()');
            }
        }
        $a = $active;
        $h = $have;
        sort($a);
        sort($h);
        if ($a !== $h) {
            $d->replaceLayoutFrom($this->readLayout($d->companyId));
        }
        $d->refreshedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /**
     * Read the team's groups and rules now (a live listing, as getCustomer does) and put their ids on the
     * team; never take them from the object. Throws InvalidRequestError when a group in $need (Team group
     * field names) is missing.
     *
     * @param list<string> $need
     */
    private function live(TeamDraft $team, array $need = []): TeamDraft
    {
        if ($this->callToken === null || $team->readInCall !== $this->callToken) {
            $fresh = new TeamDraft($team->locationId, $team->name, $team->kind);
            $this->readGroupsRules($fresh);
            $team->groups = $fresh->groups;
            $team->rules = $fresh->rules;
            $team->readInCall = $this->callToken;
        }
        $missing = [];
        foreach ($need as $f) {
            if ($team->group($f) === null) {
                $missing[] = self::TEAM_GROUPS[$f];
            }
        }
        if ($missing !== []) {
            throw new InvalidRequestError(sprintf('%s: group %s is missing; run createCustomer (or addTeam) again to restore the layout', $team->name, implode(', ', $missing)));
        }
        return $team;
    }

    /** The layout the helpers keep current for this Customer, or one built from its fields. */
    private static function draftOf(Customer $customer): CustomerDraft
    {
        return $customer->live() ?? CustomerDraft::fromCustomer($customer);
    }

    /** With a Customer in hand, refuse an unknown team before any request (a company id needs a read first). */
    private function earlyTeam(Customer|string $customer, Team|string $team): void
    {
        if ($customer instanceof Customer) {
            $this->team(self::draftOf($customer), $team);
        }
    }

    // ================================================================== argument checks (before any request)

    private static function str(mixed $value, string $name, bool $required = true): ?string
    {
        if ($value === null && !$required) {
            return null;
        }
        if (!is_string($value)) {
            throw new InvalidRequestError($name . ': a string' . ($required ? '' : ' or null'));
        }
        $v = trim($value);
        if ($required && $v === '') {
            throw new InvalidRequestError($name . ' is required');
        }
        if (Text::length($v) > 200) {
            throw new InvalidRequestError($name . ': at most 200 characters');
        }
        return $v;
    }

    /**
     * An iterable argument read once into a list.
     *
     * @return list<mixed>
     */
    private static function items(mixed $value, string $name): array
    {
        if (!is_iterable($value)) {
            throw new InvalidRequestError($name . ': a list');
        }
        return array_values(is_array($value) ? $value : iterator_to_array($value, false));
    }

    private static function checkCustomerRef(mixed $customer): void
    {
        if ($customer instanceof Customer) {
            Ids::requirePath($customer->companyId, 'customer.companyId');
            return;
        }
        if (!is_string($customer) || trim($customer) === '') {
            throw new InvalidRequestError('customer: a Customer or a company id');
        }
        Ids::requirePath(trim($customer), 'customer');
    }

    private static function checkTeamRef(mixed $team, bool $required = true): void
    {
        if ($team === null && !$required) {
            return;
        }
        if ($team instanceof Team) {
            return;
        }
        if (!is_string($team) || trim($team) === '') {
            throw new InvalidRequestError('team: a Team, its location id or its name');
        }
    }

    private static function checkPerson(PersonSpec $person): void
    {
        if (!str_contains((string) self::str($person->email, 'person.email'), '@')) {
            throw new InvalidRequestError('person.email: an email address');
        }
        self::str($person->firstName, 'person.firstName');
        self::str($person->lastName, 'person.lastName');
        self::str($person->phoneNumber, 'person.phoneNumber', false);
        if (!in_array($person->authMethod, ['password', 'sso'], true)) {
            throw new InvalidRequestError('person.authMethod: "password" or "sso"');
        }
    }

    private static function checkTeamSpec(TeamSpec $team): void
    {
        foreach (['name', 'street', 'city', 'state', 'country', 'zipcode', 'vertical'] as $f) {
            self::str($team->$f, 'team.' . $f);
        }
    }

    private static function checkConnectorLocal(?ConnectorSpec $cs, bool $required = false): void
    {
        if ($cs === null) {
            if ($required) {
                throw new InvalidRequestError('A connector is required: pass a ConnectorSpec');
            }
            return;
        }
        self::str($cs->type, 'connector.type');
        self::str($cs->name, 'connector.name', false);
        if ($cs->timeout < 0) {
            throw new InvalidRequestError('connector.timeout: a number of seconds');
        }
    }

    private static function checkUserId(mixed $userId): void
    {
        Ids::requirePath(self::str($userId, 'userId'), 'userId');
    }

    private function team(CustomerDraft $cust, Team|string $team): TeamDraft
    {
        if ($team instanceof Team) {
            foreach ($cust->teams as $t) {
                if ($t->locationId === $team->locationId) {
                    return $t;
                }
            }
            throw new InvalidRequestError("team is not one of this customer's teams");
        }
        foreach ($cust->teams as $t) {
            if ($team === $t->locationId || $team === $t->name) {
                return $t;
            }
        }
        throw new InvalidRequestError(sprintf('Unknown team "%s": use a Team, its location id or its name', $team));
    }

    /** @return list<TeamDraft> */
    private function teamsFor(CustomerDraft $cust, Team|string|null $team): array
    {
        return $team !== null ? [$this->team($cust, $team)] : $cust->teams;
    }

    /** @return list<TeamDraft> */
    private function locations(CustomerDraft $cust): array
    {
        return array_merge($cust->management !== null ? [$cust->management] : [], $cust->teams);
    }

    private function verticalId(string $vertical): string
    {
        if (Ids::isUuid($vertical)) {
            return $vertical;
        }
        $this->verticals ??= Client::unwrap($this->c->locations->listVerticals()) ?? [];
        foreach ($this->verticals as $v) {
            if ($vertical === ($v['key'] ?? null) || $vertical === ($v['name'] ?? null)) {
                return (string) $v['id'];
            }
        }
        throw new InvalidRequestError(sprintf('Unknown vertical "%s": use an id or key from locations->listVerticals()', $vertical));
    }

    /**
     * The local checks only. The connector type is not checked against any list: the platform decides which
     * types exist and adds new ones, so an unlisted type goes out as type plus settings.
     */
    private function checkConnector(?ConnectorSpec $cs, bool $required = false): void
    {
        self::checkConnectorLocal($cs, $required);
    }

    // ================================================================== small pure helpers

    /**
     * @param iterable<string> $values
     * @return list<string>
     */
    private static function uniq(iterable $values): array
    {
        $out = [];
        foreach ($values as $v) {
            if (!in_array($v, $out, true)) {
                $out[] = $v;
            }
        }
        return $out;
    }

    /**
     * A line (extension or number): the whole value matches `\+?[0-9*#]{1,32}`, nothing trimmed, the same in
     * every SDK. Anything else (a space, a dash, letters) is refused before any request.
     */
    private static function line(mixed $value, string $name = 'line'): string
    {
        if (!is_string($value) || preg_match('/\A\+?[0-9*#]{1,32}\z/', $value) !== 1) {
            throw new InvalidRequestError($name . ': an extension or number of 1 to 32 digits, * or # (an optional leading +), with no spaces or other characters');
        }
        return $value;
    }

    private static function setting(?AlertSettings $alerts, string $key): ?AlertSetting
    {
        return match ($key) {
            'customer_threat' => $alerts?->customerThreat,
            'upset_customer' => $alerts?->upsetCustomer,
            default => $alerts?->lowSentiment,
        };
    }

    /** The settings checked and copied, with `phrases` read once into a list. */
    private static function checkAlerts(?AlertSettings $alerts): ?AlertSettings
    {
        if ($alerts === null) {
            return null;
        }
        $out = [];
        foreach (self::RULES as $key => $d) {
            $s = self::setting($alerts, $key);
            if ($s === null) {
                $out[$key] = null;
                continue;
            }
            if ($s->sentimentBelow !== null && ($s->sentimentBelow < -100 || $s->sentimentBelow > -1)) {
                throw new InvalidRequestError(sprintf('alerts.%s.sentimentBelow: a whole number from -100 to -1', $key));
            }
            $phrases = null;
            if ($s->phrases !== null) {
                if (!$d['phrases']) {
                    throw new InvalidRequestError(sprintf('alerts.%s has no phrases; set sentimentBelow only', $key));
                }
                $phrases = self::items($s->phrases, sprintf('alerts.%s.phrases', $key));
                foreach ($phrases as $p) {
                    if (!is_string($p)) {
                        throw new InvalidRequestError(sprintf('alerts.%s.phrases must be a list of strings', $key));
                    }
                }
                if (array_filter($phrases, static fn (string $p) => trim($p) !== '') === []) {
                    throw new InvalidRequestError(sprintf('alerts.%s.phrases is empty; pass null to keep the current phrases', $key));
                }
            }
            $out[$key] = new AlertSetting($phrases, $s->sentimentBelow);
        }
        return new AlertSettings($out['customer_threat'], $out['upset_customer'], $out['low_sentiment']);
    }

    /**
     * @param list<string>|null $phrases
     * @return list<string>|null
     */
    private static function cleanPhrases(?array $phrases): ?array
    {
        if ($phrases === null) {
            return null;
        }
        return self::uniq(array_map('trim', array_filter($phrases, static fn (string $p) => trim($p) !== '')));
    }

    /**
     * Phrases and sentiment level on a rule as read back.
     *
     * @param array<string,mixed> $rule
     * @return array{0:?list<string>,1:?int}
     */
    private static function ruleSettings(array $rule): array
    {
        $phrases = $level = null;
        foreach ($rule['triggers'] ?? [] as $t) {
            $cfg = $t['config'] ?? [];
            if (($t['trigger_type'] ?? null) === 'sentiment' && is_int($cfg['threshold'] ?? null)) {
                $level = $cfg['threshold'];
            } elseif (($t['trigger_type'] ?? null) === 'keyword_match') {
                $phrases = array_values($cfg['keywords'] ?? []);
            }
        }
        return [$phrases, $level];
    }

    /**
     * @param list<string>|null $phrases
     * @return list<array<string,mixed>>
     */
    private static function triggers(string $key, ?array $phrases, int $level): array
    {
        $out = [['trigger_type' => 'sentiment', 'config' => ['operator' => 'lt', 'threshold' => $level]]];
        if (self::RULES[$key]['phrases']) {
            $out[] = ['trigger_type' => 'keyword_match', 'config' => ['keywords' => array_values($phrases ?? []), 'match_logic' => 'any']];
        }
        return $out;
    }

    /**
     * The create body for one of the three team rules. Phrase rules need phrases, which the caller provides.
     *
     * @param list<string>|null $phrases
     * @return array<string,mixed>
     */
    private static function ruleBody(string $key, string $groupId, ?array $phrases = null, ?int $level = null): array
    {
        $d = self::RULES[$key];
        if ($d['phrases'] && !$phrases) {
            throw new InvalidRequestError($d['name'] . ' needs its phrases');
        }
        return [
            'name' => $d['name'], 'priority' => $d['priority'], 'match_logic' => $d['phrases'] ? 'all' : 'any',
            'enabled' => false, 'triggers' => self::triggers($key, $phrases, $level ?? $d['level']), 'group_ids' => [$groupId],
        ];
    }

    /**
     * @param array<string,mixed> $rule
     * @return list<array<string,mixed>>
     */
    private static function normTriggers(array $rule): array
    {
        return array_map(static fn ($t) => ['trigger_type' => $t['trigger_type'] ?? null, 'config' => $t['config'] ?? null], $rule['triggers'] ?? []);
    }

    /** Equal as JSON data: object keys in any order, list order kept. */
    private static function sameData(mixed $a, mixed $b): bool
    {
        return self::canon($a) === self::canon($b);
    }

    private static function canon(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        $out = array_map(self::canon(...), $v);
        if (!array_is_list($out)) {
            ksort($out);
        }
        return $out;
    }

    /** @param array<string,mixed> $row */
    private static function isIntegration(array $row): bool
    {
        return strtolower(trim((string) ($row['department'] ?? ''))) === self::INTEGRATION_DEPARTMENT;
    }

    /**
     * @param array<array<string,mixed>> $a
     * @param array<array<string,mixed>> $b
     */
    private static function sameMappings(array $a, array $b): bool
    {
        $norm = static function (array $ms): array {
            $out = [];
            foreach ($ms as $m) {
                $nums = array_values($m['monitored_numbers'] ?? []);
                if ($nums !== []) {
                    $out[(string) ($m['connector_id'] ?? '')] = array_merge($out[(string) ($m['connector_id'] ?? '')] ?? [], $nums);
                }
            }
            ksort($out);
            return $out;
        };
        return $norm($a) === $norm($b);
    }

    /**
     * @param list<TeamDraft> $teams
     * @return list<TeamDraft>
     */
    private static function dedupeTeams(array $teams): array
    {
        $seen = [];
        $out = [];
        foreach ($teams as $t) {
            if (!isset($seen[$t->locationId])) {
                $seen[$t->locationId] = true;
                $out[] = $t;
            }
        }
        return $out;
    }

    private static function expired(?string $when, \DateTimeImmutable $now): bool
    {
        if ($when === null || $when === '') {
            return false;
        }
        try {
            return new \DateTimeImmutable($when) < $now;
        } catch (\Exception) {
            return false;
        }
    }

    // ================================================================== reading the layout

    /**
     * Read the customer's layout back: Management, teams, groups, rules, connectors and what is
     * pending. A layout this SDK does not recognise (for example one built with 0.1.x) is returned
     * with what is missing listed in `$pending`.
     */
    public function getCustomer(string $companyId): Customer
    {
        self::checkCustomerRef($companyId);
        return $this->readLayout($companyId)->freeze();
    }

    private function readLayout(string $companyId): CustomerDraft
    {
        $this->requireAdmin();
        $c = $this->c;
        $company = Client::unwrap($c->companies->getCompany($companyId)) ?? [];
        $name = (string) ($company['company_name'] ?? '');
        $mgmtName = $name . self::MANAGEMENT_SUFFIX;
        $locs = [];
        foreach ($c->locations->iterCompanyLocations($companyId) as $x) {
            if ($x['is_active'] ?? true) {
                $locs[] = $x;
            }
        }
        usort($locs, static fn ($a, $b) => [(string) ($a['created_at'] ?? ''), (string) ($a['location_name'] ?? '')] <=> [(string) ($b['created_at'] ?? ''), (string) ($b['location_name'] ?? '')]);
        $cust = new CustomerDraft($companyId);
        foreach ($locs as $loc) {
            $kind = ($loc['location_name'] ?? null) === $mgmtName ? 'management' : 'team';
            $team = $this->readTeam((string) $loc['id'], (string) ($loc['location_name'] ?? ''), $kind);
            if ($kind === 'management' && $cust->management === null) {
                $cust->management = $team;
            } else {
                $cust->teams[] = $team;
            }
        }
        $cust->pending = $this->pending($cust);
        $cust->refreshedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        foreach (Client::unwrap($c->sso->listCompanyDomains($companyId)) ?? [] as $dom) {
            $cust->ssoDomainId = isset($dom['id']) ? (string) $dom['id'] : null;
            $ver = $dom['verification'] ?? [];
            $cust->ssoTxtRecord = ['name' => $ver['name'] ?? null, 'value' => $ver['value'] ?? null];
            break;
        }
        return $cust;
    }

    private function readTeam(string $locationId, string $name, string $kind): TeamDraft
    {
        $team = new TeamDraft($locationId, $name, $kind);
        $this->readGroupsRules($team);
        $this->readConnector($team);
        $team->readInCall = $this->callToken;
        return $team;
    }

    private function readGroupsRules(TeamDraft $team): void
    {
        $c = $this->c;
        $locationId = $team->locationId;
        $byName = [];
        foreach ($c->groups->iterUserGroups($locationId) as $g) {
            $byName[(string) ($g['group_name'] ?? '')] = (string) $g['id'];
        }
        foreach (self::TEAM_GROUPS as $f => $gname) {
            $team->groups[$f] = $byName[$gname] ?? null;
        }
        $rules = [];
        foreach ($c->firstAlert->iterAlertRules($locationId) as $r) {
            $rules[(string) ($r['name'] ?? '')] = (string) $r['id'];
        }
        foreach (self::RULES as $key => $d) {
            $team->rules[$key] = $rules[$d['name']] ?? null;
        }
    }

    private function readConnector(TeamDraft $team): void
    {
        $conns = iterator_to_array($this->c->connectors->iterLocationConnectors($team->locationId), false);
        usort($conns, static fn ($a, $b) => (self::RANK[$a['status'] ?? ''] ?? 5) <=> (self::RANK[$b['status'] ?? ''] ?? 5));
        if ($conns !== [] && ($conns[0]['status'] ?? null) !== 'inactive') {
            $team->setConnector($conns[0]);
        }
    }

    /** @return list<string> */
    private function pending(CustomerDraft $cust): array
    {
        $out = [];
        foreach (self::PHRASE_ALERTS as $key) {
            foreach ($cust->teams as $t) {
                if ($t->rule($key) === null) {
                    $out[] = $key;
                    break;
                }
            }
        }
        if ($cust->management === null) {
            $out[] = 'management location';
        } else {
            if ($cust->management->group('weekly_reports') === null) {
                $out[] = sprintf('%s: group %s', $cust->management->name, self::TEAM_GROUPS['weekly_reports']);
            }
            foreach (self::RULES as $k => $_) {
                if ($cust->management->rule($k)) {
                    $out[] = sprintf('%s: has alert rules (Management has none)', $cust->management->name);
                    break;
                }
            }
        }
        if ($cust->teams === []) {
            $out[] = 'team';
        }
        foreach ($cust->teams as $t) {
            foreach (self::TEAM_GROUPS as $f => $gname) {
                if ($t->group($f) === null) {
                    $out[] = sprintf('%s: group %s', $t->name, $gname);
                }
            }
            if ($t->rule('low_sentiment') === null) {
                $out[] = sprintf('%s: rule %s', $t->name, self::RULES['low_sentiment']['name']);
            }
        }
        return $out;
    }

    // ================================================================== create

    /**
     * Create the customer, or finish one an earlier run started.
     *
     * The company with all three products; the SSO domain claim (if `ssoDomain`); the first team
     * and "<Company> - Management"; the connector at each (if given); five groups on the team and
     * the weekly reports group at Management; the Low Sentiment rule, plus Customer Threat and
     * Upset Customer when their phrases are given, all switched off; Insights Hub with "monitor
     * all numbers" off. Alerts without phrases are listed in `Customer::$pending` and follow with
     * `setAlerts`. Store `companyId` and pass it on later runs: a company is never adopted by its
     * name alone.
     *
     * A connector that does not become active stops the helper at the end, once everything else is
     * built: AccountError with step "connectors". Run it again to finish.
     */
    public function createCustomer(CustomerSpec $spec): Customer
    {
        $c = $this->c;
        self::str($spec->companyName, 'companyName');
        self::checkPerson($spec->admin);
        self::str($spec->admin->phoneNumber, 'admin.phoneNumber');
        self::checkTeamSpec($spec->team);
        $alerts = self::checkAlerts($spec->alerts);
        self::checkConnectorLocal($spec->connector);
        foreach (['resellerId', 'companyCode', 'companyId', 'ssoDomain'] as $f) {
            if (self::str($spec->$f, $f, false) !== null && $spec->$f !== '' && in_array($f, ['resellerId', 'companyId'], true)) {
                Ids::requirePath(trim($spec->$f), $f);
            }
        }
        $mgmtName = $spec->companyName . self::MANAGEMENT_SUFFIX;
        if ($spec->team->name === $mgmtName) {
            throw new InvalidRequestError(sprintf('"%s" is the Management location; name the team differently', $mgmtName));
        }
        if ($spec->mfaOff) {
            if ($c->authMethod() === 'api_key') {
                throw new ApiKeyNotAllowedError(
                    'PATCH /companies/{companyId}',
                    'Switching sign-in codes off is not available with an API key (CustomerSpec mfaOff). Leave mfaOff false.',
                    null,
                    'updateCompany',
                );
            }
            if (!self::$mfaOffWarned) {
                self::$mfaOffWarned = true;
                @trigger_error('CustomerSpec mfaOff is deprecated and will be removed with password sign-in.', E_USER_DEPRECATED);
            }
        }
        $me = $this->requireAdmin();
        $this->checkConnector($spec->connector);
        $resellerId = $spec->resellerId ?: ($me['reseller_id'] ?? null);
        if (!$resellerId) {
            throw new InvalidRequestError('resellerId is required (this login has none)');
        }
        $this->verticalId($spec->team->vertical); // unknown verticals are refused before any write

        $result = new CustomerDraft('');
        $failures = [];
        $run = $this->run(static fn () => $result->freeze());
        try {
            $run->step = 'company';
            $company = $this->findCompany((string) $resellerId, $spec);
            if ($company === null) {
                $body = [
                    'company_name' => $spec->companyName,
                    'primary_admin_contact_name' => trim($spec->admin->firstName . ' ' . $spec->admin->lastName),
                    'primary_admin_contact_email' => $spec->admin->email,
                    'primary_admin_contact_phone' => $spec->admin->phoneNumber,
                    'enabled_products' => self::PRODUCT_KEYS,
                ];
                if ($spec->companyCode) {
                    $body['company_code'] = $spec->companyCode;
                }
                $company = Client::unwrap($c->companies->createCompany((string) $resellerId, $body));
                $result->created[] = 'company';
            } else {
                $result->existing[] = 'company';
                if (!($company['is_active'] ?? true)) {
                    if (!$spec->reactivate) {
                        throw new InvalidRequestError(sprintf('Company "%s" exists but is inactive (set reactivate: true to reactivate it)', $spec->companyName));
                    }
                    $c->companies->reactivateCompany((string) $company['id']);
                }
            }
            $companyId = $result->companyId = (string) $company['id'];

            $run->step = 'mfa';
            if ($spec->mfaOff) {
                $current = Client::unwrap($c->companies->getCompany($companyId)) ?? [];
                if (!empty($current['mfa_enforced'])) {
                    $c->companies->updateCompany($companyId, ['mfa_enforced' => false]);
                    if (!empty((Client::unwrap($c->companies->getCompany($companyId)) ?? [])['mfa_enforced'])) {
                        throw new ApiError(200, null, 'MFA is still on for the company after the update', null, null, null, true);
                    }
                }
            }

            $run->step = 'sso';
            if ($spec->ssoDomain) {
                $this->ensureDomain($companyId, $spec->ssoDomain, $result);
            }

            $run->step = 'products';
            $current = Client::unwrap($c->companies->getCompany($companyId)) ?? [];
            if (array_diff(self::PRODUCT_KEYS, $current['enabled_products'] ?? []) !== []) {
                $c->companies->addProducts($companyId, self::PRODUCT_KEYS);
            }

            $run->step = 'locations';
            $team = $this->ensureLocation($companyId, $spec->team->name, $spec->team, 'team', $spec->reactivate, $result);
            $mgmt = $this->ensureLocation($companyId, $mgmtName, $spec->team, 'management', $spec->reactivate, $result);
            $result->teams = [$team];
            $result->management = $mgmt;

            $run->step = 'connectors';
            if ($spec->connector !== null) {
                foreach ([$this->ensureConnector($team, $spec->connector, $result), $this->ensureConnector($mgmt, $spec->connector, $result)] as $f) {
                    if ($f !== null) {
                        $failures[] = $f;
                    }
                }
            } else {
                $this->readConnector($team);
                $this->readConnector($mgmt);
            }

            $run->step = 'groups';
            $this->ensureGroups($team, $result);
            $this->ensureGroups($mgmt, $result);

            $run->step = 'rules';
            $this->ensureRules($team, self::settingsFrom($alerts), $result);

            $run->step = 'insights_hub';
            $this->ensureInsightsHub($team);
            $this->monitorAllOff($mgmt->locationId);
            $result->pending = $this->pending($result);
            $result->refreshedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        self::raiseConnectorFailure($failures, $result->freeze());
        return $result->freeze();
    }

    /**
     * `$spec->companyId`, or the one company with this exact name whose primary contact email is
     * `$spec->admin->email`. Throws ConflictError, before any write, when the name is taken by another.
     *
     * @return array<string,mixed>|null
     */
    private function findCompany(string $resellerId, CustomerSpec $spec): ?array
    {
        $c = $this->c;
        if ($spec->companyId) {
            return Client::unwrap($c->companies->getCompany($spec->companyId));
        }
        $sameName = $c->companies->findCompanies($resellerId, $spec->companyName);
        if ($sameName === []) {
            return null;
        }
        $want = strtolower(trim($spec->admin->email));
        $matches = [];
        foreach ($sameName as $row) {
            $detail = Client::unwrap($c->companies->getCompany((string) $row['id'])) ?? [];
            if (strtolower(trim((string) ($detail['primary_admin_contact_email'] ?? ''))) === $want) {
                $matches[] = $detail;
            }
        }
        if (count($matches) === 1) {
            return $matches[0];
        }
        throw new ConflictError(409, ConflictError::COMPANY_NAME_CONFLICT, sprintf(
            'A company named "%s" already exists with a different primary contact. Pass companyId to use an existing company, or choose a different company name.',
            $spec->companyName,
        ), null, null, [], null, true);
    }

    private function ensureDomain(string $companyId, string $domain, CustomerDraft $result): void
    {
        $want = strtolower(trim($domain));
        $dom = null;
        foreach (Client::unwrap($this->c->sso->listCompanyDomains($companyId)) ?? [] as $d) {
            if (strtolower(trim((string) ($d['domain'] ?? ''))) === $want) {
                $dom = $d;
                break;
            }
        }
        if ($dom === null) {
            $dom = Client::unwrap($this->c->sso->claimCompanyDomain($companyId, ['domain' => $domain])) ?? [];
            $result->created[] = 'sso_domain';
        } else {
            $result->existing[] = 'sso_domain';
        }
        $result->ssoDomainId = isset($dom['id']) ? (string) $dom['id'] : null;
        $ver = $dom['verification'] ?? [];
        $result->ssoTxtRecord = ['name' => $ver['name'] ?? null, 'value' => $ver['value'] ?? null];
    }

    private function ensureLocation(string $companyId, string $name, TeamSpec $spec, string $kind, bool $reactivate, CustomerDraft $result): TeamDraft
    {
        $c = $this->c;
        $loc = $c->locations->findLocation($companyId, $name);
        if ($loc === null) {
            $loc = Client::unwrap($c->locations->createLocation($companyId, [
                'location_name' => $name, 'street' => $spec->street, 'city' => $spec->city, 'state' => $spec->state,
                'country' => $spec->country, 'zipcode' => $spec->zipcode, 'vertical_id' => $this->verticalId($spec->vertical),
                'enabled_products' => self::PRODUCT_KEYS,
            ]));
            $result->created[] = 'location:' . $name;
        } else {
            $result->existing[] = 'location:' . $name;
            if (!($loc['is_active'] ?? true)) {
                if (!$reactivate) {
                    throw new InvalidRequestError(sprintf('Location "%s" exists but is inactive (set reactivate: true to reactivate it)', $name));
                }
                $c->locations->reactivateLocation($companyId, (string) $loc['id']);
            }
            if (array_diff(self::PRODUCT_KEYS, $loc['enabled_products'] ?? []) !== []) {
                $c->locations->addProducts($companyId, (string) $loc['id'], self::PRODUCT_KEYS);
            }
        }
        return new TeamDraft((string) $loc['id'], $name, $kind);
    }

    private function ensureGroups(TeamDraft $team, CustomerDraft $result): void
    {
        $fields = $team->kind === 'team' ? array_keys(self::TEAM_GROUPS) : ['weekly_reports'];
        $existing = [];
        foreach ($this->c->groups->iterUserGroups($team->locationId) as $g) {
            $existing[(string) ($g['group_name'] ?? '')] = (string) $g['id'];
        }
        foreach ($fields as $f) {
            $gname = self::TEAM_GROUPS[$f];
            $gid = $existing[$gname] ?? null;
            if ($gid === null) {
                $gid = (string) Client::unwrap($this->c->groups->createUserGroup($team->locationId, ['group_name' => $gname]))['id'];
                $result->created[] = sprintf('group:%s:%s', $team->name, $gname);
            } else {
                $result->existing[] = sprintf('group:%s:%s', $team->name, $gname);
            }
            $team->groups[$f] = $gid;
        }
    }

    /**
     * @return array<string,array{0:?list<string>,1:?int}> rule key => phrases, level
     */
    private static function settingsFrom(?AlertSettings $alerts): array
    {
        $out = [];
        foreach (self::RULES as $key => $_) {
            $s = self::setting($alerts, $key);
            $out[$key] = $s !== null ? [self::cleanPhrases($s->phrases), $s->sentimentBelow] : [null, null];
        }
        return $out;
    }

    /**
     * Create missing rules (switched off) and apply the given phrases and levels to existing ones.
     * Returns the ids of the rules created or changed.
     *
     * @param array<string,array{0:?list<string>,1:?int}> $settings
     * @return list<string>
     */
    private function ensureRules(TeamDraft $team, array $settings, ?CustomerDraft $result): array
    {
        $fa = $this->c->firstAlert;
        $changed = [];
        $found = [];
        foreach ($fa->iterAlertRules($team->locationId) as $r) {
            $found[(string) ($r['name'] ?? '')] = $r;
        }
        foreach (self::RULES as $key => $d) {
            [$phrases, $level] = $settings[$key] ?? [null, null];
            $groupId = $team->group($d['group']);
            $row = $found[$d['name']] ?? null;
            if ($row === null) {
                if ($d['phrases'] && !$phrases) {
                    $team->rules[$key] = null;
                    continue; // pending until its phrases arrive
                }
                if (!$groupId) {
                    throw new InvalidRequestError(sprintf('%s: group %s is missing', $team->name, self::TEAM_GROUPS[$d['group']]));
                }
                $rule = Client::unwrap($fa->createAlertRule($team->locationId, self::ruleBody($key, $groupId, $phrases, $level))) ?? [];
                $team->rules[$key] = (string) $rule['id'];
                $changed[] = (string) $rule['id'];
                if ($result !== null) {
                    $result->created[] = sprintf('rule:%s:%s', $team->name, $d['name']);
                }
                continue;
            }
            if ($result !== null) {
                $result->existing[] = sprintf('rule:%s:%s', $team->name, $d['name']);
            }
            $rule = Client::unwrap($fa->getAlertRule($team->locationId, (string) $row['id'])) ?? [];
            $team->rules[$key] = (string) ($rule['id'] ?? $row['id']);
            $haveGroups = array_map(static fn ($g) => $g['id'] ?? null, $rule['groups'] ?? []);
            if ($groupId && !in_array($groupId, $haveGroups, true)) {
                $fa->addRuleGroups($team->locationId, (string) $row['id'], [$groupId]);
            }
            [$curPhrases, $curLevel] = self::ruleSettings($rule);
            $newPhrases = $phrases ?? $curPhrases;
            $newLevel = $level ?? ($curLevel ?? $d['level']);
            if ($d['phrases'] && !$newPhrases) {
                continue; // a phrase rule read back without phrases: leave it for a person to check
            }
            $want = self::triggers($key, $newPhrases, $newLevel);
            if (!self::sameData(self::normTriggers($rule), $want)) {
                $fa->updateAlertRule($team->locationId, (string) $row['id'], ['triggers' => $want]);
                if (!in_array((string) $row['id'], $changed, true)) {
                    $changed[] = (string) $row['id'];
                }
            }
        }
        return $changed;
    }

    private function ensureInsightsHub(TeamDraft $team): void
    {
        $ih = $this->c->insightsHub;
        $setup = Client::unwrap($ih->getInsightsHubSetup($team->locationId)) ?? [];
        $access = $setup['group_access'] ?? [];
        $gid = $team->group('insights_hub_access');
        if ($gid && !in_array($gid, $access, true)) {
            if (!$access && empty($setup['connector_mappings'])) {
                $ih->saveInsightsHubSetup($team->locationId, ['connector_mappings' => [], 'group_access' => [$gid]]);
            } else {
                $ih->addGroups($team->locationId, [$gid]);
            }
        }
        $this->monitorAllOff($team->locationId);
    }

    private function monitorAllOff(string $locationId): void
    {
        $cfg = Client::unwrap($this->c->insightsHub->getInsightsHubConfig($locationId)) ?? [];
        if (!empty($cfg['monitor_all_numbers'])) {
            $this->c->insightsHub->updateInsightsHubConfig($locationId, ['monitor_all_numbers' => false]);
        }
    }

    // ================================================================== connectors

    /**
     * The location's connector of this type for the same phone-system domain (best status first),
     * else one of this type with this name.
     *
     * @return array<string,mixed>|null
     */
    private function findConnector(string $locationId, ConnectorSpec $cs, string $name): ?array
    {
        $conns = $this->c->connectors;
        $rows = iterator_to_array($conns->iterLocationConnectors($locationId), false);
        usort($rows, static fn ($a, $b) => (self::RANK[$a['status'] ?? ''] ?? 5) <=> (self::RANK[$b['status'] ?? ''] ?? 5));
        $wantDomain = strtolower(trim((string) ($cs->config()['domain'] ?? '')));
        $byName = null;
        foreach ($rows as $row) {
            if (!empty($row['type']) && $row['type'] !== $cs->type) {
                continue;
            }
            $detail = Client::unwrap($conns->getConnector($locationId, (string) $row['id'])) ?? [];
            $haveDomain = strtolower(trim((string) (($detail['config'] ?? [])['domain'] ?? '')));
            if ($wantDomain !== '' && $haveDomain === $wantDomain) {
                return $detail;
            }
            if ($byName === null && ($detail['name'] ?? null) === $name) {
                $byName = $detail;
            }
        }
        return $byName;
    }

    /**
     * True when the found connector already has the settings given now (name and every non-secret
     * setting the platform reports back).
     *
     * @param array<string,mixed> $found
     */
    private static function unchanged(array $found, string $name, ConnectorSpec $cs): bool
    {
        if (($found['name'] ?? null) !== $name) {
            return false;
        }
        $have = $found['config'] ?? [];
        foreach ($cs->config() as $k => $v) {
            if (array_key_exists($k, $have) && !Secrets::isSecretName($k) && $have[$k] !== $v) {
                return false;
            }
        }
        return true;
    }

    /**
     * Find, repair or create the team's connector and record its status on the team. Returns the
     * ConnectorError or ConnectorTimeoutError when it did not become active (the caller throws it at
     * the end, once everything else is built), else null.
     */
    private function ensureConnector(TeamDraft $team, ConnectorSpec $cs, ?CustomerDraft $result): ?ConnectorError
    {
        $name = ($cs->name !== null && $cs->name !== '') ? $cs->name : $team->name . ' phone system';
        $conns = $this->c->connectors;
        $found = $this->findConnector($team->locationId, $cs, $name);
        $label = 'connector:' . $team->name;
        if ($found !== null && in_array($found['status'] ?? null, self::RUNNING, true) && self::unchanged($found, $name, $cs)) {
            if ($result !== null) {
                $result->existing[] = $label;
            }
            $team->setConnector($found);
            return null;
        }
        if ($found !== null && ($found['status'] ?? null) === 'connecting' && self::unchanged($found, $name, $cs)) {
            // Found still settling (an earlier run stopped at "connectors"): check it again, and restart it
            // once if it does not settle in time.
            if ($result !== null) {
                $result->existing[] = $label;
            }
            try {
                $conn = $conns->waitForStatus($team->locationId, (string) $found['id'], [...self::RUNNING, 'error'], $cs->timeout, false);
            } catch (ConnectorTimeoutError) {
                $conn = ['status' => 'connecting'];
            }
            try {
                if (!in_array($conn['status'] ?? null, self::RUNNING, true)) {
                    $conns->deactivateConnector($team->locationId, (string) $found['id'], true, $cs->timeout);
                    $conn = Client::unwrap($conns->reactivateConnector($team->locationId, (string) $found['id'], true, $cs->timeout)) ?? [];
                }
            } catch (ConnectorError $e) {
                $team->setConnector($e->connector ?? []);
                return $e;
            }
            $team->setConnector($conn);
            return null;
        }
        try {
            if ($found !== null) {
                // In error, stopped or changed: apply the settings (and key) given now, then restart.
                if ($result !== null) {
                    $result->existing[] = $label;
                    $result->existing[] = $label . ':updated';
                }
                $this->c->call('updateConnector', ['locationId' => $team->locationId, 'connectorId' => (string) $found['id']], [], ['name' => $name, 'config' => $cs->config()]);
                if (($found['status'] ?? null) === 'inactive') {
                    $conn = Client::unwrap($conns->reactivateConnector($team->locationId, (string) $found['id'], true, $cs->timeout)) ?? [];
                } else {
                    $conn = $conns->waitForStatus($team->locationId, (string) $found['id'], [...self::RUNNING, 'error'], $cs->timeout, false);
                    if (($conn['status'] ?? null) === 'error') {
                        $conns->deactivateConnector($team->locationId, (string) $found['id'], true, $cs->timeout);
                        $conn = Client::unwrap($conns->reactivateConnector($team->locationId, (string) $found['id'], true, $cs->timeout)) ?? [];
                    }
                }
            } else {
                if ($result !== null) {
                    $result->created[] = $label;
                }
                $made = $this->c->call('createConnector', ['locationId' => $team->locationId], [], ['name' => $name, 'type' => $cs->type, 'config' => $cs->config()]);
                $conn = $conns->waitForStatus($team->locationId, (string) Client::unwrap($made)['id'], [...self::RUNNING, 'error'], $cs->timeout);
            }
        } catch (ConnectorError $e) {
            $team->setConnector($e->connector ?? []); // recorded on the team; user lines need it active
            return $e;
        }
        $team->setConnector($conn);
        if (($conn['status'] ?? null) === 'error') {
            return ConnectorError::fromConnector($conn);
        }
        return null;
    }

    /** @param list<ConnectorError> $failures */
    private static function raiseConnectorFailure(array $failures, mixed $result): void
    {
        if ($failures !== []) {
            throw new AccountError('connectors', $result, $failures[0]);
        }
    }

    // ================================================================== teams and alerts

    /**
     * Add a further team: its location, connector (required; give the key in full each time),
     * groups, rules (copying the phrases and levels of the first team's rules, except where
     * `$alerts` sets them) and Insights Hub setup. The rules are created switched off.
     */
    public function addTeam(Customer|string $customer, TeamSpec $team, ConnectorSpec $connector, ?AlertSettings $alerts = null, bool $reactivate = false): Team
    {
        self::checkCustomerRef($customer);
        self::checkTeamSpec($team);
        self::checkConnectorLocal($connector, true);
        $alerts = self::checkAlerts($alerts);
        $this->requireAdmin();
        $this->checkConnector($connector, true);
        $cust = $this->resolve($customer);
        if ($cust->management !== null && $team->name === $cust->management->name) {
            throw new InvalidRequestError('That name is the Management location; name the team differently');
        }
        $this->verticalId($team->vertical);
        $settings = self::settingsFrom($alerts);
        $first = null;
        foreach ($cust->teams as $t) {
            if ($t->name !== $team->name) {
                $first = $t;
                break;
            }
        }
        $new = new TeamDraft('', $team->name);
        $failure = null;
        $run = $this->run(static fn () => $new->freeze());
        try {
            $run->step = 'copy_alerts';
            if ($first !== null) {
                $this->live($first); // its rule ids, from a live listing
                foreach (self::RULES as $key => $d) {
                    $rid = $first->rule($key);
                    if ($rid === null) {
                        continue;
                    }
                    [$phr, $lvl] = self::ruleSettings(Client::unwrap($this->c->firstAlert->getAlertRule($first->locationId, $rid)) ?? []);
                    [$givenPhr, $givenLvl] = $settings[$key];
                    $settings[$key] = [$givenPhr ?? ($d['phrases'] ? $phr : null), $givenLvl ?? $lvl];
                }
            }
            $run->step = 'location';
            $made = $this->ensureLocation($cust->companyId, $team->name, $team, 'team', $reactivate, $cust);
            $new->locationId = $made->locationId;
            $run->step = 'connector';
            $failure = $this->ensureConnector($new, $connector, $cust);
            $run->step = 'groups';
            $this->ensureGroups($new, $cust);
            $run->step = 'rules';
            $this->ensureRules($new, $settings, $cust);
            $run->step = 'insights_hub';
            $this->ensureInsightsHub($new);
            $at = null;
            foreach ($cust->teams as $i => $t) {
                if ($t->locationId === $new->locationId) {
                    $at = $i;
                }
            }
            if ($at === null) {
                $cust->teams[] = $new;
            } else {
                $cust->teams[$at] = $new;
            }
            $cust->pending = $this->pending($cust);
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        self::raiseConnectorFailure($failure !== null ? [$failure] : [], $new->freeze());
        return $new->freeze();
    }

    /**
     * Create or update the three rules' phrases and sentiment levels on one team or on every team.
     * Anything left as null is kept. Existing rules keep their on or off state; a rule created
     * here (one that was pending its phrases) starts switched off: `activateAlerts` switches it on.
     * Returns the ids of the rules created or changed.
     *
     * @return list<string>
     */
    public function setAlerts(Customer|string $customer, AlertSettings $alerts, Team|string|null $team = null): array
    {
        self::checkCustomerRef($customer);
        self::checkTeamRef($team, false);
        $alerts = self::checkAlerts($alerts);
        if ($alerts->customerThreat === null && $alerts->upsetCustomer === null && $alerts->lowSentiment === null) {
            throw new InvalidRequestError('alerts sets nothing: give at least one AlertSetting');
        }
        if ($team !== null) {
            $this->earlyTeam($customer, $team);
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $teams = array_map(fn (TeamDraft $t) => $this->live($t, self::ALERT_GROUPS), $this->teamsFor($cust, $team));
        $settings = self::settingsFrom($alerts);
        $changed = [];
        $run = $this->run(static function () use (&$changed) {
            return $changed;
        });
        try {
            foreach ($teams as $t) {
                $run->step = 'rules:' . $t->name;
                array_push($changed, ...$this->ensureRules($t, $settings, null));
            }
            $cust->pending = $this->pending($cust);
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $changed;
    }

    /**
     * Attach a phone system to a customer created without one: the named team, or the first team
     * and Management. Refuses (InvalidRequestError, before any write) where an active connector
     * exists. Returns the teams it attached.
     *
     * @return list<Team>
     */
    public function setConnector(Customer|string $customer, ConnectorSpec $connector, Team|string|null $team = null): array
    {
        self::checkCustomerRef($customer);
        self::checkTeamRef($team, false);
        self::checkConnectorLocal($connector, true);
        if ($team !== null) {
            $this->earlyTeam($customer, $team);
        }
        $this->requireAdmin();
        $this->checkConnector($connector, true);
        $cust = $this->resolve($customer);
        if ($team !== null) {
            $targets = [$this->team($cust, $team)];
        } else {
            if ($cust->teams === []) {
                throw new InvalidRequestError('This customer has no team');
            }
            $targets = array_merge([$cust->teams[0]], $cust->management !== null ? [$cust->management] : []);
        }
        $todo = [];
        foreach ($targets as $t) {
            $name = ($connector->name !== null && $connector->name !== '') ? $connector->name : $t->name . ' phone system';
            $found = $this->findConnector($t->locationId, $connector, $name);
            $active = [];
            foreach ($this->c->connectors->iterLocationConnectors($t->locationId) as $x) {
                if (in_array($x['status'] ?? null, self::RUNNING, true)) {
                    $active[] = $x;
                }
            }
            $same = $found !== null && in_array($found['status'] ?? null, self::RUNNING, true) && self::unchanged($found, (string) ($found['name'] ?? ''), $connector);
            if ($active !== [] && !$same) {
                throw new InvalidRequestError(sprintf('%s already has an active connector', $t->name));
            }
            if ($same) {
                $t->setConnector($found);
                continue; // already attached: nothing to do
            }
            $todo[] = $t;
        }
        $run = $this->run(static fn () => array_map(static fn (TeamDraft $t) => $t->freeze(), $targets));
        $failures = [];
        try {
            foreach ($todo as $t) {
                $run->step = 'connector:' . $t->name;
                $failure = $this->ensureConnector($t, $connector, $cust);
                if ($failure !== null) {
                    $failures[] = $failure;
                }
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        $frozen = array_map(static fn (TeamDraft $t) => $t->freeze(), $targets);
        self::raiseConnectorFailure($failures, $frozen);
        return $frozen;
    }

    /**
     * Switch the rules on for every team. A team does not need a manager: its alerts then show in the
     * app only, and the team is listed under `noManager` with the alert groups that have none.
     */
    public function activateAlerts(Customer|string $customer, Team|string|null $team = null): AlertActivation
    {
        self::checkCustomerRef($customer);
        self::checkTeamRef($team, false);
        if ($team !== null) {
            $this->earlyTeam($customer, $team);
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $on = [];
        $noManager = [];
        $people = $this->index($cust);
        $managers = [];
        foreach ($people as $p) {
            if ($p->license === 'base_manager') {
                $managers[$p->id] = true;
            }
        }
        $run = $this->run(static function () use (&$on, &$noManager) {
            return new AlertActivation($on, $noManager);
        });
        $touched = array_map(fn (TeamDraft $t) => $this->live($t), $this->teamsFor($cust, $team));
        try {
            foreach ($touched as $t) {
                $run->step = 'activate:' . $t->name;
                $missing = [];
                foreach (self::ALERT_GROUPS as $f) {
                    $gid = $t->group($f);
                    $has = false;
                    if ($gid) {
                        $grp = Client::unwrap($this->c->groups->getUserGroup($t->locationId, $gid)) ?? [];
                        foreach ($grp['members'] ?? [] as $m) {
                            if (isset($managers[(string) ($m['id'] ?? '')])) {
                                $has = true;
                            }
                        }
                    }
                    if (!$has) {
                        $missing[] = self::TEAM_GROUPS[$f];
                    }
                }
                if ($missing !== []) {
                    $noManager[] = new NoManagerTeam($t->locationId, $t->name, $missing);
                }
                foreach (self::RULES as $key => $_) {
                    $rid = $t->rule($key);
                    if (!$rid) {
                        continue;
                    }
                    $rule = Client::unwrap($this->c->firstAlert->getAlertRule($t->locationId, $rid)) ?? [];
                    if (empty($rule['enabled'])) {
                        $this->c->firstAlert->updateAlertRule($t->locationId, $rid, ['enabled' => true]);
                        $on[] = $rid;
                    }
                }
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return new AlertActivation($on, $noManager);
    }

    // ================================================================== people: reading

    /**
     * Everyone at the customer's locations, with products and groups per location, lines and license.
     *
     * @return array<string,PersonRecord>
     */
    private function index(CustomerDraft $cust, bool $includeInactive = false): array
    {
        $c = $this->c;
        $people = [];
        foreach ($this->locations($cust) as $t) {
            foreach ($c->users->iterLocationUsers($t->locationId) as $r) {
                $id = (string) $r['id'];
                $p = $people[$id] ??= new PersonRecord($id, (string) ($r['email'] ?? ''), $r['status'] ?? null);
                $p->locs[$t->locationId] = ['products' => array_values($r['enabled_products'] ?? []), 'groups' => array_values($r['groups'] ?? [])];
            }
        }
        foreach ($c->users->iterCompanyUsers($cust->companyId) as $u) {
            $p = $people[(string) ($u['id'] ?? '')] ?? null;
            if ($p !== null) {
                $p->department = $u['department'] ?? null;
                $p->status = $u['status'] ?? $p->status;
                $p->invitedAt = $u['invited_at'] ?? null;
                $p->inviteExpiresAt = $u['invite_expires_at'] ?? null;
            }
        }
        if (!$includeInactive) {
            $people = array_filter($people, static fn (PersonRecord $p) => $p->active());
        }
        foreach ($people as $p) {
            if ($p->active()) {
                $p->mappings = array_values(Client::unwrap($c->users->getUserNumberMappings($cust->companyId, $p->id)) ?? []);
            }
            $this->classify($cust, $p);
        }
        $this->lastIndex = $people; // what the latest read in this call saw (for Member::$teams)
        return $people;
    }

    /** @var array<string,PersonRecord> */
    private array $lastIndex = [];

    /**
     * All of the person's teams as the latest read in this call saw them.
     *
     * @param list<string> $fallback
     * @return list<string>
     */
    private function currentTeams(string $uid, array $fallback): array
    {
        return isset($this->lastIndex[$uid]) ? array_values($this->lastIndex[$uid]->teams) : $fallback;
    }

    private function classify(CustomerDraft $cust, PersonRecord $p): void
    {
        $teamIds = array_map(static fn (TeamDraft $t) => $t->locationId, $cust->teams);
        $mgmt = $cust->management?->locationId;
        $alertNames = array_map(static fn (string $f) => self::TEAM_GROUPS[$f], self::ALERT_GROUPS);
        $p->teams = array_values(array_filter($teamIds, static fn (string $lid) => isset($p->locs[$lid])));
        if (self::isIntegration(['department' => $p->department])) {
            $p->license = 'integration';
            return;
        }
        $allThree = false;
        foreach ($p->locs as $v) {
            if (array_diff(self::PRODUCT_KEYS, $v['products']) === []) {
                $allThree = true;
            }
        }
        $inAlertGroups = false;
        foreach ($p->teams as $lid) {
            if (array_intersect($p->locs[$lid]['groups'], $alertNames) !== []) {
                $inAlertGroups = true;
            }
        }
        $onMgmt = $mgmt !== null && isset($p->locs[$mgmt]);
        if ($allThree && $onMgmt && $inAlertGroups) {
            $p->license = 'base_manager';
            return;
        }
        $conn = [];
        foreach ($cust->teams as $t) {
            $conn[$t->locationId] = $t->connectorId;
        }
        $ownLine = false;
        foreach ($p->teams as $lid) {
            if (!empty($conn[$lid]) && $p->numbers($conn[$lid]) !== []) {
                $ownLine = true;
            }
        }
        // After Call, and First Alert for the alerts assigned to them: in no alert group, so they see no
        // others. After Call alone is a Base User too (set up before 0.5.1).
        $productsOk = $p->teams !== [];
        foreach ($p->teams as $lid) {
            $products = $p->locs[$lid]['products'];
            sort($products);
            if ($products !== [self::AFTER_CALL] && ($inAlertGroups || $products !== self::BASE_USER_PRODUCTS)) {
                $productsOk = false;
            }
        }
        if ($productsOk && $ownLine && !$onMgmt) {
            $p->license = 'base_user';
            return;
        }
        $p->license = 'other';
    }

    private static function member(PersonRecord $p): MemberDraft
    {
        return new MemberDraft($p->id, $p->email, $p->license, $p->teams, $p->numbers());
    }

    /** @return array{0:PersonRecord,1:array<string,PersonRecord>} */
    private function person(CustomerDraft $cust, string $userId, bool $includeInactive = false): array
    {
        $people = $this->index($cust, $includeInactive);
        $p = $people[$userId] ?? null;
        if ($p === null) {
            throw new InvalidRequestError(sprintf("User %s is not at any of this customer's locations", $userId));
        }
        return [$p, $people];
    }

    /**
     * People who hold a team's lines: its Base Managers and integration users.
     *
     * @param array<string,PersonRecord> $people
     * @param list<string> $exclude
     * @return list<PersonRecord>
     */
    private static function holders(TeamDraft $team, array $people, array $exclude = []): array
    {
        $out = [];
        foreach ($people as $p) {
            if ($p->active() && !in_array($p->id, $exclude, true) && in_array($team->locationId, $p->teams, true)
                && in_array($p->license, ['base_manager', 'integration'], true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * The team line this person owns: anyone active on the team, not a Base Manager or integration
     * user, with After Call on there and exactly one number on its connector. A Base User normally;
     * also someone read back as "other" (for example added to an alert group in the app),
     * whose line is never taken away.
     */
    private static function ownedLine(PersonRecord $p, TeamDraft $team): ?string
    {
        if (!$p->active() || in_array($p->license, ['base_manager', 'integration'], true) || !$team->connectorId
            || !in_array($team->locationId, $p->teams, true) || !in_array(self::AFTER_CALL, $p->locs[$team->locationId]['products'], true)) {
            return null;
        }
        $nums = $p->numbers($team->connectorId);
        return count($nums) === 1 ? $nums[0] : null;
    }

    /**
     * user id => the team line they own.
     *
     * @param array<string,PersonRecord> $people
     * @param list<string> $exclude
     * @return array<string,string>
     */
    private static function owners(TeamDraft $team, array $people, array $exclude = []): array
    {
        $out = [];
        foreach ($people as $p) {
            if (in_array($p->id, $exclude, true)) {
                continue;
            }
            $line = self::ownedLine($p, $team);
            if ($line !== null) {
                $out[$p->id] = $line;
            }
        }
        return $out;
    }

    /**
     * A team's lines: the line of every person who owns one there (see ownedLine).
     *
     * @param array<string,PersonRecord> $people
     * @param list<string> $exclude
     * @return list<string>
     */
    private static function teamLines(TeamDraft $team, array $people, array $exclude = []): array
    {
        return self::uniq(array_values(self::owners($team, $people, $exclude)));
    }

    /**
     * Refuse, before any write, to give an existing person a different license through an add*
     * helper: that would take away lines they hold. changeLicense converts Base Users and Base
     * Managers. A person read back as "other" (for example one an earlier run of this helper left
     * part-way) is accepted when the helper cannot take anything away from them.
     */
    private function checkExisting(CustomerDraft $cust, string $email, string $target): void
    {
        $found = $this->c->users->findUserByEmail($cust->companyId, $email);
        if ($found === null) {
            return;
        }
        $p = $this->index($cust, true)[(string) $found['id']] ?? null;
        if ($p === null || !$p->active() || $p->license === $target) {
            return;
        }
        $mgmt = $cust->management?->locationId;
        $onMgmt = $mgmt !== null && isset($p->locs[$mgmt]);
        if ($p->license === 'other') {
            $nums = self::uniq($p->numbers());
            if ($target === 'base_user' && count($nums) <= 1 && !$onMgmt) {
                return;
            }
            if ($target === 'base_manager' && ($nums === [] || $onMgmt)) {
                return;
            }
            if ($target === 'integration' && $nums === []) {
                return;
            }
        }
        $hint = in_array($target, ['base_user', 'base_manager'], true) && in_array($p->license, ['base_user', 'base_manager'], true)
            ? 'use changeLicense' : 'remove them first, or use another person';
        throw new InvalidRequestError(sprintf('%s is already set up as "%s", not "%s": %s', $email, $p->license, $target, $hint));
    }

    /**
     * Notes for the teams whose alert groups this person leaves with no Base Manager in them.
     *
     * @param array<string,PersonRecord> $people
     * @param list<string> $teamIds
     * @return list<string>
     */
    private function emptiedGroups(CustomerDraft $cust, array $people, string $uid, array $teamIds): array
    {
        $notes = [];
        $p = $people[$uid] ?? null;
        foreach ($cust->teams as $t) {
            if ($p === null || !in_array($t->locationId, $teamIds, true) || !isset($p->locs[$t->locationId])) {
                continue;
            }
            $empty = [];
            foreach (self::ALERT_GROUPS as $f) {
                $name = self::TEAM_GROUPS[$f];
                if (!in_array($name, $p->locs[$t->locationId]['groups'], true)) {
                    continue;
                }
                $other = false;
                foreach ($people as $q) {
                    if ($q->id !== $uid && $q->active() && $q->license === 'base_manager' && isset($q->locs[$t->locationId])
                        && in_array($name, $q->locs[$t->locationId]['groups'], true)) {
                        $other = true;
                        break;
                    }
                }
                if (!$other) {
                    $empty[] = $name;
                }
            }
            if ($empty !== []) {
                $notes[] = sprintf('%s has no Base Manager left in %s; its alerts were not changed.', $t->name, implode(', ', $empty));
            }
        }
        return $notes;
    }

    /**
     * Everyone active at the customer's locations, with license, teams and lines.
     *
     * `$license`: "base_user", "base_manager", "integration" or "other". A Base User has After Call
     * and First Alert on (or After Call alone), is in no alert group and has their own line mapped; a Base Manager has all three products, is on Management and is
     * in the alert groups of at least one team; an integration user is tagged as one; anyone else
     * is "other", listed so it can be corrected.
     *
     * @return list<Member>
     */
    public function listMembers(Customer|string $customer, ?string $license = null, Team|string|null $team = null): array
    {
        self::checkCustomerRef($customer);
        self::checkTeamRef($team, false);
        if ($license !== null && !in_array($license, self::LICENSES, true)) {
            throw new InvalidRequestError(sprintf('license: one of [%s]', implode(', ', self::LICENSES)));
        }
        if ($team !== null) {
            $this->earlyTeam($customer, $team);
        }
        $this->requireAdmin();
        return $this->members($this->resolve($customer), $license, $team);
    }

    /** @return list<Member> */
    private function members(CustomerDraft $cust, ?string $license, Team|string|null $team): array
    {
        $lid = $team !== null ? $this->team($cust, $team)->locationId : null;
        $out = [];
        foreach ($this->index($cust) as $p) {
            if ($license !== null && $p->license !== $license) {
                continue;
            }
            if ($lid !== null && !in_array($lid, $p->teams, true)) {
                continue;
            }
            $out[] = self::member($p)->freeze();
        }
        return $out;
    }

    /** People by license and the number of teams (Management is not counted). */
    public function licenseReport(Customer|string $customer): LicenseReport
    {
        self::checkCustomerRef($customer);
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $by = array_fill_keys(self::LICENSES, []);
        foreach ($this->members($cust, null, null) as $m) {
            $by[$m->license][] = $m;
        }
        return new LicenseReport(count($by['base_user']), count($by['base_manager']), count($by['integration']), count($by['other']), count($cust->teams), $by);
    }

    // ================================================================== people: low-level steps

    /**
     * Find or create the person (never emailing an invitation here) and make sure they are on
     * `$locationIds`. Returns [id, created, company user].
     *
     * @param list<string> $locationIds
     * @return array{0:string,1:bool,2:array<string,mixed>}
     */
    private function ensureUser(CustomerDraft $cust, PersonSpec $person, array $locationIds): array
    {
        $users = $this->c->users;
        $found = $users->findUserByEmail($cust->companyId, $person->email);
        if ($found === null) {
            $body = [
                'email' => $person->email, 'first_name' => $person->firstName, 'last_name' => $person->lastName,
                'role' => 'frontline_user', 'location_ids' => $locationIds,
                'send_invitation' => false, 'auth_method' => $person->authMethod,
            ];
            if ($person->phoneNumber) {
                $body['phone_number'] = $person->phoneNumber;
            }
            $row = Client::unwrap($users->createCompanyUser($cust->companyId, $body)) ?? [];
            $row['status'] ??= 'invited';
            return [(string) $row['id'], true, $row];
        }
        $uid = (string) $found['id'];
        if (($found['status'] ?? null) === 'deactivated') {
            $users->reactivateCompanyUser($cust->companyId, $uid);
        }
        $detail = Client::unwrap($users->getCompanyUser($cust->companyId, $uid)) ?? [];
        if (($detail['role'] ?? null) !== 'frontline_user') {
            throw new InvalidRequestError(sprintf('%s has role %s; licensed people are frontline users', $person->email, (string) ($detail['role'] ?? 'unknown')));
        }
        $this->addLocations($cust, $uid, $locationIds, $detail);
        return [$uid, false, $detail];
    }

    /**
     * @param list<string> $locationIds
     * @param array<string,mixed>|null $detail
     */
    private function addLocations(CustomerDraft $cust, string $uid, array $locationIds, ?array $detail = null): void
    {
        $detail ??= Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $uid)) ?? [];
        $have = array_map(static fn ($x) => (string) ($x['location_id'] ?? ''), $detail['locations'] ?? []);
        foreach ($locationIds as $lid) {
            if (!in_array($lid, $have, true)) {
                $this->c->users->updateCompanyUser($cust->companyId, $uid, ['location_ids' => self::uniq(array_merge($have, $locationIds))]);
                return;
            }
        }
    }

    /** @param list<string> $locationIds */
    private function removeLocations(CustomerDraft $cust, string $uid, array $locationIds): void
    {
        $detail = Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $uid)) ?? [];
        $have = array_map(static fn ($x) => (string) ($x['location_id'] ?? ''), $detail['locations'] ?? []);
        $keep = array_values(array_filter($have, static fn (string $x) => !in_array($x, $locationIds, true)));
        if ($keep !== $have) {
            $this->c->users->updateCompanyUser($cust->companyId, $uid, ['location_ids' => $keep]);
        }
    }

    /** @param list<string> $keys */
    private function productsOn(string $locationId, string $uid, array $keys): void
    {
        $row = Client::unwrap($this->c->users->getLocationUser($locationId, $uid)) ?? [];
        $have = $row['enabled_products'] ?? [];
        foreach ($keys as $key) {
            if (!in_array($key, $have, true)) {
                $this->c->products->enableUserProduct($locationId, $uid, $key);
            }
        }
    }

    /** @param list<string> $keys */
    private function productsOff(string $locationId, string $uid, array $keys): void
    {
        $row = Client::unwrap($this->c->users->getLocationUser($locationId, $uid)) ?? [];
        $have = $row['enabled_products'] ?? [];
        foreach ($keys as $key) {
            if (in_array($key, $have, true)) {
                $this->c->products->disableUserProduct($locationId, $uid, $key);
            }
        }
    }

    /** @param list<?string> $groupIds */
    private function joinGroups(string $locationId, string $uid, array $groupIds): void
    {
        foreach ($groupIds as $g) {
            if (!$g) {
                throw new InvalidRequestError('A group the person should join is missing; run createCustomer again');
            }
        }
        $want = array_values($groupIds);
        $current = $this->c->groups->userGroupIds($locationId, $uid);
        if (array_diff($want, $current) !== []) {
            $this->c->groups->setUserGroupMembership($locationId, $uid, ['group_ids' => self::uniq(array_merge($current, $want))]);
        }
    }

    /** @param list<string>|null $groupIds null leaves every group at the location */
    private function leaveGroups(string $locationId, string $uid, ?array $groupIds = null): void
    {
        $current = $this->c->groups->userGroupIds($locationId, $uid);
        $keep = $groupIds === null ? [] : array_values(array_filter($current, static fn (string $g) => !in_array($g, $groupIds, true)));
        if ($keep !== $current) {
            $this->c->groups->setUserGroupMembership($locationId, $uid, ['group_ids' => $keep]);
        }
    }

    /** Alert email off for a person the helpers create. Someone who has signed in keeps their own choice. */
    private function emailOff(string $locationId, string $uid, bool $created, ?string $status): void
    {
        if (!($created || $status === 'invited')) {
            return;
        }
        $prefs = $this->c->firstAlert->getAlertNotificationPreferences($locationId, $uid) ?? [];
        if ((($prefs['emailNotifications'] ?? [])['masterEnabled'] ?? null) !== false) {
            $this->c->firstAlert->setAlertEmailPreferences($locationId, $uid, ['masterEnabled' => false, 'alerts' => []]);
        }
    }

    /** @param list<array<string,mixed>> $mappings */
    private function setMappings(CustomerDraft $cust, string $uid, array $mappings): void
    {
        try {
            $this->c->users->setUserNumberMappings($cust->companyId, $uid, ['mappings' => $mappings]);
        } catch (ValidationError|ConflictError $e) {
            throw new ExtensionMappingError($uid, $e);
        }
    }

    /**
     * Set (`$replace`) or add to the person's numbers on one connector; other connectors are kept.
     *
     * @param list<string> $numbers
     * @param list<array<string,mixed>>|null $current
     */
    private function map(CustomerDraft $cust, string $uid, string $connectorId, array $numbers, ?array $current = null, bool $replace = true): void
    {
        $current ??= array_values(Client::unwrap($this->c->users->getUserNumberMappings($cust->companyId, $uid)) ?? []);
        $have = Mappings::numbersFor($current, $connectorId);
        $target = $replace ? array_values($numbers) : self::uniq(array_merge($have, $numbers));
        if ($target === $have) {
            return;
        }
        $others = array_values(array_filter($current, static fn ($m) => ($m['connector_id'] ?? null) !== $connectorId));
        $this->setMappings($cust, $uid, Mappings::edit($others, $connectorId, $target));
    }

    /** The last step: email the invitation to a person who has none yet. */
    private function invite(CustomerDraft $cust, string $uid, bool $invite): bool
    {
        if (!$invite) {
            return false;
        }
        $detail = Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $uid)) ?? [];
        if (($detail['status'] ?? null) !== 'invited' || !empty($detail['invited_at'])) {
            return false;
        }
        $this->c->users->resendInvitation($cust->companyId, $uid);
        return true;
    }

    /** @return list<string> */
    private function faNumbers(TeamDraft $team): array
    {
        $cfg = Client::unwrap($this->c->firstAlert->getFirstAlertConfig($team->locationId)) ?? [];
        return Mappings::numbersFor($cfg['connector_mappings'] ?? [], $team->connectorId);
    }

    /** @return list<string> */
    private function ihNumbers(TeamDraft $team): array
    {
        $setup = Client::unwrap($this->c->insightsHub->getInsightsHubSetup($team->locationId)) ?? [];
        return Mappings::numbersFor($setup['connector_mappings'] ?? [], $team->connectorId);
    }

    /**
     * A team line onto First Alert, Insights Hub and every holder of the team's lines.
     *
     * @param array<string,PersonRecord> $people
     * @param list<string> $exclude
     */
    private function attachLine(CustomerDraft $cust, TeamDraft $team, string $line, array $people, array $exclude = []): void
    {
        $cid = (string) $team->connectorId;
        if (!in_array($line, $this->faNumbers($team), true)) {
            $this->c->firstAlert->addMonitoredNumbers($team->locationId, $cid, [$line]);
        }
        if (!in_array($line, $this->ihNumbers($team), true)) {
            $this->c->insightsHub->addNumbers($team->locationId, $cid, [$line]);
        }
        foreach (self::holders($team, $people, $exclude) as $h) {
            if (!in_array($line, $h->numbers($cid), true)) {
                $this->map($cust, $h->id, $cid, [$line], $h->mappings, false);
            }
        }
    }

    /**
     * Take a team line off its holders, First Alert and Insights Hub, unless another Base User at
     * the team still holds it. Returns true when it was released.
     *
     * @param array<string,PersonRecord> $people
     */
    private function releaseLine(CustomerDraft $cust, TeamDraft $team, string $line, array $people, string $leaving): bool
    {
        if (!$team->connectorId) {
            return false;
        }
        if (in_array($line, self::owners($team, $people, [$leaving]), true)) {
            return false;
        }
        foreach (self::holders($team, $people, [$leaving]) as $h) {
            $have = $h->numbers($team->connectorId);
            if (in_array($line, $have, true)) {
                $this->map($cust, $h->id, $team->connectorId, array_values(array_filter($have, static fn (string $n) => $n !== $line)), $h->mappings);
            }
        }
        if (in_array($line, $this->faNumbers($team), true)) {
            $this->c->firstAlert->removeMonitoredNumbers($team->locationId, $team->connectorId, [$line]);
        }
        if (in_array($line, $this->ihNumbers($team), true)) {
            $this->c->insightsHub->removeNumbers($team->locationId, $team->connectorId, [$line]);
        }
        return true;
    }

    private function needConnector(TeamDraft $team): string
    {
        if (!$team->connectorId) {
            throw new InvalidRequestError(sprintf('%s has no connector: attach one with setConnector', $team->name));
        }
        return $team->connectorId;
    }

    /**
     * Management and each team: products, groups, alert email off, lines. Returns the lines held.
     *
     * @param list<TeamDraft> $teams
     * @return list<string>
     */
    private function managerSetup(CustomerDraft $cust, string $uid, array $teams, ?string $line, bool $companyReports, bool $created, ?string $status, Run $run): array
    {
        $mgmt = $cust->management;
        assert($mgmt !== null);
        $run->step = 'products';
        foreach (array_merge($teams, [$mgmt]) as $t) {
            $this->productsOn($t->locationId, $uid, self::PRODUCT_KEYS);
        }
        $run->step = 'groups';
        foreach ($teams as $t) {
            $this->joinGroups($t->locationId, $uid, array_map(static fn (string $f) => $t->group($f), array_keys(self::TEAM_GROUPS)));
        }
        if ($companyReports) {
            $this->joinGroups($mgmt->locationId, $uid, [$mgmt->group('weekly_reports')]);
        }
        $run->step = 'alert_email';
        foreach ($teams as $t) {
            $this->emailOff($t->locationId, $uid, $created, $status);
        }
        $run->step = 'lines';
        $people = $this->index($cust);
        $current = array_values(Client::unwrap($this->c->users->getUserNumberMappings($cust->companyId, $uid)) ?? []);
        $mappings = $current;
        if ($line !== null) {
            $mappings = Mappings::edit(
                array_values(array_filter($mappings, static fn ($m) => ($m['connector_id'] ?? null) !== $mgmt->connectorId)),
                $this->needConnector($mgmt),
                self::uniq(array_merge(Mappings::numbersFor($current, $mgmt->connectorId), [$line])),
            );
        }
        foreach ($teams as $t) {
            if ($t->connectorId) {
                $mappings = Mappings::edit($mappings, $t->connectorId, self::teamLines($t, $people, [$uid]));
            }
        }
        if (!self::sameMappings($mappings, $current)) {
            $this->setMappings($cust, $uid, $mappings);
        }
        return Mappings::numbersFor($mappings);
    }

    // ================================================================== people: helpers

    /**
     * Add a Base User: created without an invitation, After Call on, First Alert on for the alerts
     * assigned to them (they join no alert group, so they see no others), their line mapped on the
     * team's connector and added to the team's First Alert and Insights Hub lines and to every Base
     * Manager and integration user of the team, then the invitation (if `$invite`). If the line
     * cannot be mapped, AccountError (cause ExtensionMappingError) is thrown and no invitation is sent.
     */
    public function addBaseUser(Customer|string $customer, PersonSpec $person, Team|string $team, string $line, bool $invite = true): Member
    {
        self::checkCustomerRef($customer);
        self::checkPerson($person);
        self::checkTeamRef($team);
        $line = self::line($line);
        $this->earlyTeam($customer, $team);
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $t = $this->team($cust, $team);
        $this->needConnector($t);
        $this->checkExisting($cust, $person->email, 'base_user');
        $result = new MemberDraft('', $person->email, 'base_user', [$t->locationId], [$line]);
        $run = $this->run(static fn () => $result->freeze());
        try {
            $run->step = 'monitor_all';
            $this->monitorAllOff($t->locationId);
            $run->step = 'user';
            [$uid, $created, $detail] = $this->ensureUser($cust, $person, [$t->locationId]);
            $result->userId = $uid;
            $result->created = $created;
            $run->step = 'products';
            $this->productsOn($t->locationId, $uid, self::BASE_USER_PRODUCTS);
            $run->step = 'alert_email';
            $this->emailOff($t->locationId, $uid, $created, $detail['status'] ?? null);
            $run->step = 'line';
            $this->map($cust, $uid, (string) $t->connectorId, [$line]);
            $run->step = 'team_lines';
            $this->attachLine($cust, $t, $line, $this->index($cust), [$uid]);
            $run->step = 'invitation';
            $result->invited = $this->invite($cust, $uid, $invite);
            $result->teams = $this->currentTeams($uid, $result->teams);
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /**
     * Add a Base Manager on each team and on Management: all three products; their own line at
     * Management (if `$line`); every Base User line of each team; the three alert groups, Insights
     * Hub Access and Insights Hub Weekly Reports of each team (and the company-wide weekly reports
     * group with `$companyReports`); alert email off. The invitation is sent last.
     *
     * @param list<Team|string> $teams one or more teams
     */
    public function addBaseManager(Customer|string $customer, PersonSpec $person, iterable $teams, ?string $line = null, bool $companyReports = false, bool $invite = true): Member
    {
        self::checkCustomerRef($customer);
        self::checkPerson($person);
        $teams = self::items($teams, 'teams');
        if ($teams === []) {
            throw new InvalidRequestError('teams: a list of one or more teams');
        }
        foreach ($teams as $x) {
            self::checkTeamRef($x);
        }
        $own = $line !== null ? self::line($line) : null;
        foreach ($teams as $x) {
            $this->earlyTeam($customer, $x);
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $ts = self::dedupeTeams(array_map(fn ($x) => $this->team($cust, $x), array_values($teams)));
        if ($cust->management === null) {
            throw new InvalidRequestError('This customer has no Management location: run createCustomer again');
        }
        foreach ($ts as $t) {
            $this->live($t, array_keys(self::TEAM_GROUPS));
        }
        if ($companyReports) {
            $this->live($cust->management, ['weekly_reports']);
        }
        if ($own !== null) {
            $this->needConnector($cust->management);
        }
        $this->checkExisting($cust, $person->email, 'base_manager');
        $result = new MemberDraft('', $person->email, 'base_manager', array_map(static fn (TeamDraft $t) => $t->locationId, $ts));
        $run = $this->run(static fn () => $result->freeze());
        try {
            $run->step = 'monitor_all';
            foreach ($ts as $t) {
                $this->monitorAllOff($t->locationId);
            }
            $run->step = 'user';
            [$uid, $created, $detail] = $this->ensureUser($cust, $person, array_merge(array_map(static fn (TeamDraft $t) => $t->locationId, $ts), [$cust->management->locationId]));
            $result->userId = $uid;
            $result->created = $created;
            $result->lines = $this->managerSetup($cust, $uid, $ts, $own, $companyReports, $created, $detail['status'] ?? null, $run);
            $run->step = 'invitation';
            $result->teams = $this->currentTeams($uid, $result->teams); // every team they run, not only these
            $result->invited = $this->invite($cust, $uid, $invite);
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /**
     * Add the customer's integration (data-reading) user across every team: password sign-in,
     * tagged department "integration", all three products, the alert groups and Insights Hub
     * Access, alert email off, every team's lines. Later Base Users' lines are added to it. The
     * company needs sign-in codes off for it to sign in: with an API key, ask for that at
     * support@tresic.cloud (`CustomerSpec::$mfaOff` works only with password sign-in). Integration
     * users sign in with a password, which is deprecated and will be retired on 31 March 2027; conversation
     * data is available with the user's own key, which the user creates on the API Keys page of the web app.
     */
    public function addIntegrationUser(Customer|string $customer, PersonSpec $person, bool $invite = true): Member
    {
        self::checkCustomerRef($customer);
        self::checkPerson($person);
        if ($person->authMethod !== 'password') {
            throw new InvalidRequestError('An integration user signs in with a password: set authMethod to "password"');
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        if ($cust->teams === []) {
            throw new InvalidRequestError('This customer has no team');
        }
        foreach ($cust->teams as $t) {
            $this->live($t, [...self::ALERT_GROUPS, 'insights_hub_access']);
        }
        $this->checkExisting($cust, $person->email, 'integration');
        $teamIds = array_map(static fn (TeamDraft $t) => $t->locationId, $cust->teams);
        $result = new MemberDraft('', $person->email, 'integration', $teamIds);
        $run = $this->run(static fn () => $result->freeze());
        try {
            $run->step = 'user';
            [$uid, $created, $detail] = $this->ensureUser($cust, $person, $teamIds);
            $result->userId = $uid;
            $result->created = $created;
            $run->step = 'tag';
            $detail = Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $uid)) ?? [];
            if (!self::isIntegration($detail)) {
                $this->c->users->updateCompanyUser($cust->companyId, $uid, ['department' => self::INTEGRATION_DEPARTMENT]);
            }
            $run->step = 'products';
            foreach ($cust->teams as $t) {
                $this->productsOn($t->locationId, $uid, self::PRODUCT_KEYS);
            }
            $run->step = 'groups';
            foreach ($cust->teams as $t) {
                $this->joinGroups($t->locationId, $uid, array_map(static fn (string $f) => $t->group($f), [...self::ALERT_GROUPS, 'insights_hub_access']));
            }
            $run->step = 'alert_email';
            foreach ($cust->teams as $t) {
                $this->emailOff($t->locationId, $uid, $created, $detail['status'] ?? null);
            }
            $run->step = 'lines';
            $people = $this->index($cust);
            $current = isset($people[$uid]) ? $people[$uid]->mappings : [];
            $mappings = $current;
            foreach ($cust->teams as $t) {
                if ($t->connectorId) {
                    $mappings = Mappings::edit($mappings, $t->connectorId, self::teamLines($t, $people, [$uid]));
                }
            }
            if (!self::sameMappings($mappings, $current)) {
                $this->setMappings($cust, $uid, $mappings);
            }
            $result->lines = Mappings::numbersFor($mappings);
            $run->step = 'invitation';
            $result->invited = $this->invite($cust, $uid, $invite);
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /**
     * Base User to Base Manager (`$to` "base_manager"): their own line moves to Management and they
     * get the products, team lines and groups of `$teams` (default: their teams); teams they were on
     * and that are not in `$teams` are left.
     * Base Manager to Base User (`$to` "base_user"): groups, team lines, Insights Hub and
     * Management are removed; they keep After Call, and First Alert for the alerts assigned to them; they keep one team (`$teams[0]`, default their first) and their own
     * line (`$line`, default their Management line), which is added to that team's lists.
     *
     * Safe to run again, also after an AccountError: a person part-way through the change is
     * recognised and the change continues. Until it completes, the result's lines and teams hold
     * what the person had before.
     *
     * @param list<Team|string>|null $teams
     */
    public function changeLicense(Customer|string $customer, string $userId, string $to, ?iterable $teams = null, ?string $line = null): Member
    {
        self::checkCustomerRef($customer);
        self::checkUserId($userId);
        if (!in_array($to, ['base_user', 'base_manager'], true)) {
            throw new InvalidRequestError('to: "base_user" or "base_manager"');
        }
        if ($teams !== null) {
            $teams = self::items($teams, 'teams');
            if ($teams === []) {
                throw new InvalidRequestError('teams: a list of one or more teams');
            }
            foreach ($teams as $x) {
                self::checkTeamRef($x);
            }
            foreach ($teams as $x) {
                $this->earlyTeam($customer, $x);
            }
        }
        if ($line !== null) {
            self::line($line);
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        if ($cust->management === null) {
            throw new InvalidRequestError('This customer has no Management location: run createCustomer again');
        }
        [$p, $people] = $this->person($cust, $userId);
        if (!in_array($p->license, ['base_user', 'base_manager', 'other'], true)) {
            throw new InvalidRequestError(sprintf('User %s is "%s"; only Base Users and Base Managers change license', $userId, $p->license));
        }
        $ts = $teams ? self::dedupeTeams(array_map(fn ($x) => $this->team($cust, $x), array_values($teams)))
            : array_values(array_filter($cust->teams, static fn (TeamDraft $t) => in_array($t->locationId, $p->teams, true)));
        if ($ts === []) {
            throw new InvalidRequestError('teams: the person is on no team; pass teams');
        }
        if ($to === 'base_manager') {
            foreach ($ts as $t) {
                $this->live($t, array_keys(self::TEAM_GROUPS));
            }
        }
        $result = self::member($p);
        $run = $this->run(static fn () => $result->freeze());
        try {
            if ($to === 'base_manager') {
                $this->toManager($cust, $p, $people, $ts, $line, $run, $result);
            } else {
                $this->toUser($cust, $p, $people, $ts[0], $line, $run, $result);
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /**
     * @param array<string,PersonRecord> $people
     * @param list<TeamDraft> $ts
     */
    private function toManager(CustomerDraft $cust, PersonRecord $p, array $people, array $ts, ?string $line, Run $run, MemberDraft $result): void
    {
        $mgmt = $cust->management;
        assert($mgmt !== null);
        // The person's own line: on Management already, or a number on a team connector that no one else
        // owns there (their Base User line).
        $stray = [];
        foreach ($cust->teams as $t) {
            if ($t->connectorId) {
                $lines = self::teamLines($t, $people, [$p->id]);
                foreach ($p->numbers($t->connectorId) as $n) {
                    if (!in_array($n, $lines, true)) {
                        $stray[] = [$t, $n];
                    }
                }
            }
        }
        $mgNums = $mgmt->connectorId ? $p->numbers($mgmt->connectorId) : [];
        $own = $line !== null ? self::line($line) : ($mgNums[0] ?? ($stray[0][1] ?? null));
        if ($own !== null) {
            $this->needConnector($mgmt);
        }
        $keepIds = array_map(static fn (TeamDraft $t) => $t->locationId, $ts);
        $former = array_values(array_filter($cust->teams, static fn (TeamDraft $t) => isset($p->locs[$t->locationId]) && !in_array($t->locationId, $keepIds, true)));
        $notes = $this->emptiedGroups($cust, $people, $p->id, array_map(static fn (TeamDraft $t) => $t->locationId, $former));
        // Products and groups first: from here on the person reads back as a Base Manager.
        $run->step = 'locations';
        $this->addLocations($cust, $p->id, array_merge($keepIds, [$mgmt->locationId]));
        $run->step = 'products';
        foreach (array_merge($ts, [$mgmt]) as $t) {
            $this->productsOn($t->locationId, $p->id, self::PRODUCT_KEYS);
        }
        $run->step = 'groups';
        foreach ($ts as $t) {
            $this->joinGroups($t->locationId, $p->id, array_map(static fn (string $f) => $t->group($f), array_keys(self::TEAM_GROUPS)));
        }
        $run->step = 'alert_email';
        $status = (Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $p->id)) ?? [])['status'] ?? null;
        foreach ($ts as $t) {
            $this->emailOff($t->locationId, $p->id, false, $status);
        }
        $run->step = 'monitor_all';
        foreach ($ts as $t) {
            $this->monitorAllOff($t->locationId);
        }
        $run->step = 'release_line';
        foreach ($stray as [$t, $n]) {
            $this->releaseLine($cust, $t, $n, $people, $p->id);
        }
        $run->step = 'lines'; // one write: the own line moves to Management, the teams' lines are set
        $mappings = $own !== null ? Mappings::edit([], (string) $mgmt->connectorId, [$own]) : [];
        foreach ($ts as $t) {
            if ($t->connectorId) {
                $mappings = Mappings::edit($mappings, $t->connectorId, self::teamLines($t, $people, [$p->id]));
            }
        }
        if (!self::sameMappings($mappings, $p->mappings)) {
            $this->setMappings($cust, $p->id, $mappings);
        }
        $run->step = 'former_teams';
        foreach ($former as $t) {
            $this->leaveGroups($t->locationId, $p->id);
        }
        $this->removeLocations($cust, $p->id, array_map(static fn (TeamDraft $t) => $t->locationId, $former));
        $result->license = 'base_manager';
        $result->teams = $keepIds;
        $result->lines = Mappings::numbersFor($mappings);
        array_push($result->notes, ...$notes);
    }

    /** @param array<string,PersonRecord> $people */
    private function toUser(CustomerDraft $cust, PersonRecord $p, array $people, TeamDraft $keep, ?string $line, Run $run, MemberDraft $result): void
    {
        $mgmt = $cust->management;
        assert($mgmt !== null);
        $this->needConnector($keep);
        $mgNums = $mgmt->connectorId ? $p->numbers($mgmt->connectorId) : [];
        $lines = self::teamLines($keep, $people, [$p->id]);
        $mine = array_values(array_filter($p->numbers($keep->connectorId), static fn (string $n) => !in_array($n, $lines, true)));
        $own = $line !== null ? self::line($line) : ($mgNums[0] ?? ($mine[0] ?? null));
        if ($own === null) {
            throw new InvalidRequestError('line: this manager has no own line at Management; pass line');
        }
        $notes = $this->emptiedGroups($cust, $people, $p->id, $p->teams);
        $others = [];
        foreach ($this->locations($cust) as $t) {
            if ($t->locationId !== $keep->locationId && isset($p->locs[$t->locationId])) {
                $others[] = $t->locationId;
            }
        }
        $run->step = 'groups';
        foreach ($this->locations($cust) as $t) {
            if (isset($p->locs[$t->locationId])) {
                $this->leaveGroups($t->locationId, $p->id);
            }
        }
        $run->step = 'products';
        $this->productsOff($keep->locationId, $p->id, [self::INSIGHTS_HUB]);
        $this->productsOn($keep->locationId, $p->id, self::BASE_USER_PRODUCTS);
        $run->step = 'monitor_all';
        $this->monitorAllOff($keep->locationId);
        $run->step = 'lines'; // one write: only their own line, on the team's connector
        $target = Mappings::edit([], (string) $keep->connectorId, [$own]);
        if (!self::sameMappings($target, $p->mappings)) {
            $this->setMappings($cust, $p->id, $target);
        }
        $run->step = 'team_lines';
        $this->attachLine($cust, $keep, $own, $people, [$p->id]);
        $run->step = 'locations';
        $this->addLocations($cust, $p->id, [$keep->locationId]);
        $this->removeLocations($cust, $p->id, $others);
        $result->license = 'base_user';
        $result->teams = [$keep->locationId];
        $result->lines = [$own];
        array_push($result->notes, ...$notes);
    }

    /**
     * Move a Base User (membership and line) to another team, or swap one of a Base Manager's teams
     * for another. Calls captured before the move stay with the old team (`Member::$notes` says
     * so). Safe to run again, also after an AccountError: the move continues.
     *
     * If they still hold open tasks at a location they leave, the platform refuses the last step: AccountError
     * whose cause is ConflictError (OPEN_TASKS_AT_REMOVED_LOCATIONS). Finish with `$ic->users->updateCompanyUser`, sending the
     * `location_ids` to keep and `open_task_handoffs` for the locations they leave.
     */
    public function moveUser(Customer|string $customer, string $userId, Team|string $fromTeam, Team|string $toTeam): Member
    {
        self::checkCustomerRef($customer);
        self::checkUserId($userId);
        self::checkTeamRef($fromTeam);
        self::checkTeamRef($toTeam);
        $id = static fn (Team|string $t): string => $t instanceof Team ? $t->locationId : $t;
        if ($id($fromTeam) === $id($toTeam)) {
            throw new InvalidRequestError('fromTeam and toTeam are the same team');
        }
        if ($customer instanceof Customer) {
            $d = self::draftOf($customer);
            if ($this->team($d, $fromTeam)->locationId === $this->team($d, $toTeam)->locationId) {
                throw new InvalidRequestError('fromTeam and toTeam are the same team');
            }
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $src = $this->team($cust, $fromTeam);
        $dst = $this->team($cust, $toTeam);
        if ($src->locationId === $dst->locationId) {
            throw new InvalidRequestError('fromTeam and toTeam are the same team');
        }
        [$p, $people] = $this->person($cust, $userId);
        $note = sprintf('Call history stays with %s: calls captured before the move remain there.', $src->name);
        $result = self::member($p);
        $result->notes = [$note];
        if (!in_array($src->locationId, $p->teams, true) && in_array($dst->locationId, $p->teams, true)) {
            return $result->freeze(); // already moved
        }
        if (!in_array($src->locationId, $p->teams, true)) {
            throw new InvalidRequestError(sprintf('User %s is not on %s', $userId, $src->name));
        }
        if ($p->license === 'integration') {
            throw new InvalidRequestError(sprintf('User %s is an integration user; it is on every team already', $userId));
        }
        if ($p->license === 'base_manager') {
            $this->live($dst, array_keys(self::TEAM_GROUPS));
        }
        $run = $this->run(static fn () => $result->freeze());
        try {
            if ($p->license === 'base_manager') {
                $this->moveManager($cust, $p, $people, $src, $dst, $run, $result);
            } else { // a Base User, or one an earlier run left part-way ("other")
                $this->needConnector($dst);
                $nums = self::uniq(array_merge($src->connectorId ? $p->numbers($src->connectorId) : [], $p->numbers($dst->connectorId)));
                if (count($nums) !== 1) {
                    throw new InvalidRequestError('A Base User holds exactly one line; fix it with changeLine first');
                }
                $line = $nums[0];
                $run->step = 'monitor_all';
                foreach ([$src, $dst] as $t) {
                    $this->monitorAllOff($t->locationId);
                }
                $run->step = 'release_line';
                $this->releaseLine($cust, $src, $line, $people, $p->id);
                $run->step = 'locations';
                $this->addLocations($cust, $p->id, [$dst->locationId]);
                $run->step = 'products';
                $this->productsOn($dst->locationId, $p->id, self::BASE_USER_PRODUCTS);
                $run->step = 'alert_email';
                $status = (Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $p->id)) ?? [])['status'] ?? null;
                $this->emailOff($dst->locationId, $p->id, false, $status);
                $run->step = 'line';
                $target = Mappings::edit(
                    array_values(array_filter($p->mappings, static fn ($m) => ($m['connector_id'] ?? null) !== $src->connectorId)),
                    (string) $dst->connectorId,
                    [$line],
                );
                if (!self::sameMappings($target, $p->mappings)) {
                    $this->setMappings($cust, $p->id, $target);
                }
                $run->step = 'team_lines'; // read again: the release above changed the holders' lines
                $this->attachLine($cust, $dst, $line, $this->index($cust), [$p->id]);
                $run->step = 'leave_team';
                $this->removeLocations($cust, $p->id, [$src->locationId]);
                $result->teams = [$dst->locationId];
                $result->lines = [$line];
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /** @param array<string,PersonRecord> $people */
    private function moveManager(CustomerDraft $cust, PersonRecord $p, array $people, TeamDraft $src, TeamDraft $dst, Run $run, MemberDraft $result): void
    {
        $notes = $this->emptiedGroups($cust, $people, $p->id, [$src->locationId]);
        // Join the new team first, so the person always reads back as a Base Manager.
        $run->step = 'locations';
        $this->addLocations($cust, $p->id, [$dst->locationId]);
        $run->step = 'products';
        $this->productsOn($dst->locationId, $p->id, self::PRODUCT_KEYS);
        $run->step = 'groups';
        $this->joinGroups($dst->locationId, $p->id, array_map(static fn (string $f) => $dst->group($f), array_keys(self::TEAM_GROUPS)));
        $run->step = 'alert_email';
        $status = (Client::unwrap($this->c->users->getCompanyUser($cust->companyId, $p->id)) ?? [])['status'] ?? null;
        $this->emailOff($dst->locationId, $p->id, false, $status);
        $run->step = 'monitor_all';
        foreach ([$src, $dst] as $t) {
            $this->monitorAllOff($t->locationId);
        }
        $run->step = 'lines';
        $mappings = array_values(array_filter($p->mappings, static fn ($m) => ($m['connector_id'] ?? null) !== $src->connectorId));
        if ($dst->connectorId) {
            $mappings = Mappings::edit($mappings, $dst->connectorId, self::teamLines($dst, $people, [$p->id]));
        }
        if (!self::sameMappings($mappings, $p->mappings)) {
            $this->setMappings($cust, $p->id, $mappings);
        }
        $run->step = 'leave_team';
        if (isset($p->locs[$src->locationId])) {
            $this->leaveGroups($src->locationId, $p->id);
        }
        $this->removeLocations($cust, $p->id, [$src->locationId]);
        $result->teams = self::uniq(array_merge(array_values(array_filter($p->teams, static fn (string $x) => $x !== $src->locationId)), [$dst->locationId]));
        $result->lines = Mappings::numbersFor($mappings);
        array_push($result->notes, ...$notes);
    }

    /**
     * Change a person's own line from `$old` to `$new`.
     *
     * A Base User: their mapping, and the team's First Alert and Insights Hub lists and holders,
     * where `$old` is released only when no other Base User of the team still holds it. A Base
     * Manager: their own line at Management only; a team line belongs to the Base User who holds
     * it, so `$old` must be the manager's own line.
     */
    public function changeLine(Customer|string $customer, string $userId, string $old, string $new): Member
    {
        self::checkCustomerRef($customer);
        self::checkUserId($userId);
        $old = self::line($old, 'old');
        $new = self::line($new, 'new');
        if ($old === $new) {
            throw new InvalidRequestError('old and new are the same line');
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        [$p, $people] = $this->person($cust, $userId);
        $result = self::member($p);
        $mgmt = $cust->management;
        if ($p->license === 'integration') {
            throw new InvalidRequestError('An integration user holds every line; it has no line of its own');
        }
        if ($p->license === 'base_manager') {
            $mine = $mgmt !== null && $mgmt->connectorId ? $p->numbers($mgmt->connectorId) : [];
            if (!in_array($old, $mine, true) && !in_array($new, $mine, true)) {
                throw new InvalidRequestError(sprintf("%s is not this manager's own line; a team line changes with the Base User who holds it", $old));
            }
            $run = $this->run(static fn () => $result->freeze());
            try {
                $run->step = 'line';
                if (in_array($old, $mine, true)) {
                    $this->map($cust, $p->id, (string) $mgmt->connectorId, self::uniq(array_map(static fn (string $n) => $n === $old ? $new : $n, $mine)), $p->mappings);
                    $result->lines = array_map(static fn (string $n) => $n === $old ? $new : $n, $result->lines);
                }
            } catch (IntelligenceCloudError $e) {
                $this->stop($run, $e);
            }
            return $result->freeze();
        }
        $team = null;
        foreach ($cust->teams as $t) {
            if ($t->connectorId && in_array($t->locationId, $p->teams, true)
                && (in_array($old, $p->numbers($t->connectorId), true) || in_array($new, $p->numbers($t->connectorId), true))) {
                $team = $t;
                break;
            }
        }
        if ($team === null) {
            throw new InvalidRequestError(sprintf("%s is not one of this person's lines", $old));
        }
        $cid = (string) $team->connectorId;
        $shared = in_array($old, self::owners($team, $people, [$p->id]), true);
        $run = $this->run(static fn () => $result->freeze());
        $swap = static function (array $have) use ($shared, $old, $new): array {
            $out = $shared ? $have : array_values(array_filter($have, static fn (string $n) => $n !== $old));
            return in_array($new, $out, true) ? $out : [...$out, $new];
        };
        try {
            $run->step = 'monitor_all';
            $this->monitorAllOff($team->locationId);
            $run->step = 'line';
            $nums = $p->numbers($cid);
            if (in_array($old, $nums, true)) {
                $this->map($cust, $p->id, $cid, self::uniq(array_map(static fn (string $n) => $n === $old ? $new : $n, $nums)), $p->mappings);
                $result->lines = self::uniq(array_map(static fn (string $n) => $n === $old ? $new : $n, $result->lines));
            }
            $run->step = 'team_lines';
            foreach (self::holders($team, $people, [$p->id]) as $h) {
                $have = $h->numbers($cid);
                if ($swap($have) !== $have) {
                    $this->map($cust, $h->id, $cid, $swap($have), $h->mappings);
                }
            }
            $have = $this->faNumbers($team);
            if ($swap($have) !== $have) {
                $this->c->firstAlert->setMonitoredNumbers($team->locationId, $cid, $swap($have));
            }
            $have = $this->ihNumbers($team);
            if ($swap($have) !== $have) {
                $this->c->insightsHub->setNumbers($team->locationId, $cid, $swap($have));
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $result->freeze();
    }

    /**
     * Take the person out of every group, release a Base User's line (unless `$keepLines`, and only
     * when no other Base User of the team holds it), clear their lines, then deactivate them.
     * Removing a Base Manager or an integration user never takes a line off anyone else. `notes`
     * names any team whose alert groups are left with no Base Manager (its alerts are not changed).
     */
    public function removeUser(Customer|string $customer, string $userId, bool $keepLines = false): RemovalSummary
    {
        self::checkCustomerRef($customer);
        self::checkUserId($userId);
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        [$p, $people] = $this->person($cust, $userId, true);
        if (!$p->active()) {
            $p->mappings = array_values(Client::unwrap($this->c->users->getUserNumberMappings($cust->companyId, $p->id)) ?? []);
            $this->classify($cust, $p);
        }
        $out = ['released' => [], 'deactivated' => false, 'notes' => $p->active() ? $this->emptiedGroups($cust, $people, $p->id, $p->teams) : []];
        $run = $this->run(static function () use (&$out, $p, $userId) {
            return new RemovalSummary($userId, $p->license, $out['released'], $out['deactivated'], $out['notes']);
        });
        try {
            $run->step = 'groups';
            foreach ($this->locations($cust) as $t) {
                if (isset($p->locs[$t->locationId])) {
                    $this->leaveGroups($t->locationId, $p->id);
                }
            }
            $run->step = 'release_lines';
            if ($p->license === 'base_user' && !$keepLines) {
                foreach ($cust->teams as $t) {
                    if (in_array($t->locationId, $p->teams, true) && $t->connectorId) {
                        foreach ($p->numbers($t->connectorId) as $n) {
                            if ($this->releaseLine($cust, $t, $n, $people, $p->id)) {
                                $out['released'][] = $n;
                            }
                        }
                    }
                }
            }
            $run->step = 'lines';
            if ($p->mappings !== []) {
                $this->setMappings($cust, $p->id, []);
            }
            $run->step = 'deactivate';
            if ($p->active()) {
                try {
                    $this->c->users->deactivateCompanyUser($cust->companyId, $p->id);
                    $out['deactivated'] = true;
                } catch (ConflictError) {
                    // already deactivated
                }
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return new RemovalSummary($userId, $p->license, $out['released'], $out['deactivated'], $out['notes']);
    }

    /**
     * Email invitations to people who have not signed in. Without `$userIds`: everyone who was
     * never sent one, or whose invitation has expired. With `$userIds`: re-send to those of them who
     * have not signed in. Returns the ids invited.
     *
     * @param list<string>|null $userIds
     * @return list<string>
     */
    public function sendInvitations(Customer|string $customer, ?iterable $userIds = null): array
    {
        self::checkCustomerRef($customer);
        if ($userIds !== null) {
            $userIds = self::items($userIds, 'userIds');
            foreach ($userIds as $u) {
                self::checkUserId($u);
            }
        }
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $sent = [];
        $run = $this->run(static function () use (&$sent) {
            return $sent;
        });
        try {
            foreach ($this->index($cust) as $p) {
                if ($p->status !== 'invited') {
                    continue;
                }
                if ($userIds !== null) {
                    if (!in_array($p->id, $userIds, true)) {
                        continue;
                    }
                } elseif ($p->invitedAt && !self::expired($p->inviteExpiresAt, $now)) {
                    continue;
                }
                $run->step = 'invite:' . $p->id;
                $this->c->users->resendInvitation($cust->companyId, $p->id);
                $sent[] = $p->id;
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $sent;
    }

    // ================================================================== lines

    /**
     * Make the line lists match the people: every Base User's line is on their team's First Alert
     * and Insights Hub lists and on its holders; Base Managers and integration users hold exactly
     * their teams' lines on each team's connector; nothing else is listed. `$dryRun` returns the
     * changes without making them.
     *
     * Anyone with After Call on and exactly one line on a team's connector owns that line, also
     * when they read back as "other" (listed under `TeamLines::$other`): their line is never released.
     */
    public function syncLines(Customer|string $customer, bool $dryRun = false): LineSyncReport
    {
        self::checkCustomerRef($customer);
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $people = $this->index($cust);
        $teams = [];
        $plans = [];
        foreach ($cust->teams as $t) {
            if (!$t->connectorId) {
                continue;
            }
            $owners = self::owners($t, $people);
            $lines = self::uniq(array_values($owners));
            $fa = $this->faNumbers($t);
            $ih = $this->ihNumbers($t);
            $holders = [];
            foreach (self::holders($t, $people) as $h) {
                $have = $h->numbers($t->connectorId);
                $add = array_values(array_diff($lines, $have));
                $remove = array_values(array_diff($have, $lines));
                if ($add !== [] || $remove !== []) {
                    $holders[$h->id] = new LineDiff($add, $remove);
                }
            }
            $other = [];
            foreach (array_keys($owners) as $uid) {
                if ($people[$uid]->license === 'other') {
                    $other[] = (string) $uid;
                }
            }
            $d = new TeamLines(
                $t->name,
                $lines,
                $other,
                new LineDiff(array_values(array_diff($lines, $fa)), array_values(array_diff($fa, $lines))),
                new LineDiff(array_values(array_diff($lines, $ih)), array_values(array_diff($ih, $lines))),
                $holders,
            );
            $teams[$t->locationId] = $d;
            $plans[] = [$t, $lines, $d];
        }
        if ($dryRun) {
            return new LineSyncReport($teams, false);
        }
        $run = $this->run(static fn () => new LineSyncReport($teams, false));
        try {
            foreach ($plans as [$t, $lines, $d]) {
                $run->step = 'sync:' . $t->name;
                $this->monitorAllOff($t->locationId);
                foreach (array_keys($d->holders) as $uid) {
                    $this->map($cust, (string) $uid, (string) $t->connectorId, $lines, $people[(string) $uid]->mappings);
                }
                if (!$d->firstAlert->isEmpty()) {
                    $this->c->firstAlert->setMonitoredNumbers($t->locationId, (string) $t->connectorId, $lines);
                }
                if (!$d->insightsHub->isEmpty()) {
                    $this->c->insightsHub->setNumbers($t->locationId, (string) $t->connectorId, $lines);
                }
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return new LineSyncReport($teams, true);
    }

    // ================================================================== offboarding

    /**
     * Stop everything for a customer who leaves, at every team and at Management, in this order:
     * pause each After Call webhook (its address is kept; it can't be deleted), clear each First
     * Alert webhook, stop each connector (ends the phone-system subscription), deactivate the
     * integration users, then deactivate the company. Ask your Tresic contact about retention of
     * the customer's data.
     */
    public function offboardCustomer(Customer|string $customer, bool $deactivateCompany = true): OffboardSummary
    {
        self::checkCustomerRef($customer);
        $this->requireAdmin();
        $cust = $this->resolve($customer);
        $c = $this->c;
        $out = ['hooks' => [], 'fa' => [], 'conns' => [], 'users' => [], 'company' => false];
        $summary = static function () use (&$out) {
            return new OffboardSummary($out['hooks'], $out['fa'], $out['conns'], $out['users'], $out['company']);
        };
        $run = $this->run($summary);
        try {
            $locs = $this->locations($cust);
            $run->step = 'webhooks';
            foreach ($locs as $t) {
                // The After Call automation route (deprecated for callers, not for this helper: the new
                // webhook routes answer 404 until the platform turns them on), called directly so the
                // caller sees no deprecation notice for the SDK's own use.
                $hook = Client::unwrap($c->call('getAfterCallWebhook', ['locationId' => $t->locationId])) ?? [];
                if (!empty($hook['webhook_url']) && !empty($hook['enabled'])) {
                    $c->call('saveAfterCallWebhook', ['locationId' => $t->locationId], [], ['webhook_url' => (string) $hook['webhook_url'], 'enabled' => false]);
                    $out['hooks'][] = $t->locationId;
                }
                if ($c->intelligence->getFirstAlertWebhook($t->locationId)) {
                    $c->intelligence->setFirstAlertWebhook($t->locationId, null);
                    $out['fa'][] = $t->locationId;
                }
            }
            $run->step = 'connectors';
            foreach ($locs as $t) {
                foreach ($c->connectors->iterLocationConnectors($t->locationId) as $row) {
                    if (in_array($row['status'] ?? null, ['inactive', 'deactivating'], true)) {
                        continue;
                    }
                    try {
                        $c->connectors->deactivateConnector($t->locationId, (string) $row['id']);
                    } catch (ConflictError) {
                        continue; // already inactive
                    }
                    $out['conns'][] = (string) $row['id'];
                }
            }
            $run->step = 'integration_users';
            foreach ($this->index($cust) as $p) {
                if ($p->license !== 'integration') {
                    continue;
                }
                try {
                    $c->users->deactivateCompanyUser($cust->companyId, $p->id);
                } catch (ConflictError) {
                    continue;
                }
                $out['users'][] = $p->id;
            }
            $run->step = 'company';
            if ($deactivateCompany) {
                $company = Client::unwrap($c->companies->getCompany($cust->companyId)) ?? [];
                if ($company['is_active'] ?? true) {
                    try {
                        $c->companies->deactivateCompany($cust->companyId);
                        $out['company'] = true;
                    } catch (ConflictError) {
                        // already inactive
                    }
                }
            }
        } catch (IntelligenceCloudError $e) {
            $this->stop($run, $e);
        }
        return $summary();
    }
}
