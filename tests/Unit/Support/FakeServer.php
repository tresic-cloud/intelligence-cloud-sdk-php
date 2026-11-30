<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Support;

use IntelligenceCloud\Client;
use IntelligenceCloud\Testing\FakeApi;

/**
 * The SDK's own tests use the public fake, IntelligenceCloud\Testing\FakeApi. This wrapper gives them
 * reach into its private state (the Python tests read `api._rules` the same way) and a few names the
 * tests grew up with. It adds no behaviour: every request goes through FakeApi.
 *
 * @property array<string,array<string,mixed>> $companies
 * @property array<string,array<string,mixed>> $locations
 * @property array<string,array<string,mixed>> $groups
 * @property array<string,array<string,mixed>> $rules
 * @property array<string,array<string,mixed>> $connectors
 * @property array<string,array<string,mixed>> $users
 * @property array<string,mixed> $meExtra
 * @property string $connectorOutcome
 */
final class FakeServer
{
    public const RESELLER = '00000000-0000-4000-8000-0000000000aa';
    public const VERTICAL = '00000000-0000-4000-8000-0000000000bb';

    private const ALIASES = ['role' => 'role'];
    private readonly FakeApi $fake;

    public function __construct(string $connectorOutcome = 'active', string $role = 'reseller_admin', bool $strict = false)
    {
        $this->fake = new FakeApi($connectorOutcome, $role === 'reseller_admin' ? 'admin' : ($role === 'frontline_user' ? 'user' : $role), $strict);
    }

    public function api(): FakeApi
    {
        return $this->fake;
    }

    /** @param mixed ...$options */
    public function client(?string $role = null, mixed ...$options): Client
    {
        return $this->fake->client($role, ...$options);
    }

    public static function newId(): string
    {
        return Client::uuid4();
    }

    // ------------------------------------------------------------------ private state, by reference

    public function &__get(string $name): mixed
    {
        if ($name === 'connectorOutcome') {
            return $this->fake->connectorOutcome;
        }
        if ($name === 'calls') {
            $v = array_map(static fn ($r) => [$r->method, '/api/v1' . $r->path], $this->fake->requests);
            return $v;
        }
        if ($name === 'bodies') {
            $v = array_map(static fn ($r) => [$r->method, '/api/v1' . $r->path, $r->body], $this->fake->requests);
            return $v;
        }
        $ref = &(\Closure::bind(function &() use ($name) {
            return $this->$name;
        }, $this->fake, FakeApi::class))();
        return $ref;
    }

    public function __set(string $name, mixed $value): void
    {
        if ($name === 'connectorOutcome') {
            $this->fake->connectorOutcome = $value;
            return;
        }
        if ($name === 'role') {
            $value = $value === 'reseller_admin' ? 'admin' : ($value === 'frontline_user' ? 'user' : $value);
        }
        (\Closure::bind(function () use ($name, $value): void {
            $this->$name = $value;
        }, $this->fake, FakeApi::class))();
    }

    // ------------------------------------------------------------------ the log

    public function mark(): int
    {
        return count($this->fake->requests);
    }

    /** @return list<array{0:string,1:string}> */
    public function writes(int $start = 0): array
    {
        return $this->fake->writesSince($start);
    }

    public function count(string $method, string $pattern): int
    {
        return $this->fake->count($method, $pattern);
    }

    // ------------------------------------------------------------------ readers

    /** @return list<string> */
    public function products(string $uid, string $lid): array
    {
        return $this->fake->products($uid, $lid);
    }

    /** @return list<string> */
    public function numbers(string $uid, ?string $connectorId = null): array
    {
        return $this->fake->numbers($uid, $connectorId);
    }

    /** @return list<string> */
    public function faNumbers(string $lid): array
    {
        return $this->fake->faNumbers($lid);
    }

    /** @return list<string> */
    public function ihNumbers(string $lid): array
    {
        return $this->fake->ihNumbers($lid);
    }

    /** @return list<string> */
    public function groupMembers(string $lid, string $name): array
    {
        return $this->fake->groupMembers($lid, $name);
    }

    // ------------------------------------------------------------------ state changes the tests make behind the SDK's back

    public function addProduct(string $uid, string $lid, string $key): void
    {
        $users = &$this->users;
        $have = $users[$uid]['_products'][$lid] ?? [];
        if (!in_array($key, $have, true)) {
            $have[] = $key;
        }
        $users[$uid]['_products'][$lid] = $have;
    }

    public function removeMember(string $groupId, string $uid): void
    {
        $groups = &$this->groups;
        $groups[$groupId]['members'] = array_values(array_diff($groups[$groupId]['members'], [$uid]));
    }

    public function addMember(string $groupId, string $uid): void
    {
        $groups = &$this->groups;
        if (!in_array($uid, $groups[$groupId]['members'], true)) {
            $groups[$groupId]['members'][] = $uid;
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
        $companies = &$this->companies;
        $companies[$cid] = ['id' => $cid, 'company_name' => $name, 'primary_admin_contact_email' => $email,
            'reseller_id' => self::RESELLER, 'is_active' => true, 'mfa_enforced' => true, 'enabled_products' => ['after-call-copilot']];
        return $cid;
    }

    public function tick(): string
    {
        $c = &$this->clock;
        $c++;
        return sprintf('2026-11-01T00:00:%02dZ', $c);
    }

    /** Fail the write numbered $k (0-based, counted from now) with a 400, once. */
    public function armFailure(int $k): void
    {
        $this->fake->failWrite($k + 1, 400);
    }

    /** The next request whose "METHOD /path" matches $pattern fails after it may have left: a read timeout. */
    public function failNetwork(string $pattern): void
    {
        preg_match('#^\#\^(\w+) (.+)\$\##', $pattern, $m);
        $this->fake->failNext(network: 'read_timeout', method: $m[1] ?? null, path: $m[2] ?? null);
    }
}
