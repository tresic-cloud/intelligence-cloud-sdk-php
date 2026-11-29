<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Support;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use IntelligenceCloud\Client;
use Psr\Http\Message\RequestInterface;

/**
 * An in-memory stand-in for the API. No network.
 *
 * Products, groups and alert email preferences are per location. A user's number mappings are
 * company-wide, one entry per connector; mapping a number that a user at another location already
 * holds returns 409, as the API does. New users start with alert email on, as on the platform.
 * Responses carry a few fields that are not in the published schema, so tests can check they never
 * reach the caller.
 *
 * `$calls` logs [METHOD, path] for every request after sign-in; `writes($start)` lists the writes.
 */
final class FakeServer
{
    public const RESELLER = '00000000-0000-4000-8000-0000000000aa';
    public const VERTICAL = '00000000-0000-4000-8000-0000000000bb';
    public const CONNECTOR_TYPES = [['key' => 'netsapiens', 'name' => 'NetSapiens'], ['key' => 'examplepbx', 'name' => 'Example PBX']];
    private const SECRET_WORDS = ['key', 'secret', 'token', 'password'];

    /** @var list<array{0:string,1:string}> */
    public array $calls = [];
    /** @var list<array{0:string,1:string,2:mixed}> */
    public array $bodies = [];
    /** @var list<RequestInterface> */
    public array $requests = [];
    /** active, connected, error, stuck ("connecting" for ever) */
    public string $connectorOutcome = 'active';
    public string $role;
    /** @var array<string,array<string,mixed>> */
    public array $companies = [];
    /** @var array<string,array<string,mixed>> */
    public array $locations = [];
    /** @var array<string,array<string,mixed>> */
    public array $groups = [];
    /** @var array<string,array<string,mixed>> */
    public array $rules = [];
    /** @var array<string,array<string,mixed>> */
    public array $connectors = [];
    /** @var array<string,array<string,mixed>> */
    public array $ihSetup = [];
    /** @var array<string,bool> */
    public array $ihConfig = [];
    /** @var array<string,array<string,mixed>> */
    public array $faConfig = [];
    /** @var array<string,array<string,mixed>> */
    public array $users = [];
    /** @var array<string,list<array<string,mixed>>> user id => mappings */
    public array $mappings = [];
    /** @var array<string,array<string,mixed>> "location|user" => preferences as sent */
    public array $emailPrefs = [];
    /** @var list<string> user ids emailed an invitation, in order */
    public array $invitations = [];
    /** @var array<string,array<string,mixed>> */
    public array $afterCallHooks = [];
    /** @var array<string,list<array<string,mixed>>> */
    public array $domains = [];
    /** @var list<array<string,mixed>> connector configs as sent (keys included), for assertions */
    public array $secretsSent = [];
    /** @var array<string,mixed> */
    public array $meExtra = [];
    // conversation data (frontline reads)
    /** @var list<array<string,mixed>> */
    public array $visibleLocations = [];
    /** @var list<array<string,mixed>> */
    public array $callRows = [];
    /** @var array<string,array<string,mixed>> */
    public array $callDetails = [];
    /** @var list<array<string,mixed>> */
    public array $alertRows = [];
    /** @var list<array<string,mixed>> */
    public array $taskRows = [];
    /** @var array<string,mixed> */
    public array $insights = [];

    private int $clock = 0;
    private int $tokenSeq = 0;
    /** @var list<array{0:string,1:string,2:\Closure}> */
    private array $routes = [];
    // failure injection
    private ?int $failAt = null;
    private int $failCount = 0;
    private ?string $networkFailure = null;

    public function __construct(string $connectorOutcome = 'active', string $role = 'reseller_admin')
    {
        $this->connectorOutcome = $connectorOutcome;
        $this->role = $role;
        $this->register();
    }

    public function handler(): callable
    {
        return function (RequestInterface $req, array $options): PromiseInterface {
            $path = (string) preg_replace('#^/api/v1#', '', $req->getUri()->getPath());
            if ($this->networkFailure !== null && preg_match($this->networkFailure, $req->getMethod() . ' ' . $path)) {
                $this->networkFailure = null;
                return Create::rejectionFor(new ConnectException('connection reset', $req));
            }
            return Create::promiseFor($this->handle($req));
        };
    }

    /** Fail the write numbered $k (0-based, counted from now) with a 400, once. */
    public function armFailure(int $k): void
    {
        $this->failAt = $k;
        $this->failCount = 0;
    }

    /** The next request whose "METHOD /path" matches $pattern fails with a connection error, once. */
    public function failNetwork(string $pattern): void
    {
        $this->networkFailure = $pattern;
    }

    // ------------------------------------------------------------------ helpers for tests

    public static function newId(): string
    {
        return Client::uuid4();
    }

    public function tick(): string
    {
        $this->clock++;
        return sprintf('2026-11-01T00:00:%02dZ', $this->clock);
    }

    /** Number of requests logged after sign-in. */
    public function mark(): int
    {
        return count($this->calls);
    }

    /** @return list<array{0:string,1:string}> the writes since $start, as [method, path] */
    public function writes(int $start = 0): array
    {
        $out = [];
        foreach (array_slice($this->calls, $start) as [$m, $p]) {
            if ($m !== 'GET') {
                $out[] = [$m, (string) preg_replace('#^/api/v1#', '', $p)];
            }
        }
        return $out;
    }

    /** How many logged requests match the method and path pattern. */
    public function count(string $method, string $pattern): int
    {
        $n = 0;
        foreach ($this->calls as [$m, $p]) {
            if ($m === $method && preg_match('#^/api/v1' . $pattern . '$#', $p)) {
                $n++;
            }
        }
        return $n;
    }

    /** @return list<string> */
    public function products(string $uid, string $lid): array
    {
        $p = $this->users[$uid]['_products'][$lid] ?? [];
        sort($p);
        return $p;
    }

    public function addProduct(string $uid, string $lid, string $key): void
    {
        $have = $this->users[$uid]['_products'][$lid] ?? [];
        if (!in_array($key, $have, true)) {
            $have[] = $key;
        }
        $this->users[$uid]['_products'][$lid] = $have;
    }

    /** @return list<string> */
    public function numbers(string $uid, ?string $connectorId = null): array
    {
        $out = [];
        foreach ($this->mappings[$uid] ?? [] as $m) {
            if ($connectorId === null || $m['connector_id'] === $connectorId) {
                array_push($out, ...$m['monitored_numbers']);
            }
        }
        return $out;
    }

    /** @return list<string> */
    public function faNumbers(string $lid): array
    {
        $out = [];
        foreach ($this->faConfig[$lid]['connector_mappings'] ?? [] as $m) {
            array_push($out, ...$m['monitored_numbers']);
        }
        return $out;
    }

    /** @return list<string> */
    public function ihNumbers(string $lid): array
    {
        $out = [];
        foreach ($this->ihSetup[$lid]['connector_mappings'] ?? [] as $m) {
            array_push($out, ...$m['monitored_numbers']);
        }
        return $out;
    }

    /** @return list<string> */
    public function groupMembers(string $lid, string $name): array
    {
        foreach ($this->groups as $g) {
            if ($g['location_id'] === $lid && $g['group_name'] === $name) {
                return $g['members'];
            }
        }
        return [];
    }

    public function removeMember(string $groupId, string $uid): void
    {
        $this->groups[$groupId]['members'] = array_values(array_diff($this->groups[$groupId]['members'], [$uid]));
    }

    public function addMember(string $groupId, string $uid): void
    {
        if (!in_array($uid, $this->groups[$groupId]['members'], true)) {
            $this->groups[$groupId]['members'][] = $uid;
        }
    }

    /** @return array<string,mixed> */
    public function rule(string $lid, string $name): array
    {
        foreach ($this->rules as $r) {
            if ($r['location_id'] === $lid && $r['name'] === $name) {
                return $r;
            }
        }
        throw new \OutOfBoundsException("no rule $name at $lid");
    }

    public function ruleId(string $lid, string $name): string
    {
        return $this->rule($lid, $name)['id'];
    }

    public function emailPref(string $lid, string $uid): ?array
    {
        return $this->emailPrefs[$lid . '|' . $uid] ?? null;
    }

    /** Adds a company the way another reseller user could have: for the name-matching tests. */
    public function addCompany(string $name, string $email): string
    {
        $cid = self::newId();
        $this->companies[$cid] = ['id' => $cid, 'company_name' => $name, 'primary_admin_contact_email' => $email,
            'reseller_id' => self::RESELLER, 'is_active' => true, 'mfa_enforced' => true, 'enabled_products' => ['after-call-copilot']];
        return $cid;
    }

    // ------------------------------------------------------------------ dispatch

    private function handle(RequestInterface $req): Response
    {
        $method = $req->getMethod();
        $path = $req->getUri()->getPath();
        if ($path === '/api/v1/auth/login') {
            $this->tokenSeq++;
            return $this->json(200, ['access_token' => 'at' . $this->tokenSeq, 'refresh_token' => 'rt' . $this->tokenSeq, 'token_type' => 'Bearer',
                'expires_in' => 899, 'user' => ['id' => self::newId(), 'role' => $this->role]]);
        }
        if ($this->failAt !== null && $method !== 'GET') {
            $hit = $this->failCount === $this->failAt;
            $this->failCount++;
            if ($hit) {
                $this->failAt = null;
                return $this->json(400, ['error' => ['code' => 'X', 'message' => 'boom']]);
            }
        }
        $this->requests[] = $req;
        $raw = (string) $req->getBody();
        $body = $raw === '' ? null : json_decode($raw, true);
        parse_str($req->getUri()->getQuery(), $q);
        $this->calls[] = [$method, $path];
        $this->bodies[] = [$method, $path, $body];
        foreach ($this->routes as [$m, $rx, $fn]) {
            if ($m === $method && preg_match($rx, $path, $mm)) {
                $out = $fn($req, $body, $q, ...array_slice($mm, 1));
                if ($out instanceof Response) {
                    return $out;
                }
                [$status, $payload] = $out;
                return $payload !== null ? $this->json($status, $payload) : new Response($status);
            }
        }
        return $this->json(404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'no route ' . $path]]);
    }

    private function route(string $method, string $pattern, \Closure $fn): void
    {
        $this->routes[] = [$method, '#^/api/v1' . $pattern . '$#', $fn];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private static function res(string $type, array $attrs): array
    {
        return ['data' => ['type' => $type, 'attributes' => $attrs]];
    }

    /** @param list<array<string,mixed>> $rows */
    private static function page(array $rows, ?string $type = null): array
    {
        $data = $type !== null ? array_map(static fn ($r) => ['type' => $type, 'attributes' => $r], $rows) : $rows;
        return ['data' => $data, 'pagination' => ['has_more' => false, 'next_cursor' => null, 'total_count' => count($rows)]];
    }

    /** @return list<array<string,mixed>> */
    private function locationUsers(string $lid): array
    {
        return array_values(array_filter($this->users, static fn ($u) => in_array($lid, $u['_locations'], true)));
    }

    /** @return array<string,mixed> */
    private function userAttrs(array $u): array
    {
        return ['id' => $u['id'], 'company_id' => $u['company_id'], 'email' => $u['email'], 'role' => $u['role'],
            'status' => $u['status'], 'locations' => array_map(static fn ($x) => ['location_id' => $x], $u['_locations']),
            'invited_at' => $u['invited_at'] ?? null] + (!empty($u['department']) ? ['department' => $u['department']] : []);
    }

    /** @return array<string,mixed> */
    private function locUser(array $u, string $lid): array
    {
        $products = $u['_products'][$lid] ?? [];
        sort($products);
        $groups = [];
        foreach ($this->groups as $g) {
            if ($g['location_id'] === $lid && in_array($u['id'], $g['members'], true)) {
                $groups[] = $g['group_name'];
            }
        }
        return ['id' => $u['id'], 'email' => $u['email'], 'role' => $u['role'], 'status' => $u['status'], 'location_id' => $lid,
            'enabled_products' => $products, 'groups' => $groups];
    }

    /** @return array{0:int,1:mixed} */
    private function paged(array $q, array $rows, string $key, array $summary): array
    {
        $limit = (int) (($q['limit'] ?? '') ?: 50);
        $start = (int) (($q['cursor'] ?? '') ?: 0);
        $chunk = array_slice($rows, $start, $limit);
        $more = $start + $limit < count($rows);
        return [200, ['data' => [$key => $chunk, 'summary' => $summary],
            'meta' => ['has_more' => $more, 'next_cursor' => $more ? (string) ($start + $limit) : null, 'limit' => $limit]]];
    }

    private function json(int $status, mixed $body): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private static function isSecret(string $name): bool
    {
        $low = strtolower($name);
        foreach (self::SECRET_WORDS as $w) {
            if (str_contains($low, $w)) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------ routes

    private function register(): void
    {
        $api = $this;
        $conflict = static fn (string $msg) => [409, ['error' => ['code' => 'CONFLICT', 'message' => $msg]]];

        $this->route('GET', '/me', fn () => [200, ['data' => $api->meExtra + ['id' => self::newId(), 'role' => $api->role, 'reseller_id' => self::RESELLER,
            'user_type' => 'reseller_user', 'unexpected_field' => 'redacted']]]);
        $this->route('GET', '/connector-types', fn () => [200, ['data' => self::CONNECTOR_TYPES]]);
        $this->route('GET', '/verticals', fn () => [200, ['data' => [['id' => self::VERTICAL, 'key' => 'service-providers', 'name' => 'Service providers']]]]);

        // companies
        $this->route('GET', '/resellers/([^/]+)/companies', function ($req, $body, $q) use ($api) {
            $s = strtolower((string) ($q['search'] ?? ''));
            $rows = array_values(array_filter($api->companies, static fn ($c) => str_starts_with(strtolower($c['company_name']), $s)));
            return [200, ['data' => array_map(static fn ($c) => ['type' => 'company', 'attributes' => $c], $rows), 'has_more' => false,
                'next_cursor' => null, 'total_count' => count($rows)]];
        });
        $this->route('POST', '/resellers/([^/]+)/companies', function ($req, $body, $q, $rid) use ($api) {
            $cid = self::newId();
            $c = $body + ['id' => $cid, 'reseller_id' => $rid, 'is_active' => true, 'mfa_enforced' => true];
            $api->companies[$cid] = $c;
            return [201, ['data' => ['type' => 'company', 'attributes' => $c], 'invited_user' => ['id' => self::newId(), 'email' => $body['primary_admin_contact_email']]]];
        });
        $this->route('GET', '/companies/([^/]+)', fn ($req, $body, $q, $cid) => isset($api->companies[$cid]) ? [200, self::res('company', $api->companies[$cid])] : [404, ['error' => []]]);
        $this->route('PATCH', '/companies/([^/]+)', function ($req, $body, $q, $cid) use ($api) {
            $api->companies[$cid] = $body + $api->companies[$cid];
            return [200, self::res('company', $api->companies[$cid])];
        });
        $this->route('POST', '/companies/([^/]+)/deactivate', function ($req, $body, $q, $cid) use ($api, $conflict) {
            if (!$api->companies[$cid]['is_active']) {
                return $conflict('Company is already inactive');
            }
            $api->companies[$cid]['is_active'] = false;
            return [200, self::res('company', $api->companies[$cid])];
        });
        $this->route('POST', '/companies/([^/]+)/reactivate', function ($req, $body, $q, $cid) use ($api) {
            $api->companies[$cid]['is_active'] = true;
            return [200, self::res('company', $api->companies[$cid])];
        });
        $this->route('GET', '/locations/([^/]+)/after-call/automation', fn ($req, $body, $q, $lid) => [200, ['data' => $api->afterCallHooks[$lid] ?? null]]);
        $this->route('PUT', '/locations/([^/]+)/after-call/automation', function ($req, $body, $q, $lid) use ($api) {
            $api->afterCallHooks[$lid] = ['webhook_url' => $body['webhook_url'], 'enabled' => $body['enabled'] ?? true];
            return [200, ['data' => $api->afterCallHooks[$lid]]];
        });
        $this->route('POST', '/companies/([^/]+)/domains', function ($req, $body, $q, $cid) use ($api) {
            $d = ['id' => 'dom-1', 'domain' => $body['domain'], 'status' => 'pending',
                'verification' => ['type' => 'TXT', 'name' => '_ic-verify.' . $body['domain'], 'value' => 'abc']];
            $api->domains[$cid][] = $d;
            return [201, ['data' => $d]];
        });
        $this->route('GET', '/companies/([^/]+)/domains', fn ($req, $body, $q, $cid) => [200, ['data' => $api->domains[$cid] ?? []]]);

        // locations
        $this->route('GET', '/companies/([^/]+)/locations', function ($req, $body, $q, $cid) use ($api) {
            $s = strtolower((string) ($q['search'] ?? ''));
            $rows = array_values(array_filter($api->locations, static fn ($x) => $x['company_id'] === $cid && str_contains(strtolower($x['location_name']), $s)));
            return [200, self::page($rows, 'location')];
        });
        $this->route('POST', '/companies/([^/]+)/locations', function ($req, $body, $q, $cid) use ($api) {
            $lid = self::newId();
            $api->locations[$lid] = $body + ['id' => $lid, 'company_id' => $cid, 'is_active' => true, 'created_at' => $api->tick()];
            return [201, self::res('location', $api->locations[$lid])];
        });
        $this->route('GET', '/companies/([^/]+)/locations/([^/]+)', fn ($req, $body, $q, $cid, $lid) => [200, self::res('location', $api->locations[$lid])]);
        $this->route('PATCH', '/companies/([^/]+)/locations/([^/]+)', function ($req, $body, $q, $cid, $lid) use ($api) {
            $api->locations[$lid] = $body + $api->locations[$lid];
            return [200, self::res('location', $api->locations[$lid])];
        });
        $this->route('POST', '/companies/([^/]+)/locations/([^/]+)/reactivate', function ($req, $body, $q, $cid, $lid) use ($api) {
            $api->locations[$lid]['is_active'] = true;
            return [200, self::res('location', $api->locations[$lid])];
        });

        // groups
        $this->route('GET', '/locations/([^/]+)/user-groups', function ($req, $body, $q, $lid) use ($api) {
            $s = strtolower((string) ($q['search'] ?? ''));
            $rows = [];
            foreach ($api->groups as $g) {
                if ($g['location_id'] === $lid && str_contains(strtolower($g['group_name']), $s)) {
                    unset($g['members']);
                    $rows[] = $g;
                }
            }
            return [200, self::page($rows, 'user_group')];
        });
        $this->route('POST', '/locations/([^/]+)/user-groups', function ($req, $body, $q, $lid) use ($api) {
            $gid = self::newId();
            $api->groups[$gid] = ['id' => $gid, 'location_id' => $lid, 'group_name' => $body['group_name'], 'members' => []];
            return [201, self::res('user_group', $api->groups[$gid])];
        });
        $this->route('GET', '/locations/([^/]+)/user-groups/([^/]+)', function ($req, $body, $q, $lid, $gid) use ($api) {
            $g = $api->groups[$gid];
            $g['members'] = array_map(static fn ($m) => ['id' => $m], $g['members']);
            return [200, self::res('user_group', $g)];
        });
        $membership = function (string $lid, string $uid) use ($api): array {
            $out = [];
            foreach ($api->groups as $g) {
                if ($g['location_id'] === $lid) {
                    $out[] = ['id' => $g['id'], 'name' => $g['group_name'], 'is_member' => in_array($uid, $g['members'], true)];
                }
            }
            return [200, ['data' => $out]];
        };
        $this->route('GET', '/locations/([^/]+)/users/([^/]+)/group-membership', fn ($req, $body, $q, $lid, $uid) => $membership($lid, $uid));
        $this->route('PUT', '/locations/([^/]+)/users/([^/]+)/group-membership', function ($req, $body, $q, $lid, $uid) use ($api, $membership) {
            foreach ($api->groups as $gid => $g) {
                if ($g['location_id'] !== $lid) {
                    continue;
                }
                if (in_array($gid, $body['group_ids'], true)) {
                    $api->addMember($gid, $uid);
                } else {
                    $api->removeMember($gid, $uid);
                }
            }
            return $membership($lid, $uid);
        });

        // rules
        $this->route('GET', '/locations/([^/]+)/first-alert/rules', function ($req, $body, $q, $lid) use ($api) {
            $rows = [];
            foreach ($api->rules as $r) {
                if ($r['location_id'] === $lid) {
                    unset($r['triggers']);
                    $rows[] = $r;
                }
            }
            return [200, self::page($rows, 'first_alert_rule')];
        });
        $this->route('POST', '/locations/([^/]+)/first-alert/rules', function ($req, $body, $q, $lid) use ($api) {
            $rid = self::newId();
            $r = $body + ['id' => $rid, 'location_id' => $lid];
            $r['groups'] = array_map(static fn ($g) => ['id' => $g], $body['group_ids'] ?? []);
            unset($r['group_ids']);
            $api->rules[$rid] = $r;
            return [201, self::res('first_alert_rule', $r)];
        });
        $this->route('GET', '/locations/([^/]+)/first-alert/rules/([^/]+)', fn ($req, $body, $q, $lid, $rid) => [200, self::res('first_alert_rule', $api->rules[$rid])]);
        $this->route('PATCH', '/locations/([^/]+)/first-alert/rules/([^/]+)', function ($req, $body, $q, $lid, $rid) use ($api) {
            if (isset($body['group_ids'])) {
                $api->rules[$rid]['groups'] = array_map(static fn ($g) => ['id' => $g], $body['group_ids']);
                unset($body['group_ids']);
            }
            $api->rules[$rid] = $body + $api->rules[$rid];
            return [200, self::res('first_alert_rule', $api->rules[$rid])];
        });

        // connectors
        $this->route('GET', '/locations/([^/]+)/connectors', function ($req, $body, $q, $lid) use ($api) {
            $rows = [];
            foreach ($api->connectors as $c) {
                if ($c['location_id'] === $lid) {
                    unset($c['config']);
                    $rows[] = $c;
                }
            }
            return [200, self::page($rows)];
        });
        $this->route('POST', '/locations/([^/]+)/connectors', function ($req, $body, $q, $lid) use ($api) {
            $types = array_column(self::CONNECTOR_TYPES, 'key');
            if (!in_array($body['type'], $types, true)) {
                return [422, ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'unknown connector type']]];
            }
            $cid = self::newId();
            $api->secretsSent[] = $body['config'];
            $public = array_filter($body['config'], static fn ($k) => !self::isSecret((string) $k), ARRAY_FILTER_USE_KEY);
            $api->connectors[$cid] = ['id' => $cid, 'location_id' => $lid, 'name' => $body['name'], 'type' => $body['type'], 'status' => 'connecting',
                '_polls' => 0, 'config' => $public + ['unexpected_field' => 'redacted']];
            return [202, ['data' => $api->connectors[$cid]]];
        });
        $this->route('GET', '/locations/([^/]+)/connectors/([^/]+)', function ($req, $body, $q, $lid, $cid) use ($api) {
            $c = &$api->connectors[$cid];
            $c['_polls']++;
            if ($c['status'] === 'connecting' && $c['_polls'] >= 2) {
                $c['status'] = $api->connectorOutcome === 'stuck' ? 'connecting' : $api->connectorOutcome;
                if ($c['status'] === 'error') {
                    $c['state_reason'] = 'invalid_permissions';
                    $c['status_message'] = 'The key was refused.';
                }
            }
            if ($c['status'] === 'deactivating') {
                $c['status'] = 'inactive';
            }
            return [200, ['data' => $c]];
        });
        $this->route('PATCH', '/locations/([^/]+)/connectors/([^/]+)', function ($req, $body, $q, $lid, $cid) use ($api) {
            $c = &$api->connectors[$cid];
            if (isset($body['name'])) {
                $c['name'] = $body['name'];
            }
            if (isset($body['config'])) {
                $api->secretsSent[] = $body['config'];
                foreach ($body['config'] as $k => $v) {
                    if (!self::isSecret((string) $k)) {
                        $c['config'][$k] = $v;
                    }
                }
                $c['_key'] = $body['config']['api_key'] ?? null;
            }
            return [200, ['data' => $c]];
        });
        $this->route('POST', '/locations/([^/]+)/connectors/([^/]+)/deactivate', function ($req, $body, $q, $lid, $cid) use ($api) {
            $api->connectors[$cid]['status'] = 'deactivating';
            return [202, ['data' => $api->connectors[$cid]]];
        });
        $this->route('POST', '/locations/([^/]+)/connectors/([^/]+)/reactivate', function ($req, $body, $q, $lid, $cid) use ($api) {
            $api->connectors[$cid]['status'] = 'connecting';
            $api->connectors[$cid]['_polls'] = 0;
            return [202, ['data' => $api->connectors[$cid]]];
        });

        // Insights Hub
        $this->route('GET', '/locations/([^/]+)/insights-hub/setup', function ($req, $body, $q, $lid) use ($api) {
            $s = $api->ihSetup[$lid] ?? ['connector_mappings' => [], 'group_access' => []];
            return [200, ['data' => ['type' => 'insights_hub_setup', 'attributes' => $s]]];
        });
        $this->route('POST', '/locations/([^/]+)/insights-hub/setup', function ($req, $body, $q, $lid) use ($api) {
            $api->ihSetup[$lid] = ['connector_mappings' => $body['connector_mappings'], 'group_access' => $body['group_access']];
            return [201, ['data' => ['type' => 'insights_hub_setup', 'attributes' => $api->ihSetup[$lid]]]];
        });
        $this->route('PATCH', '/locations/([^/]+)/insights-hub/setup', function ($req, $body, $q, $lid) use ($api) {
            $s = $body + ($api->ihSetup[$lid] ?? ['connector_mappings' => [], 'group_access' => []]);
            $api->ihSetup[$lid] = $s;
            return [200, ['data' => ['type' => 'insights_hub_setup', 'attributes' => $s]]];
        });
        $ihc = static fn (string $lid) => [200, ['data' => ['type' => 'insights_hub_config', 'attributes' => ['monitor_all_numbers' => $api->ihConfig[$lid] ?? false]]]];
        $this->route('GET', '/locations/([^/]+)/insights-hub/config', fn ($req, $body, $q, $lid) => $ihc($lid));
        $this->route('PATCH', '/locations/([^/]+)/insights-hub/config', function ($req, $body, $q, $lid) use ($api, $ihc) {
            $api->ihConfig[$lid] = (bool) $body['monitor_all_numbers'];
            return $ihc($lid);
        });

        // First Alert config
        $fa = static fn (string $lid) => [200, ['data' => $api->faConfig[$lid] ?? ['webhook_url' => null, 'connector_mappings' => []]]];
        $this->route('GET', '/locations/([^/]+)/first-alert/config', fn ($req, $body, $q, $lid) => $fa($lid));
        $this->route('PUT', '/locations/([^/]+)/first-alert/config', function ($req, $body, $q, $lid) use ($api, $fa) {
            $api->faConfig[$lid] = ['webhook_url' => $body['webhook_url'] ?? null,
                'connector_mappings' => array_map(static fn ($m) => $m + ['id' => self::newId()], $body['connector_mappings'])];
            return $fa($lid);
        });

        // users
        $this->route('GET', '/companies/([^/]+)/users', function ($req, $body, $q, $cid) use ($api) {
            $s = strtolower((string) ($q['search'] ?? ''));
            $lid = $q['location_id'] ?? null;
            $rows = [];
            foreach ($api->users as $u) {
                if ($u['company_id'] === $cid && str_contains(strtolower($u['email']), $s) && (!$lid || in_array($lid, $u['_locations'], true))) {
                    $rows[] = $api->userAttrs($u);
                }
            }
            return [200, self::page($rows, 'company_user')];
        });
        $this->route('POST', '/companies/([^/]+)/users', function ($req, $body, $q, $cid) use ($api, $conflict) {
            if ($req->getHeaderLine('Idempotency-Key') === '') {
                return [400, ['error' => ['code' => 'MISSING_HEADER', 'message' => 'Idempotency-Key is required']]];
            }
            foreach ($api->users as $u) {
                if (strtolower($u['email']) === strtolower($body['email'])) {
                    return $conflict('A user with this email already exists');
                }
            }
            $uid = self::newId();
            $api->users[$uid] = ['id' => $uid, 'company_id' => $cid, 'email' => $body['email'], 'role' => $body['role'], 'status' => 'invited',
                '_locations' => array_values($body['location_ids'] ?? []), '_products' => [], 'invited_at' => null];
            if (!empty($body['send_invitation'])) {
                $api->invitations[] = $uid;
                $api->users[$uid]['invited_at'] = $api->tick();
            }
            return [201, ['data' => ['type' => 'company_user', 'attributes' => $api->userAttrs($api->users[$uid])],
                'meta' => ['invitation_link' => 'https://app.example.com/accept?token=SECRET']]];
        });
        $getUser = static fn (string $uid) => [200, ['data' => ['type' => 'company_user', 'attributes' => $api->userAttrs($api->users[$uid])]]];
        $this->route('GET', '/companies/([^/]+)/users/([^/]+)', fn ($req, $body, $q, $cid, $uid) => $getUser($uid));
        $this->route('PATCH', '/companies/([^/]+)/users/([^/]+)', function ($req, $body, $q, $cid, $uid) use ($api, $getUser) {
            if (isset($body['location_ids'])) {
                $api->users[$uid]['_locations'] = array_values($body['location_ids']);
            }
            if (isset($body['department'])) {
                $api->users[$uid]['department'] = $body['department'];
            }
            return $getUser($uid);
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/deactivate', function ($req, $body, $q, $cid, $uid) use ($api, $conflict, $getUser) {
            if ($api->users[$uid]['status'] === 'deactivated') {
                return $conflict('User is already deactivated');
            }
            $api->users[$uid]['status'] = 'deactivated';
            return $getUser($uid);
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/resend-invitation', function ($req, $body, $q, $cid, $uid) use ($api, $conflict) {
            if ($api->users[$uid]['status'] !== 'invited') {
                return $conflict('User does not have a pending invitation');
            }
            $api->invitations[] = $uid;
            $api->users[$uid]['invited_at'] = $api->tick();
            return [202, ['data' => ['type' => 'invitation_resend', 'attributes' => ['user_id' => $uid, 'email' => $api->users[$uid]['email']]]]];
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/reactivate', function ($req, $body, $q, $cid, $uid) use ($api, $getUser) {
            $api->users[$uid]['status'] = 'active';
            return $getUser($uid);
        });
        $this->route('GET', '/companies/([^/]+)/users/([^/]+)/connector-mappings', fn ($req, $body, $q, $cid, $uid) => [200, ['data' => $api->mappings[$uid] ?? []]]);
        $this->route('PUT', '/companies/([^/]+)/users/([^/]+)/connector-mappings', function ($req, $body, $q, $cid, $uid) use ($api) {
            foreach ($body['mappings'] as $m) {
                if (!in_array($api->connectors[$m['connector_id']]['status'] ?? null, ['active', 'connected'], true)) {
                    return [422, ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'connector not found or inactive']]];
                }
            }
            foreach ($body['mappings'] as $m) { // one extension, one location
                $lid = $api->connectors[$m['connector_id']]['location_id'];
                foreach ($api->mappings as $other => $maps) {
                    if ($other === $uid) {
                        continue;
                    }
                    foreach ($maps as $om) {
                        $olid = $api->connectors[$om['connector_id']]['location_id'] ?? null;
                        $clash = array_values(array_intersect($om['monitored_numbers'], $m['monitored_numbers']));
                        if ($olid !== $lid && $clash !== []) {
                            sort($clash);
                            return [409, ['error' => ['code' => 'CONFLICT', 'message' => "Extension {$clash[0]} is monitored at Other Co"]]];
                        }
                    }
                }
            }
            $api->mappings[$uid] = $body['mappings'];
            return [200, ['data' => $body['mappings']]];
        });
        $this->route('GET', '/locations/([^/]+)/users', fn ($req, $body, $q, $lid) => [200, self::page(array_map(fn ($u) => $api->locUser($u, $lid), $api->locationUsers($lid)), 'location_user')]);
        $this->route('GET', '/locations/([^/]+)/users/([^/]+)', fn ($req, $body, $q, $lid, $uid) => [200, ['data' => ['type' => 'location_user', 'attributes' => $api->locUser($api->users[$uid], $lid)]]]);
        $this->route('POST', '/locations/([^/]+)/users/([^/]+)/products/([^/]+)/enable', function ($req, $body, $q, $lid, $uid, $key) use ($api) {
            $api->addProduct($uid, $lid, $key);
            return [200, ['data' => ['product_key' => $key, 'enabled' => true]]];
        });
        $this->route('POST', '/locations/([^/]+)/users/([^/]+)/products/([^/]+)/disable', function ($req, $body, $q, $lid, $uid, $key) use ($api) {
            $api->users[$uid]['_products'][$lid] = array_values(array_diff($api->users[$uid]['_products'][$lid] ?? [], [$key]));
            return [200, ['data' => ['product_key' => $key, 'enabled' => false]]];
        });
        $this->route('PUT', '/locations/([^/]+)/users/([^/]+)/first-alert/email-preferences', function ($req, $body, $q, $lid, $uid) use ($api) {
            $api->emailPrefs[$lid . '|' . $uid] = $body;
            return [200, ['emailNotifications' => ['masterEnabled' => $body['masterEnabled'], 'alerts' => []]]];
        });
        $this->route('GET', '/locations/([^/]+)/users/([^/]+)/first-alert/notification-preferences', function ($req, $body, $q, $lid, $uid) use ($api) {
            $master = ($api->emailPrefs[$lid . '|' . $uid] ?? ['masterEnabled' => true])['masterEnabled'];
            $alerts = [];
            foreach ($api->rules as $r) {
                if ($r['location_id'] === $lid) {
                    $alerts[] = ['alertId' => $r['id'], 'alertName' => $r['name'], 'emailEnabled' => $master];
                }
            }
            return [200, ['emailNotifications' => ['masterEnabled' => $master, 'alerts' => $alerts], 'digest' => ['enabled' => false], 'webhook' => ['url' => null]]];
        });

        // conversation data (frontline)
        $this->route('GET', '/locations', fn () => [200, self::page($api->visibleLocations, 'location')]);
        $this->route('GET', '/calls', function ($req, $body, $q) use ($api) {
            $lids = isset($q['location_id']) ? explode(',', (string) $q['location_id']) : null;
            $term = $q['search'] ?? null;
            $rows = array_values(array_filter($api->callRows, static fn ($r) => (!$lids || in_array($r['location_id'] ?? null, $lids, true))
                && (!$term || str_contains(($r['caller_number'] ?? '') . ($r['summary'] ?? ''), $term))));
            return $api->paged($q, $rows, 'calls', ['total_calls' => count($rows), 'missed_calls' => 0]);
        });
        $this->route('GET', '/calls/([^/]+)', fn ($req, $body, $q, $cid) => isset($api->callDetails[$cid]) ? [200, ['data' => $api->callDetails[$cid]]]
            : [404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'not found']]]);
        $this->route('GET', '/calls/([^/]+)/transcript', fn () => [200, ['data' => ['transcript' => [['time' => 0.0, 'speaker' => 'Speaker 1', 'name' => 'Sam', 'text' => 'Hello']]]]]);
        $this->route('GET', '/alerts', function ($req, $body, $q) use ($api) {
            // as published: caller or callee name or number, summary text, or an exact lowercase alert id
            $term = strtolower((string) ($q['search'] ?? ''));
            $rows = [];
            foreach ($api->alertRows as $a) {
                $hit = $term === '' || $a['id'] === $term;
                foreach (['caller_name', 'caller_number', 'callee_name', 'callee_number', 'summary'] as $f) {
                    $hit = $hit || str_contains(strtolower((string) ($a[$f] ?? '')), $term);
                }
                if ($hit) {
                    $rows[] = $a;
                }
            }
            return $api->paged($q, $rows, 'alerts', ['total' => count($rows)]);
        });
        $this->route('GET', '/tasks', function ($req, $body, $q) use ($api) {
            $open = ($q['status'] ?? null) === 'open';
            $rows = array_values(array_filter($api->taskRows, static fn ($t) => !$open || in_array($t['status'], ['pending', 'in_progress', 'overdue'], true)));
            return [200, ['data' => $rows, 'meta' => ['has_more' => false, 'next_cursor' => null]]];
        });
        $this->route('GET', '/insights/dashboard', fn () => [200, ['data' => $api->insights]]);
    }
}
