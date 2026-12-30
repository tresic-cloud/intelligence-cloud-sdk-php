<?php

declare(strict_types=1);

namespace IntelligenceCloud\Testing;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Accounts\Secrets;
use IntelligenceCloud\Internal\ApiKey;
use IntelligenceCloud\Internal\Dates;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Internal\SpecTables;
use Psr\Http\Message\RequestInterface;

/**
 * An in-memory Intelligence Cloud API for tests and CI. Use {@see client()} to get a real
 * {@see Client} wired to it, so your code runs unchanged. No network, no account; every value it
 * holds is fictional.
 *
 * It behaves like the API where it matters to callers: products, groups and alert email preferences
 * are per location; number mappings are company-wide with one extension per location (409
 * otherwise); new users start with alert email on; connectors settle in the background; a duplicate
 * email is 409; access tokens expire and are renewed; and **sending a refresh token a second time
 * ends every session of that login**, as on the platform (the old access token stops working; the
 * next call signs in).
 *
 * **Strict mode** (`strict: true`, the default) refuses, with the API's error shape:
 *
 * - a path or method the published spec does not define (404);
 * - a query parameter it does not define (400), or a query value of the wrong type (integer,
 *   boolean), outside its enum, or not in its format (uuid, date-time, date) (400);
 * - a body missing a required top-level field, with a top-level field the spec does not define, or
 *   with a top-level field of the wrong JSON type, outside its enum or not in its format; for a list,
 *   each item's type, enum and format (422).
 *
 * It does **not** check nested objects, rules that join several fields, or how the platform searches
 * and sorts; its data is simpler than the platform's. Run once against a test company before release.
 *
 * **API keys.** `client(apiKey: FakeApi::FAKE_API_KEY)` builds a client that uses a key; it acts as the
 * fake's reseller admin. `client(role: 'user', apiKey: ...)` builds a client with a frontline user's own
 * key: it acts as that user, conversation data included, as the platform does (with `asUser`, as that
 * seeded person). A key belongs to one login: building a client for someone else with a key already used
 * in this fake throws `InvalidRequestError`. A key no client was built with acts as the reseller admin.
 * `FakeApi::newApiKey()` makes a fresh key for each person. Deactivating a person revokes their keys
 * for good (reactivating does not bring them back), and deactivating a company revokes every key of its
 * people: the next request gets 401 API_KEY_INVALID, as on the platform. Any key that passes the client's check works, except
 * `FAKE_REVOKED_API_KEY`, which the fake answers with 401 API_KEY_INVALID, as the platform does for an
 * expired or revoked key. Requests sent with a key to a route the platform never accepts with one
 * (sign-in, sign-in codes, `/products`, `/connector-types`) get 403 API_KEY_NOT_ALLOWED; the client
 * refuses the sign-in and sign-in code requests before sending.
 *
 * **Supported surface** (everything else is internal and may change): the constructor, `client`, `newApiKey`,
 * `httpHandler`, `seedCustomer`, `seedCalls`, `$connectorOutcome`, `failNext`, `failWrite`,
 * `networkDown`, `rateLimit`, `expireAccessTokens`, the request log (`$requests`, `writes`,
 * `writesSince`, `count`, `resetLog`, `authLog`) and the readers `products`, `numbers`,
 * `faNumbers`, `ihNumbers`, `groupMembers`.
 */
final class FakeApi
{
    public const CONNECTOR_OUTCOMES = ['active', 'connected', 'error', 'stuck'];
    /** A fictional API key the fake accepts: the client built with it acts as a reseller admin. */
    public const FAKE_API_KEY = 'icl_live_HJI6vuAifyVe_Ydfo058NlTElsVwqOIb6WRZnVRgHsLJa65oxgZnklfB_0s3z7Z';
    /** A fictional API key the fake treats as revoked: every request gets 401 API_KEY_INVALID. */
    public const FAKE_REVOKED_API_KEY = 'icl_live_000000000000_0000000000000000000000000000000000000000000_3x6H6V';
    /** Routes the platform never accepts with an API key: [method, path pattern]. */
    private const KEY_REFUSED = [['*', '#^/auth/#'], ['*', '#^/resellers/[^/]+/companies/mfa$#'], ['GET', '#^/products$#'], ['GET', '#^/connector-types$#']];
    /** Failures `failNext(network: …)` can produce. */
    public const SIGN_IN_OUTCOMES = ['mfa_required', 'password_expired', 'invalid_credentials'];
    public const NETWORK_FAILURES = ['connect', 'read_timeout', 'write_timeout', 'reused_timeout', 'undecodable'];

    private const RESELLER = '00000000-0000-4000-8000-0000000000aa';
    private const VERTICAL = '00000000-0000-4000-8000-0000000000bb';
    private const CONNECTOR_TYPES = [['key' => 'netsapiens', 'name' => 'NetSapiens'], ['key' => 'examplepbx', 'name' => 'Example PBX']];
    private const SECRET_WORDS = ['key', 'secret', 'token', 'password'];
    private const ROLES = ['admin' => 'reseller_admin', 'user' => 'frontline_user'];
    private const UUID_PATH = '[^/]+';

    /** What the client's connectors settle in: active, connected, error or stuck (never settles). */
    public string $connectorOutcome;
    /** @var list<FakeRequest> every request after sign-in, oldest first */
    public array $requests = [];

    /** @var list<array{0:string,1:string}> */
    private array $authLog = [];
    private string $role;
    private bool $strict;
    /** @var array<string,array<string,mixed>> */
    private array $companies = [];
    /** @var array<string,array<string,mixed>> */
    private array $locations = [];
    /** @var array<string,array<string,mixed>> */
    private array $groups = [];
    /** @var array<string,array<string,mixed>> */
    private array $rules = [];
    /** @var array<string,array<string,mixed>> */
    private array $connectors = [];
    /** @var array<string,array<string,mixed>> */
    private array $ihSetup = [];
    /** @var array<string,bool> */
    private array $ihConfig = [];
    /** @var array<string,array<string,mixed>> */
    private array $faConfig = [];
    /** @var array<string,array<string,mixed>> */
    private array $users = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $mappings = [];
    /** @var array<string,array<string,mixed>> */
    private array $emailPrefs = [];
    /** @var array<string,array<string,mixed>> */
    private array $afterCallHooks = [];
    /** @var array<string,list<array<string,mixed>>> */
    private array $domains = [];
    /** @var list<array<string,mixed>> */
    private array $visibleLocations = [];
    /** @var list<array<string,mixed>> */
    private array $callRows = [];
    /** @var array<string,array<string,mixed>> */
    private array $callDetails = [];
    /** @var list<array<string,mixed>> */
    private array $alertRows = [];
    /** @var list<array<string,mixed>> */
    private array $taskRows = [];
    /** @var array<string,mixed> */
    private array $insights = [];
    /** @var list<string> user ids emailed an invitation, in order */
    private array $invitations = [];
    /** @var list<array<string,mixed>> connector settings as sent (keys included), for the SDK's own tests */
    private array $secretsSent = [];
    /** @var array<string,mixed> */
    private array $meExtra = [];
    private int $clock = 0;
    /** @var array<string,array{0:string,1:string}> live access token => role, email */
    private array $access = [];
    /** @var array<string,array{0:string,1:string}> unused refresh token => role, email */
    private array $refresh = [];
    /** @var array<string,string> used refresh token => email */
    private array $usedRefresh = [];
    /** @var array<string,string> email => role */
    private array $logins = [];
    /** @var array<string,array{0:string,1:string}> SHA-256 of a key => role, email (the key itself is never kept) */
    private array $keyOwners = [];
    /** @var array<string,string> SHA-256 of a revoked key => reason (owner_deactivated, company_deactivated); never brought back */
    private array $revokedKeys = [];
    private int $tokenN = 0;
    private string $requestRole;
    private ?string $requestEmail = null;
    /** @var array{0:int,1:int}|null writes left before the failing one, status */
    private ?array $fail = null;
    /** @var list<array<string,mixed>> */
    private array $nextFailures = [];
    private bool $down = false;
    /** @var array{0:int,1:float} */
    private array $limited = [0, 0.0];
    /** @var list<array{0:int,1:int,2:string,3:string,4:string}> */
    private array $ops = [];
    /** @var list<array{0:string,1:string,2:\Closure}> */
    private array $routes = [];

    public function __construct(string $connectorOutcome = 'active', string $role = 'admin', bool $strict = true)
    {
        if (!in_array($connectorOutcome, [...self::CONNECTOR_OUTCOMES, 'connecting'], true)) {
            throw new \InvalidArgumentException('connectorOutcome: one of ' . implode(', ', self::CONNECTOR_OUTCOMES));
        }
        $this->connectorOutcome = $connectorOutcome;
        $this->role = self::ROLES[$role] ?? $role;
        $this->requestRole = $this->role;
        $this->strict = $strict;
        $rows = [];
        foreach (SpecTables::OPERATIONS as $opId => $op) {
            $rows[] = [substr_count($op['path'], '{'), -strlen($op['path']), $op['method'],
                '#^' . preg_replace('/\{[^}]+\}/', '[^/]+', $op['path']) . '$#', $opId];
        }
        usort($rows, static fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        $this->ops = $rows;
        $this->register();
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['requests' => count($this->requests), 'role' => $this->role, 'strict' => $this->strict]; // no state, no secrets
    }

    // ================================================================== public surface

    /**
     * A real Client wired to this fake. `$role`: "admin" (an administrator login) or "user" (a
     * person's own login); default the role given to FakeApi. `$asUser` (with role "user"): the user id or
     * email of a person `seedCustomer()` created; the client signs in as them, so the calls, alerts, tasks and
     * Insights Hub it sees follow their license and teams. Clients for the same person share that login's
     * sessions. Other named arguments go to the Client
     * constructor, for example `maskNumbers: false`. Waits (retries, connector checks) do not sleep
     * unless you pass `sleeper`. With `apiKey` (for example `FakeApi::FAKE_API_KEY`) the client uses
     * that key and never signs in: without a role, or with role "admin", it acts as the fake's reseller
     * admin; with role "user" it is that frontline user's own key and acts as them, conversation data
     * included (with `$asUser`, as that seeded person). A key belongs to one login: a key already used
     * here for someone else throws InvalidRequestError.
     *
     * @param mixed ...$clientOptions
     */
    public function client(?string $role = null, ?string $asUser = null, mixed ...$clientOptions): Client
    {
        if (isset($clientOptions['httpClient'])) {
            throw new InvalidRequestError('FakeApi::client() wires the fake as the HTTP client: do not pass httpClient');
        }
        if ($role !== null && !isset(self::ROLES[$role]) && !in_array($role, self::ROLES, true)) {
            throw new InvalidRequestError('role: "admin" or "user"');
        }
        $r = $role !== null ? (self::ROLES[$role] ?? $role) : $this->role;
        if ($asUser !== null) {
            if ($r !== 'frontline_user' || isset($clientOptions['apiKey']) && $role === null) {
                throw new InvalidRequestError('asUser needs role: "user"');
            }
            $found = null;
            foreach ($this->users as $u) {
                if ($u['id'] === $asUser || $u['email'] === $asUser) {
                    $found = $u;
                    break;
                }
            }
            if ($found === null) {
                throw new InvalidRequestError('asUser: the user id or email of a person seedCustomer created');
            }
            $email = $found['email'];
        } elseif (isset($clientOptions['apiKey'])) {
            $email = null; // decided by the key below
        } else {
            $email = sprintf('%s.%d@example.com', $r === 'reseller_admin' ? 'admin' : 'user', count($this->logins) + 1);
        }
        $clientOptions += ['sleeper' => static function (float $seconds): void {
        }];
        $http = new GuzzleClient(['handler' => HandlerStack::create($this->httpHandler())]);
        if (isset($clientOptions['apiKey'])) {
            $client = new Client(...($clientOptions + ['httpClient' => $http])); // a key the Client refuses is never recorded
            $this->bindKey($clientOptions['apiKey'], $role === null ? 'reseller_admin' : $r, $email);
            return $client;
        }
        $this->logins[$email] = $r;
        // The fake's own password clients do not repeat the client's deprecation warning to your tests.
        set_error_handler(static fn (int $no, string $msg): bool => $msg === Client::PASSWORD_DEPRECATION, E_USER_DEPRECATED);
        try {
            return new Client(...($clientOptions + ['email' => $email, 'password' => 'fake-password', 'httpClient' => $http]));
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Record who `$key` belongs to: the reseller admin, or a frontline user (a seeded person's email, or
     * a new generic login when `$email` is null). Only a SHA-256 of the key is kept. A key that already
     * belongs to someone else in this fake is refused, without the key in the message.
     */
    private function bindKey(string $key, string $role, ?string $email): void
    {
        $hash = hash('sha256', $key);
        $known = $this->keyOwners[$hash] ?? null;
        if ($role === 'reseller_admin') {
            $owner = ['reseller_admin', 'api-key-owner@example.com'];
        } elseif ($email !== null) {
            $owner = [$role, $email];
        } elseif ($known !== null && $known[0] === $role && str_starts_with($known[1], 'key-user.')) {
            $owner = $known; // the same generic frontline key again
        } else {
            $owner = [$role, sprintf('key-user.%d@example.com', count($this->keyOwners) + 1)];
        }
        if ($known !== null && $known !== $owner) {
            throw new InvalidRequestError('This API key already belongs to another login in this fake; use FakeApi::newApiKey() for a second one.');
        }
        $this->keyOwners[$hash] = $owner;
    }

    /**
     * Revoke for good every key bound to a seeded person who matches `$whose` (given the person's record),
     * as the platform does when it deactivates the person (owner_deactivated) or their company
     * (company_deactivated). Reactivating does not bring a key back.
     */
    private function revokeKeys(string $reason, \Closure $whose): void
    {
        foreach ($this->keyOwners as $hash => [$role, $email]) {
            if ($role !== 'frontline_user' || isset($this->revokedKeys[$hash])) {
                continue;
            }
            foreach ($this->users as $u) {
                if ($u['email'] === $email && $whose($u)) {
                    $this->revokedKeys[$hash] = $reason;
                }
            }
        }
    }

    /**
     * A fresh fictional API key that passes the client's check, different on every call, so each person
     * in a test can have their own: `$api->client(role: 'user', asUser: $email, apiKey: FakeApi::newApiKey())`.
     * The fake accepts it; it works nowhere else.
     */
    public static function newApiKey(): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
        $part = static function (int $n) use ($alphabet): string {
            $out = '';
            for ($i = 0; $i < $n; $i++) {
                $out .= $alphabet[random_int(0, 61)];
            }
            return $out;
        };
        $body = 'icl_live_' . $part(12) . '_' . $part(43);
        return $body . '_' . ApiKey::checksum($body);
    }

    /**
     * The fake as a Guzzle handler, to send a request the SDK would refuse (an unknown path, a
     * body the spec does not define) and see how the fake answers: `new GuzzleClient(['handler' =>
     * HandlerStack::create($api->httpHandler()), 'http_errors' => false])`.
     */
    public function httpHandler(): callable
    {
        return function (RequestInterface $req, array $options): PromiseInterface {
            try {
                return Create::promiseFor($this->dispatch($req));
            } catch (\Throwable $e) {
                return Create::rejectionFor($e);
            }
        };
    }

    /**
     * Read-only values as properties: `$api->writes` (every write request so far as [method, path], oldest
     * first) and `$api->authLog` (sign-in and token renewal, see authLog()). `$api->requests` is the full log.
     *
     * @return list<array{0:string,1:string}>|null
     */
    public function __get(string $name): ?array
    {
        return match ($name) {
            'writes' => $this->writesSince(0),
            'authLog' => $this->authLog,
            default => throw new \Error(sprintf('Undefined property: %s::$%s', self::class, $name)),
        };
    }

    public function __isset(string $name): bool
    {
        return $name === 'writes' || $name === 'authLog';
    }

    /**
     * @deprecated Read the property `$writes`.
     * @return list<array{0:string,1:string}> every write request so far as [method, path], oldest first
     */
    public function writes(): array
    {
        return $this->writesSince(0);
    }

    /**
     * The writes after `$start` (an index into `$requests`, e.g. `count($api->requests)`).
     *
     * @return list<array{0:string,1:string}>
     */
    public function writesSince(int $start = 0): array
    {
        $out = [];
        foreach (array_slice($this->requests, $start) as $r) {
            if ($r->method !== 'GET') {
                $out[] = [$r->method, $r->path];
            }
        }
        return $out;
    }

    /**
     * Sign-in and token renewal, oldest first: ["login" | "refresh" | "refresh_reused", email].
     * "refresh_reused" means a used refresh token was sent again and every session of that login ended.
     *
     * @deprecated Read the property `$authLog`.
     * @return list<array{0:string,1:string}>
     */
    public function authLog(): array
    {
        return $this->authLog;
    }

    /** How many requests matched `$method` and the path regex `$pattern` (without /api/v1). */
    public function count(string $method, string $pattern): int
    {
        $n = 0;
        foreach ($this->requests as $r) {
            if ($r->method === $method && preg_match('#^' . $pattern . '$#', $r->path)) {
                $n++;
            }
        }
        return $n;
    }

    /** Forget the request log and the auth log (state is kept). */
    public function resetLog(): void
    {
        $this->requests = [];
        $this->authLog = [];
    }

    /** Make the `$nth` write from now (1 = the next one) fail once with `$status`. */
    public function failWrite(int $nth = 1, int $status = 400): void
    {
        if ($nth < 1) {
            throw new \InvalidArgumentException('nth: 1 or more');
        }
        $this->fail = [$nth - 1, $status];
    }

    /**
     * Make the next request that matches `$method` and the path regex `$path` (without /api/v1;
     * sign-in is "/auth/login", renewal "/auth/refresh") fail once: with HTTP `$status`, or with a
     * `$network` failure: "connect" (never left), "read_timeout" or "write_timeout" (left, no answer),
     * "reused_timeout" (a timeout after the request was written on a connection that was already open:
     * its connect time is 0, but the request left), or "undecodable" (an answer that cannot be read). A
     * renewal that fails with a network failure other than "connect" has used its refresh token. A
     * renewal that fails with a status answers before the token is used. A status failure comes before the
     * platform acts by default (nothing was written, no token used); with `$afterProcessing` true the platform
     * processes the request first (the write happens, the refresh token is rotated) and the gateway then
     * answers with the status. A 429 always comes before.
     *
     * The network failures are Guzzle exceptions as a real transfer would raise them, with the cURL
     * error number and transfer figures in the handler context: connect is a ConnectException with errno 7
     * and request size and pretransfer time 0 (could not connect: nothing left); read_timeout and
     * write_timeout are errno 28 after a connection was made, with a request size and pretransfer time
     * (the request may have left); reused_timeout is errno 28 with connect time 0 but a request size and a
     * pretransfer time (an open connection: the request left); undecodable is a RequestException with
     * errno 61 (the answer could not be decoded).
     *
     * `$signIn`: the next sign-in answers "mfa_required" (MfaRequiredError), "password_expired"
     * (PasswordExpiredError) or "invalid_credentials" (AuthError, 401).
     */
    public function failNext(?int $status = null, ?string $network = null, ?string $method = null, ?string $path = null, ?float $retryAfter = null, bool $afterProcessing = false, ?string $signIn = null): void
    {
        if (($status !== null) + ($network !== null) + ($signIn !== null) !== 1) {
            throw new \InvalidArgumentException('failNext: give one of status, network or signIn');
        }
        if ($signIn !== null) {
            if (!in_array($signIn, self::SIGN_IN_OUTCOMES, true)) {
                throw new \InvalidArgumentException('signIn: one of ' . implode(', ', self::SIGN_IN_OUTCOMES));
            }
            $method = 'POST';
            $path = '/auth/login';
        }
        if ($network !== null && !in_array($network, self::NETWORK_FAILURES, true)) {
            throw new \InvalidArgumentException('network: one of ' . implode(', ', self::NETWORK_FAILURES));
        }
        $this->nextFailures[] = ['status' => $status, 'network' => $network, 'sign_in' => $signIn, 'method' => $method,
            'path' => $path !== null ? '#^' . $path . '$#' : null, 'retry_after' => $retryAfter, 'after' => $afterProcessing];
    }

    /** Every request fails as if there were no network (the client throws a network error). */
    public function networkDown(bool $down = true): void
    {
        $this->down = $down;
    }

    /** The next `$count` requests (sign-in included) answer 429 with `Retry-After`. */
    public function rateLimit(int $count = 1, float $retryAfter = 1): void
    {
        $this->limited = [$count, $retryAfter];
    }

    /**
     * Settle connectors that are waiting ("connecting"): the one with this id, or every waiting one at this
     * location. `$outcome`: "active", "connected" or "error". Returns how many were settled.
     */
    public function settleConnector(string $connectorOrLocation, string $outcome = 'active'): int
    {
        if (!in_array($outcome, ['active', 'connected', 'error'], true)) {
            throw new \InvalidArgumentException('outcome: "active", "connected" or "error"');
        }
        $n = 0;
        foreach ($this->connectors as &$c) {
            if (($c['id'] === $connectorOrLocation || $c['location_id'] === $connectorOrLocation) && $c['status'] === 'connecting') {
                $c['status'] = $outcome;
                $c['_outcome'] = $outcome;
                if ($outcome === 'error') {
                    $c['state_reason'] = 'invalid_permissions';
                }
                $n++;
            }
        }
        return $n;
    }

    /** Every access token stops working, as when they expire: the next call renews its token. */
    public function expireAccessTokens(): void
    {
        $this->access = [];
    }

    // ================================================================== state readers

    /** @return list<string> the products a user has at a location */
    public function products(string $userId, string $locationId): array
    {
        $p = $this->users[$userId]['_products'][$locationId] ?? [];
        sort($p);
        return $p;
    }

    /** @return list<string> the numbers mapped to a user (on one connector, or on all) */
    public function numbers(string $userId, ?string $connectorId = null): array
    {
        $out = [];
        foreach ($this->mappings[$userId] ?? [] as $m) {
            if ($connectorId === null || $m['connector_id'] === $connectorId) {
                array_push($out, ...$m['monitored_numbers']);
            }
        }
        return $out;
    }

    /** @return list<string> the lines First Alert watches at a location */
    public function faNumbers(string $locationId): array
    {
        $out = [];
        foreach ($this->faConfig[$locationId]['connector_mappings'] ?? [] as $m) {
            array_push($out, ...$m['monitored_numbers']);
        }
        return $out;
    }

    /** @return list<string> the lines Insights Hub covers at a location */
    public function ihNumbers(string $locationId): array
    {
        $out = [];
        foreach ($this->ihSetup[$locationId]['connector_mappings'] ?? [] as $m) {
            array_push($out, ...$m['monitored_numbers']);
        }
        return $out;
    }

    /** @return list<string> the user ids in the named group at a location */
    public function groupMembers(string $locationId, string $name): array
    {
        foreach ($this->groups as $g) {
            if ($g['location_id'] === $locationId && $g['group_name'] === $name) {
                return $g['members'];
            }
        }
        return [];
    }

    // ================================================================== seed data (fictional)

    /**
     * Build "Riverbend Auto Group" through the account layer: `$teams` teams with connectors, the
     * Management location, groups and the Low Sentiment alert (the phrase alerts stay pending: the
     * fake holds no phrase lists). With `$people`, two Base Users per team and one Base Manager on
     * every team. The request log is cleared afterwards.
     */
    public function seedCustomer(int $teams = 1, bool $people = true): SeededCustomer
    {
        $outcome = $this->connectorOutcome;
        $this->connectorOutcome = 'active';
        $seededPeople = [];
        // The seed uses mfaOff on its own password login: its deprecation is not your code's.
        set_error_handler(static fn (int $no, string $msg): bool => str_contains($msg, 'mfaOff is deprecated'), E_USER_DEPRECATED);
        try {
            $acc = $this->client('admin')->accounts;
            $teamSpec = static fn (int $i): TeamSpec => new TeamSpec(
                name: $i === 0 ? 'Riverbend - Main' : sprintf('Riverbend - Team %d', $i + 1),
                street: sprintf('%d River Rd', 100 + $i),
                city: 'Springfield',
                state: 'IL',
                country: 'US',
                zipcode: '62701',
                vertical: 'service-providers',
            );
            $conn = static fn (int $i): ConnectorSpec => ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', sprintf('riverbend%d.example.com', $i + 1), 'example-key');
            $cust = $acc->createCustomer(new CustomerSpec(
                companyName: 'Riverbend Auto Group',
                admin: new PersonSpec('pat.lee@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
                team: $teamSpec(0),
                connector: $conn(0),
                mfaOff: true,
            ));
            for ($i = 1; $i < $teams; $i++) {
                $acc->addTeam($cust, $teamSpec($i), $conn($i));
            }
            $cust = $acc->getCustomer($cust->companyId); // a Customer is a snapshot: read it back with every team
            $baseUsers = [];
            $managers = [];
            if ($people) {
                foreach ($cust->teams as $i => $t) {
                    foreach ([1, 2] as $j) {
                        $email = sprintf('base.user%d%d@example.com', $i + 1, $j);
                        $m = $acc->addBaseUser($cust, new PersonSpec($email, 'Base', sprintf('User %d%d', $i + 1, $j)), $t, sprintf('2%02d%d', $i + 1, $j), invite: false);
                        $baseUsers[$email] = $m->userId;
                        $seededPeople[] = new SeededPerson($m->userId, $email, 'base_user', [$t->locationId], [sprintf('2%02d%d', $i + 1, $j)]);
                    }
                }
                $mgr = $acc->addBaseManager($cust, new PersonSpec('dana.cho@example.com', 'Dana', 'Cho'), $cust->teams, line: '2001', invite: false);
                $managers['dana.cho@example.com'] = $mgr->userId;
                $seededPeople[] = new SeededPerson($mgr->userId, 'dana.cho@example.com', 'base_manager', array_map(static fn ($t) => $t->locationId, $cust->teams), ['2001']);
            }
            $this->visibleLocations = [];
            foreach (array_merge($cust->management !== null ? [$cust->management] : [], $cust->teams) as $t) {
                $this->visibleLocations[] = ['id' => $t->locationId, 'location_name' => $t->name];
            }
            // the customer as it stands now (the layout read back includes the people's work)
            $cust = $acc->getCustomer($cust->companyId);
        } finally {
            restore_error_handler();
            $this->connectorOutcome = $outcome;
        }
        $this->resetLog();
        return new SeededCustomer($cust, $baseUsers, $managers, $seededPeople);
    }

    /**
     * Add `$n` fictional calls (today, or on `$day`: "YYYY-MM-DD" or a DateTimeInterface, at noon in
     * the default time zone) for user logins to read, each with a detail record, an open task and,
     * for every other call, an "Upset Customer" alert. Callers use 555-01xx numbers; each call reaches a
     * seeded Base User's line at that location in turn (so a person signed in with `asUser` sees their own).
     * `$recording`: each call has a recording link (an example.com https address that expires in two hours).
     * `$topics`: topic volumes and rising topics for `topics()` and the Insights Hub dashboard. Returns the
     * call ids, newest first.
     *
     * @return list<string>
     */
    public function seedCalls(int $n = 3, ?string $locationId = null, \DateTimeInterface|string|null $day = null, bool $alerts = true, bool $tasks = true, bool $recording = false, bool $topics = false): array
    {
        $names = ['Morgan Diaz', 'Riley Park', 'Avery Lane', 'Jamie Fox', 'Quinn Hale'];
        $lid = $locationId ?? ($this->visibleLocations !== [] ? $this->visibleLocations[count($this->visibleLocations) - 1]['id'] : Client::uuid4());
        if ($this->visibleLocations === []) {
            $this->visibleLocations = [['id' => $lid, 'location_name' => 'Riverbend - Main']];
        }
        if ($day === null) {
            $base = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('-5 minutes');
        } else {
            $date = $day instanceof \DateTimeInterface ? $day->format('Y-m-d') : $day;
            $zone = $day instanceof \DateTimeInterface ? $day->getTimezone() : new \DateTimeZone(date_default_timezone_get());
            $base = new \DateTimeImmutable($date . ' 12:00:00', $zone);
        }
        $lines = [];
        foreach ($this->users as $u) {
            $at = $u['_products'][$lid] ?? [];
            if (in_array($lid, $u['_locations'], true) && in_array('after-call-copilot', $at, true) && !in_array('insights-hub', $at, true)) {
                foreach ($this->mappings[$u['id']] ?? [] as $m) {
                    if (($this->connectors[$m['connector_id']]['location_id'] ?? null) === $lid) {
                        foreach ($m['monitored_numbers'] as $num) {
                            $lines[] = $num;
                        }
                    }
                }
            }
        }
        $lines = $lines !== [] ? $lines : ['2101'];
        $expires = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+2 hours')->format('Y-m-d\TH:i:s\Z');
        $ids = [];
        $newCalls = $newTasks = $newAlerts = [];
        for ($i = 0; $i < $n; $i++) {
            $cid = Client::uuid4();
            $when = $base->modify("-{$i} minutes")->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $row = ['id' => $cid, 'call_date' => $when, 'call_type' => 'inbound', 'status' => 'completed', 'duration' => 120 + $i,
                'caller_name' => $names[$i % count($names)], 'caller_number' => sprintf('+1555555%04d', 100 + $i % 100),
                'callee_name' => 'Riverbend front desk', 'callee_number' => $lines[$i % count($lines)], 'location_id' => $lid,
                'summary' => 'The caller asked about a service appointment.', 'sentiment' => 'neutral',
                'sentiment_score' => 0, 'task_count' => $tasks ? 1 : 0];
            $newCalls[] = $row;
            $this->callDetails[$cid] = $row + [
                'analysis' => ['summary' => ['text' => $row['summary'], 'key_points' => ['Asked about an appointment'], 'action_items' => ['Call back']],
                    'sentiment' => ['overall' => 'neutral'], 'topics' => [['name' => 'Service']]],
                'tasks' => $tasks ? [['id' => Client::uuid4(), 'title' => 'Call back', 'status' => 'pending', 'due_date' => null]] : [],
            ];
            if ($recording) {
                $this->callDetails[$cid]['vcon'] = ['recording_url' => "https://media.example.com/recordings/$cid.wav?sig=example",
                    'recording_url_expires_at' => $expires, 'recording_mime_type' => 'audio/wav'];
            }
            if ($tasks) {
                $newTasks[] = ['id' => Client::uuid4(), 'title' => 'Call back', 'status' => 'pending', 'due_date' => null, 'call_id' => $cid, 'location_id' => $lid];
            }
            if ($alerts && $i % 2 === 0) {
                $newAlerts[] = ['id' => Client::uuid4(), 'call_id' => $cid, 'call_date' => $when, 'caller_name' => $row['caller_name'],
                    'caller_number' => $row['caller_number'], 'callee_name' => $row['callee_name'], 'callee_number' => $row['callee_number'],
                    'summary' => $row['summary'], 'sentiment' => 'negative', 'sentiment_score' => -30, 'keywords' => ['Upset Customer'], 'topics' => []];
            }
            $ids[] = $cid;
        }
        $this->callRows = [...$newCalls, ...$this->callRows]; // newest first, as the API lists them
        if ($topics) {
            $total = count($this->callRows);
            $this->insights = [
                'stats' => ['total_calls' => $total, 'answered_calls' => $total, 'unanswered_calls' => 0],
                'topic_call_volumes' => [['name' => 'Service', 'slug' => 'service', 'call_count' => $n], ['name' => 'Billing', 'slug' => 'billing', 'call_count' => max(1, intdiv($n, 2))]],
                'trending_topics' => [
                    ['name' => 'Service', 'slug' => 'service', 'call_count' => $n, 'previous_call_count' => 1, 'percentage_change' => 100, 'trend_data' => []],
                    ['name' => 'Hours', 'slug' => 'hours', 'call_count' => 1, 'previous_call_count' => 2, 'percentage_change' => -50, 'trend_data' => []],
                ],
            ];
        }
        $this->taskRows = [...$newTasks, ...$this->taskRows];
        $this->alertRows = [...$newAlerts, ...$this->alertRows];
        return $ids;
    }

    // ================================================================== dispatch

    private function dispatch(RequestInterface $req): Response
    {
        $method = $req->getMethod();
        $full = $req->getUri()->getPath();
        $path = str_starts_with($full, '/api/v1') ? substr($full, strlen('/api/v1')) : $full;
        $raw = (string) $req->getBody();
        $body = null;
        $badJson = false;
        if ($raw !== '') {
            try {
                $body = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $badJson = true;
            }
        }
        $query = self::parseQuery($req->getUri()->getQuery());
        $opId = $this->operation($method, $path);
        $auth = $path === '/auth/login' || $path === '/auth/refresh';
        $rec = null;
        if ($auth) {
            // every sign-in and renewal attempt is logged, whatever answers it
            if ($path === '/auth/login') {
                $who = is_array($body) ? ($body['email'] ?? null) : null;
            } else {
                $tok = is_array($body) ? ($body['refresh_token'] ?? null) : null;
                $who = is_string($tok) ? (($this->refresh[$tok][1] ?? null) ?? ($this->usedRefresh[$tok] ?? null)) : null;
            }
            $this->authLog[] = [$path === '/auth/login' ? 'login' : 'refresh', (string) ($who ?? 'None')];
        } elseif ($path !== '/auth/logout') {
            $rec = new FakeRequest($method, $path, $query, is_array($body) ? Secrets::mask($body) : $body, $opId);
            $this->requests[] = $rec;
        }
        if ($this->down) {
            return $this->failureResponse(['network' => 'connect', 'status' => null, 'sign_in' => null, 'retry_after' => null], $req, $rec);
        }
        [$count, $retryAfter] = $this->limited;
        if ($count > 0) {
            $this->limited = [$count - 1, $retryAfter];
            return $this->done($rec, $this->json(429, ['error' => ['code' => 'RATE_LIMITED', 'message' => 'Too many requests']], ['Retry-After' => (string) $retryAfter]));
        }
        $failure = $this->takeFailure($method, $path);
        if ($failure !== null && $failure['network'] === 'connect') {
            return $this->failureResponse($failure, $req, $rec); // never left: nothing happens on the server
        }
        if ($badJson) {
            return $this->done($rec, $this->error(400, 'VALIDATION_ERROR', 'The body is not JSON'));
        }
        if ($this->strict) {
            $refused = $this->checkStrict($opId, $method, $path, $query, $body);
            if ($refused !== null) {
                return $this->done($rec, $refused);
            }
        } elseif ($opId === null) {
            return $this->done($rec, $this->error(501, 'NOT_IMPLEMENTED', "$method $path is not served by this fake"));
        }
        $bearer = $req->getHeaderLine('Authorization');
        $presented = str_starts_with($bearer, 'Bearer icl_') ? substr($bearer, 7) : null;
        if ($presented !== null) {
            if (!ApiKey::isValid($presented) || hash_equals(self::FAKE_REVOKED_API_KEY, $presented) || isset($this->revokedKeys[hash('sha256', $presented)])) {
                return $this->done($rec, $this->json(401, ['error' => ['code' => 'API_KEY_INVALID', 'message' => 'The API key cannot be used.']],
                    ['WWW-Authenticate' => 'Bearer error="invalid_token"']));
            }
            foreach (self::KEY_REFUSED as [$m, $rx]) {
                if (($m === '*' || $m === $method) && preg_match($rx, $path) === 1) {
                    return $this->done($rec, $this->error(403, 'API_KEY_NOT_ALLOWED', 'API keys cannot be used for this request.'));
                }
            }
            if ($method === 'PATCH' && preg_match('#^/companies/[^/]+$#', $path) === 1 && is_array($body) && array_key_exists('mfa_enforced', $body)) {
                return $this->done($rec, $this->error(403, 'API_KEY_NOT_ALLOWED', 'API keys cannot be used for this request.'));
            }
        }
        if ($path === '/auth/login') {
            if ($failure !== null) {
                return $this->failureResponse($failure, $req, null);
            }
            $email = (string) (is_array($body) ? ($body['email'] ?? '') : '');
            $role = $this->logins[$email] ?? $this->role;
            return $this->json(200, $this->issue($role, $email));
        }
        if ($path === '/auth/refresh') {
            if ($failure !== null && $failure['network'] === null && (!$failure['after'] || (int) $failure['status'] === 429)) {
                return $this->failureResponse($failure, $req, null); // answered before the token was used (a 429 always)
            }
            $tok = is_array($body) ? ($body['refresh_token'] ?? null) : null;
            $reused = is_string($tok) && isset($this->usedRefresh[$tok]);
            $owner = $this->useRefresh($tok);
            if ($reused) {
                $this->authLog[count($this->authLog) - 1] = ['refresh_reused', $this->usedRefresh[$tok]]; // every session of that login ended
            }
            $issued = $owner !== null ? $this->issue($owner[0], $owner[1]) : null;
            if ($failure !== null) {
                return $this->failureResponse($failure, $req, null); // the token is used already (a network failure after sending, or afterProcessing)
            }
            if ($issued === null) {
                return $this->error(401, 'UNAUTHORIZED', 'Invalid refresh token');
            }
            return $this->json(200, $issued);
        }
        if ($path === '/auth/logout') {
            return new Response(204);
        }
        $token = str_replace('Bearer ', '', $req->getHeaderLine('Authorization'));
        if ($presented !== null) {
            [$this->requestRole, $this->requestEmail] = $this->keyOwners[hash('sha256', $presented)] ?? ['reseller_admin', 'api-key-owner@example.com'];
        } elseif (!isset($this->access[$token])) {
            return $this->done($rec, $this->error(401, 'UNAUTHORIZED', 'The access token is not valid'));
        } else {
            [$this->requestRole, $this->requestEmail] = $this->access[$token];
        }
        $failAfter = false;
        if ($failure !== null && $failure['network'] === null && $failure['after'] && (int) $failure['status'] !== 429) {
            $failAfter = true; // processed first, then the gateway fails (afterProcessing)
        } elseif ($failure !== null) {
            return $this->failureResponse($failure, $req, $rec); // before the platform acts
        }
        if ($method !== 'GET' && $this->fail !== null) {
            [$left, $status] = $this->fail;
            if ($left === 0) {
                $this->fail = null;
                return $this->done($rec, $this->error($status, 'FAKE_FAILURE', 'Failed on purpose by FakeApi::failWrite'));
            }
            $this->fail = [$left - 1, $status];
        }
        foreach ($this->routes as [$m, $rx, $fn]) {
            if ($m === $method && preg_match($rx, $full, $mm)) {
                try {
                    $out = $fn($req, $body, $query, ...array_slice($mm, 1));
                } catch (\OutOfBoundsException) {
                    return $this->done($rec, $this->error(404, 'NOT_FOUND', 'Not found'));
                }
                if ($failAfter) {
                    return $this->failureResponse($failure, $req, $rec);
                }
                if ($out instanceof Response) {
                    return $this->done($rec, $out);
                }
                [$status, $payload] = $out;
                return $this->done($rec, $payload !== null ? $this->json($status, $payload) : new Response($status));
            }
        }
        return $this->done($rec, $this->error(501, 'NOT_IMPLEMENTED', ($opId ?? $path) . ' is published but this fake does not serve it yet'));
    }

    private function done(?FakeRequest $rec, Response $res): Response
    {
        if ($rec !== null) {
            $rec->answer = $res->getStatusCode();
        }
        return $res;
    }

    /** @return array<string,string> */
    private static function parseQuery(string $qs): array
    {
        $out = [];
        foreach ($qs === '' ? [] : explode('&', $qs) as $pair) {
            [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
            $out[urldecode($k)] = urldecode($v);
        }
        return $out;
    }

    private function operation(string $method, string $path): ?string
    {
        foreach ($this->ops as [, , $m, $rx, $opId]) {
            if ($m === $method && preg_match($rx, $path)) {
                return $opId;
            }
        }
        return null;
    }

    /** @param array<string,string> $query */
    private function checkStrict(?string $opId, string $method, string $path, array $query, mixed $body): ?Response
    {
        if ($opId === null) {
            return $this->error(404, 'NOT_FOUND', "$method $path is not in the published API");
        }
        $op = SpecTables::OPERATIONS[$opId];
        $unknown = array_values(array_diff(array_keys($query), array_keys($op['query'])));
        if ($unknown !== []) {
            sort($unknown);
            return $this->error(400, 'VALIDATION_ERROR', 'Unknown query parameter(s): ' . implode(', ', $unknown));
        }
        foreach ($query as $name => $value) {
            $problem = self::queryProblem($op['query'][$name], $value);
            if ($problem !== null) {
                return $this->error(400, 'VALIDATION_ERROR', "$name: $problem");
            }
        }
        foreach ($op['query'] as $name => $def) {
            if (!empty($def['required']) && !isset($query[$name])) {
                return $this->error(400, 'VALIDATION_ERROR', "Missing query parameter: $name");
            }
        }
        if (!empty($op['hasBody'])) {
            $rules = BodyRules::OPERATIONS[$opId] ?? ['required' => [], 'fields' => []];
            if ($body === null) {
                if ($rules['required'] !== []) {
                    return $this->error(422, 'VALIDATION_ERROR', 'A request body is required');
                }
            } else {
                if (!is_array($body) || ($body !== [] && array_is_list($body))) {
                    return $this->error(422, 'VALIDATION_ERROR', 'The body must be a JSON object');
                }
                $missing = array_values(array_filter($rules['required'], static fn ($k) => !array_key_exists($k, $body)));
                if ($missing !== []) {
                    return $this->error(422, 'VALIDATION_ERROR', 'Missing required field(s): ' . implode(', ', $missing));
                }
                if ($op['body'] !== null) {
                    $extra = array_values(array_diff(array_keys($body), $op['body']));
                    if ($extra !== []) {
                        sort($extra);
                        return $this->error(422, 'VALIDATION_ERROR', 'Unknown field(s): ' . implode(', ', $extra));
                    }
                }
                foreach ($body as $name => $value) {
                    $field = $rules['fields'][$name] ?? [];
                    $problem = self::valueProblem($field, $value, true);
                    if ($problem !== null) {
                        return $this->error(422, 'VALIDATION_ERROR', "$name: $problem");
                    }
                }
            }
        }
        return null;
    }

    private static function formatProblem(?string $fmt, string $value): ?string
    {
        // a canonical hyphenated UUID, all lower case or all upper case (mixed case is refused)
        if ($fmt === 'uuid' && preg_match('/\A(?:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12})\z/', $value) !== 1) {
            return 'not a UUID';
        }
        if ($fmt === 'date-time' && Dates::parseTimestamp($value) === null) {
            return 'not an RFC 3339 date-time with a time zone';
        }
        if ($fmt === 'date' && Dates::parseDate($value) === null) {
            return 'not a date (YYYY-MM-DD)';
        }
        return null;
    }

    /**
     * Type, enum and format of one JSON value (and of each item of a list, one level down).
     *
     * @param array<string,mixed> $schema
     */
    private static function valueProblem(array $schema, mixed $value, bool $items = false): ?string
    {
        if ($schema === []) {
            return null;
        }
        $types = (array) ($schema['type'] ?? []);
        if ($value === null) {
            return ($types === [] || in_array('null', $types, true)) ? null : 'must not be null';
        }
        if ($types !== []) {
            $ok = false;
            foreach ($types as $t) {
                $ok = $ok || match ($t) {
                    'string' => is_string($value),
                    'integer' => is_int($value),
                    'number' => is_int($value) || is_float($value),
                    'boolean' => is_bool($value),
                    'array' => is_array($value) && ($value === [] || array_is_list($value)),
                    'object' => is_array($value) && ($value === [] || !array_is_list($value)),
                    default => false,
                };
            }
            if (!$ok) {
                return 'must be ' . implode(' or ', array_filter($types, static fn ($t) => $t !== 'null'));
            }
        }
        if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
            return 'must be one of ' . implode(', ', $schema['enum']);
        }
        if (is_string($value)) {
            $p = self::formatProblem($schema['format'] ?? null, $value);
            if ($p !== null) {
                return $p;
            }
        }
        if ($items && is_array($value) && isset($schema['items'])) {
            foreach ($value as $v) {
                $p = self::valueProblem($schema['items'], $v);
                if ($p !== null) {
                    return 'an item: ' . $p;
                }
            }
        }
        return null;
    }

    /** A query value as sent (text) against its published parameter. @param array<string,mixed> $q */
    private static function queryProblem(array $q, string $raw): ?string
    {
        $t = $q['type'] ?? 'string';
        $values = $t === 'array' ? explode(',', $raw) : [$raw];
        foreach ($values as $v) {
            if ($t === 'integer') {
                if (preg_match('/\A-?(0|[1-9][0-9]*)\z/', $v) !== 1) {
                    return 'must be a whole number';
                }
                if ((isset($q['minimum']) && (int) $v < $q['minimum']) || (isset($q['maximum']) && (int) $v > $q['maximum'])) {
                    return sprintf('must be from %s to %s', $q['minimum'] ?? '-', $q['maximum'] ?? '-');
                }
                continue;
            }
            if ($t === 'boolean' && !in_array($v, ['true', 'false'], true)) {
                return 'must be "true" or "false"';
            }
            if (isset($q['enum']) && $t !== 'array' && !in_array($v, $q['enum'], true)) {
                return 'must be one of ' . implode(', ', $q['enum']);
            }
            $p = self::formatProblem($t === 'array' ? ($q['itemFormat'] ?? null) : ($q['format'] ?? null), $v);
            if ($p !== null) {
                return $p;
            }
        }
        return null;
    }

    // ================================================================== auth and failures

    /** @return array<string,mixed> */
    private function issue(string $role, string $email): array
    {
        $this->tokenN++;
        $access = 'fake-access-' . $this->tokenN;
        $refresh = 'fake-refresh-' . $this->tokenN;
        $this->access[$access] = [$role, $email];
        $this->refresh[$refresh] = [$role, $email];
        return ['access_token' => $access, 'refresh_token' => $refresh, 'token_type' => 'Bearer', 'expires_in' => 899,
            'user' => ['id' => Client::uuid4(), 'role' => $role]];
    }

    private function endSessions(string $email): void
    {
        foreach ([&$this->access, &$this->refresh] as &$table) {
            foreach ($table as $tok => [, $e]) {
                if ($e === $email) {
                    unset($table[$tok]);
                }
            }
        }
    }

    /** Use a refresh token once. A second use ends every session of its login. @return array{0:string,1:string}|null */
    private function useRefresh(mixed $token): ?array
    {
        if (!is_string($token)) {
            return null;
        }
        if (isset($this->refresh[$token])) {
            $owner = $this->refresh[$token];
            unset($this->refresh[$token]);
            $this->usedRefresh[$token] = $owner[1];
            return $owner;
        }
        if (isset($this->usedRefresh[$token])) {
            $this->endSessions($this->usedRefresh[$token]);
        }
        return null;
    }

    /** @return array<string,mixed>|null */
    private function takeFailure(string $method, string $path): ?array
    {
        foreach ($this->nextFailures as $i => $f) {
            if (($f['method'] === null || $f['method'] === $method) && ($f['path'] === null || preg_match($f['path'], $path))) {
                array_splice($this->nextFailures, $i, 1);
                return $f;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $f */
    private function failureResponse(array $f, RequestInterface $req, ?FakeRequest $rec): Response
    {
        $net = $f['network'] ?? null;
        if ($net !== null && $rec !== null) {
            $rec->answer = 'network:' . $net;
        }
        switch ($net) {
            case 'connect':
                throw new ConnectException('cURL error 7: connection refused (FakeApi)', $req, null, ['errno' => 7, 'connect_time' => 0.0, 'pretransfer_time' => 0.0, 'request_size' => 0]);
            case 'read_timeout':
                throw new ConnectException('cURL error 28: operation timed out (FakeApi::failNext)', $req, null, ['errno' => 28, 'connect_time' => 0.01, 'pretransfer_time' => 0.02, 'request_size' => 90]);
            case 'reused_timeout':
                throw new ConnectException('cURL error 28: operation timed out on a reused connection (FakeApi::failNext)', $req, null, ['errno' => 28, 'connect_time' => 0.0, 'pretransfer_time' => 4.0E-5, 'request_size' => 90]);
            case 'write_timeout':
                throw new ConnectException('cURL error 28: operation timed out while sending (FakeApi::failNext)', $req, null, ['errno' => 28, 'connect_time' => 0.01, 'pretransfer_time' => 0.02, 'request_size' => 40]);
            case 'undecodable':
                throw new RequestException('cURL error 61: unrecognized content encoding (FakeApi::failNext)', $req, null, null, ['errno' => 61, 'request_size' => 90, 'pretransfer_time' => 0.02]);
        }
        $signIn = $f['sign_in'] ?? null;
        if ($signIn === 'mfa_required') {
            return $this->done($rec, $this->json(200, ['status' => 'mfa_required']));
        }
        if ($signIn === 'password_expired') {
            return $this->done($rec, $this->json(200, $this->issue($this->role, 'expired@example.com') + ['password_expired' => true]));
        }
        if ($signIn === 'invalid_credentials') {
            return $this->done($rec, $this->error(401, 'UNAUTHORIZED', 'Invalid email or password'));
        }
        $headers = $f['retry_after'] !== null ? ['Retry-After' => (string) $f['retry_after']] : [];
        return $this->done($rec, $this->json((int) $f['status'], ['error' => ['code' => 'FAKE_FAILURE', 'message' => 'Failed on purpose by FakeApi::failNext', 'request_id' => 'req-fake']], $headers));
    }

    // ================================================================== response helpers

    private function error(int $status, string $code, string $message): Response
    {
        return $this->json($status, ['error' => ['code' => $code, 'message' => $message, 'request_id' => 'req-fake']]);
    }

    /** @param array<string,string> $headers */
    private function json(int $status, mixed $body, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    private function tick(): string
    {
        $this->clock++;
        return sprintf('2026-11-01T00:00:%02dZ', $this->clock);
    }

    private function route(string $method, string $pattern, \Closure $fn): void
    {
        $this->routes[] = [$method, '#^/api/v1' . $pattern . '$#', $fn];
    }

    /** @return array<string,mixed> */
    private static function res(string $type, array $attrs): array
    {
        return ['data' => ['type' => $type, 'attributes' => $attrs]];
    }

    /** @param list<array<string,mixed>> $rows @return array<string,mixed> */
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

    /** @param array<string,string> $q @return array{0:int,1:mixed} */
    private function paged(array $q, array $rows, string $key, array $summary): array
    {
        $limit = (int) (($q['limit'] ?? '') ?: 50);
        $start = (int) (($q['cursor'] ?? '') ?: 0);
        $chunk = array_slice($rows, $start, $limit);
        $more = $start + $limit < count($rows);
        return [200, ['data' => [$key => $chunk, 'summary' => $summary],
            'meta' => ['has_more' => $more, 'next_cursor' => $more ? (string) ($start + $limit) : null, 'limit' => $limit]]];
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

    private function addProduct(string $uid, string $lid, string $key): void
    {
        $have = $this->users[$uid]['_products'][$lid] ?? [];
        if (!in_array($key, $have, true)) {
            $have[] = $key;
        }
        $this->users[$uid]['_products'][$lid] = $have;
    }

    private function setMember(string $groupId, string $uid, bool $in): void
    {
        $members = array_values(array_diff($this->groups[$groupId]['members'], [$uid]));
        if ($in) {
            $members[] = $uid;
        }
        $this->groups[$groupId]['members'] = $members;
    }

    // ================================================================== routes

    private function register(): void
    {
        $api = $this;
        $conflict = static fn (string $msg) => [409, ['error' => ['code' => 'CONFLICT', 'message' => $msg]]];
        $notFound = static fn () => throw new \OutOfBoundsException('not found');
        $isAdmin = static fn () => $api->requestRole !== 'frontline_user';

        $this->route('GET', '/me', function () use ($api) {
            $role = $api->requestRole;
            $viewer = $api->viewer();
            if ($viewer !== null) {
                $products = [];
                foreach ($viewer['_products'] as $p) {
                    $products = array_merge($products, $p);
                }
                $products = array_values(array_unique($products));
                sort($products);
                return [200, ['data' => ['id' => $viewer['id'], 'role' => $role, 'email' => $viewer['email'], 'first_name' => $viewer['first_name'] ?? null,
                    'last_name' => $viewer['last_name'] ?? null, 'company_id' => $viewer['company_id'], 'location_ids' => $viewer['_locations'],
                    'enabled_products' => $products, 'user_type' => 'company_user']]];
            }
            return [200, ['data' => $api->meExtra + ['id' => Client::uuid4(), 'role' => $role, 'reseller_id' => $role !== 'frontline_user' ? self::RESELLER : null,
                'user_type' => $role !== 'frontline_user' ? 'reseller_user' : 'company_user', 'unexpected_field' => 'redacted']]];
        });
        $this->route('GET', '/connector-types', fn () => [200, ['data' => self::CONNECTOR_TYPES]]);
        $this->route('GET', '/verticals', fn () => [200, ['data' => [['id' => self::VERTICAL, 'key' => 'service-providers', 'name' => 'Service providers']]]]);

        // companies
        $this->route('GET', '/resellers/([^/]+)/companies', function ($req, $body, $q) use ($api) {
            $s = strtolower($q['search'] ?? '');
            $rows = array_values(array_filter($api->companies, static fn ($c) => str_starts_with(strtolower($c['company_name']), $s)));
            return [200, ['data' => array_map(static fn ($c) => ['type' => 'company', 'attributes' => $c], $rows), 'has_more' => false,
                'next_cursor' => null, 'total_count' => count($rows)]];
        });
        $this->route('POST', '/resellers/([^/]+)/companies', function ($req, $body, $q, $rid) use ($api) {
            $cid = Client::uuid4();
            $c = $body + ['id' => $cid, 'reseller_id' => $rid, 'is_active' => true, 'mfa_enforced' => true];
            $api->companies[$cid] = $c;
            return [201, ['data' => ['type' => 'company', 'attributes' => $c], 'invited_user' => ['id' => Client::uuid4(), 'email' => $body['primary_admin_contact_email']]]];
        });
        $this->route('GET', '/companies/([^/]+)', fn ($req, $body, $q, $cid) => isset($api->companies[$cid]) ? [200, self::res('company', $api->companies[$cid])] : [404, ['error' => []]]);
        $this->route('PATCH', '/companies/([^/]+)', function ($req, $body, $q, $cid) use ($api, $notFound) {
            isset($api->companies[$cid]) || $notFound();
            $api->companies[$cid] = $body + $api->companies[$cid];
            return [200, self::res('company', $api->companies[$cid])];
        });
        $this->route('POST', '/companies/([^/]+)/deactivate', function ($req, $body, $q, $cid) use ($api, $conflict, $notFound) {
            isset($api->companies[$cid]) || $notFound();
            if (!$api->companies[$cid]['is_active']) {
                return $conflict('Company is already inactive');
            }
            $api->companies[$cid]['is_active'] = false;
            $api->revokeKeys('company_deactivated', static fn (array $u): bool => $u['company_id'] === $cid);
            return [200, self::res('company', $api->companies[$cid])];
        });
        $this->route('POST', '/companies/([^/]+)/reactivate', function ($req, $body, $q, $cid) use ($api, $notFound) {
            isset($api->companies[$cid]) || $notFound();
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
            $s = strtolower($q['search'] ?? '');
            $rows = array_values(array_filter($api->locations, static fn ($x) => $x['company_id'] === $cid && str_contains(strtolower($x['location_name']), $s)));
            return [200, self::page($rows, 'location')];
        });
        $this->route('POST', '/companies/([^/]+)/locations', function ($req, $body, $q, $cid) use ($api) {
            $lid = Client::uuid4();
            $api->locations[$lid] = $body + ['id' => $lid, 'company_id' => $cid, 'is_active' => true, 'created_at' => $api->tick()];
            return [201, self::res('location', $api->locations[$lid])];
        });
        $this->route('GET', '/companies/([^/]+)/locations/([^/]+)', function ($req, $body, $q, $cid, $lid) use ($api, $notFound) {
            isset($api->locations[$lid]) || $notFound();
            return [200, self::res('location', $api->locations[$lid])];
        });
        $this->route('PATCH', '/companies/([^/]+)/locations/([^/]+)', function ($req, $body, $q, $cid, $lid) use ($api, $notFound) {
            isset($api->locations[$lid]) || $notFound();
            $api->locations[$lid] = $body + $api->locations[$lid];
            return [200, self::res('location', $api->locations[$lid])];
        });
        $this->route('POST', '/companies/([^/]+)/locations/([^/]+)/reactivate', function ($req, $body, $q, $cid, $lid) use ($api, $notFound) {
            isset($api->locations[$lid]) || $notFound();
            $api->locations[$lid]['is_active'] = true;
            return [200, self::res('location', $api->locations[$lid])];
        });
        $this->route('POST', '/companies/([^/]+)/locations/([^/]+)/deactivate', function ($req, $body, $q, $cid, $lid) use ($api, $notFound) {
            isset($api->locations[$lid]) || $notFound();
            $api->locations[$lid]['is_active'] = false;
            return [200, self::res('location', $api->locations[$lid])];
        });

        // groups
        $this->route('GET', '/locations/([^/]+)/user-groups', function ($req, $body, $q, $lid) use ($api) {
            $s = strtolower($q['search'] ?? '');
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
            $gid = Client::uuid4();
            $api->groups[$gid] = ['id' => $gid, 'location_id' => $lid, 'group_name' => $body['group_name'], 'members' => []];
            return [201, self::res('user_group', $api->groups[$gid])];
        });
        $this->route('GET', '/locations/([^/]+)/user-groups/([^/]+)', function ($req, $body, $q, $lid, $gid) use ($api, $notFound) {
            isset($api->groups[$gid]) || $notFound();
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
                if ($g['location_id'] === $lid) {
                    $api->setMember($gid, $uid, in_array($gid, $body['group_ids'], true));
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
            $rid = Client::uuid4();
            $r = $body + ['id' => $rid, 'location_id' => $lid];
            $r['groups'] = array_map(static fn ($g) => ['id' => $g], $body['group_ids'] ?? []);
            unset($r['group_ids']);
            $api->rules[$rid] = $r;
            return [201, self::res('first_alert_rule', $r)];
        });
        $this->route('GET', '/locations/([^/]+)/first-alert/rules/([^/]+)', function ($req, $body, $q, $lid, $rid) use ($api, $notFound) {
            isset($api->rules[$rid]) || $notFound();
            return [200, self::res('first_alert_rule', $api->rules[$rid])];
        });
        $this->route('PATCH', '/locations/([^/]+)/first-alert/rules/([^/]+)', function ($req, $body, $q, $lid, $rid) use ($api, $notFound) {
            isset($api->rules[$rid]) || $notFound();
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
            $cid = Client::uuid4();
            $api->secretsSent[] = $body['config'];
            $public = array_filter($body['config'], static fn ($k) => !self::isSecret((string) $k), ARRAY_FILTER_USE_KEY);
            $api->connectors[$cid] = ['id' => $cid, 'location_id' => $lid, 'name' => $body['name'], 'type' => $body['type'], 'status' => 'connecting',
                '_polls' => 0, '_outcome' => $api->connectorOutcome, 'config' => $public + ['unexpected_field' => 'redacted']];
            return [202, ['data' => $api->connectors[$cid]]];
        });
        $this->route('GET', '/locations/([^/]+)/connectors/([^/]+)', function ($req, $body, $q, $lid, $cid) use ($api, $notFound) {
            isset($api->connectors[$cid]) || $notFound();
            $c = &$api->connectors[$cid];
            $c['_polls']++;
            $outcome = $c['_outcome'] ?? $api->connectorOutcome; // fixed when the connection attempt began
            if ($c['status'] === 'connecting' && $c['_polls'] >= 2 && !in_array($outcome, ['stuck', 'connecting'], true)) {
                $c['status'] = $outcome;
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
        $this->route('PATCH', '/locations/([^/]+)/connectors/([^/]+)', function ($req, $body, $q, $lid, $cid) use ($api, $notFound) {
            isset($api->connectors[$cid]) || $notFound();
            $c = &$api->connectors[$cid];
            if (isset($body['name'])) {
                $c['name'] = $body['name'];
            }
            if (isset($body['config'])) {
                $api->secretsSent[] = $body['config'];
                $c['_key'] = $body['config']['api_key'] ?? null;
                foreach ($body['config'] as $k => $v) {
                    if (!self::isSecret((string) $k)) {
                        $c['config'][$k] = $v;
                    }
                }
            }
            return [200, ['data' => $c]];
        });
        $this->route('POST', '/locations/([^/]+)/connectors/([^/]+)/deactivate', function ($req, $body, $q, $lid, $cid) use ($api, $notFound) {
            isset($api->connectors[$cid]) || $notFound();
            $api->connectors[$cid]['status'] = 'deactivating';
            return [202, ['data' => $api->connectors[$cid]]];
        });
        $this->route('POST', '/locations/([^/]+)/connectors/([^/]+)/reactivate', function ($req, $body, $q, $lid, $cid) use ($api, $notFound) {
            isset($api->connectors[$cid]) || $notFound();
            $api->connectors[$cid]['status'] = 'connecting';
            $api->connectors[$cid]['_polls'] = 0;
            $api->connectors[$cid]['_outcome'] = $api->connectorOutcome; // a new attempt
            return [202, ['data' => $api->connectors[$cid]]];
        });

        // Insights Hub
        $this->route('GET', '/locations/([^/]+)/insights-hub/setup', fn ($req, $body, $q, $lid) => [200, ['data' => ['type' => 'insights_hub_setup',
            'attributes' => $api->ihSetup[$lid] ?? ['connector_mappings' => [], 'group_access' => []]]]]);
        $this->route('POST', '/locations/([^/]+)/insights-hub/setup', function ($req, $body, $q, $lid) use ($api) {
            $api->ihSetup[$lid] = ['connector_mappings' => $body['connector_mappings'], 'group_access' => $body['group_access']];
            return [201, ['data' => ['type' => 'insights_hub_setup', 'attributes' => $api->ihSetup[$lid]]]];
        });
        $this->route('PATCH', '/locations/([^/]+)/insights-hub/setup', function ($req, $body, $q, $lid) use ($api) {
            $api->ihSetup[$lid] = $body + ($api->ihSetup[$lid] ?? ['connector_mappings' => [], 'group_access' => []]);
            return [200, ['data' => ['type' => 'insights_hub_setup', 'attributes' => $api->ihSetup[$lid]]]];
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
                'connector_mappings' => array_map(static fn ($m) => $m + ['id' => Client::uuid4()], $body['connector_mappings'])];
            return $fa($lid);
        });

        // users
        $this->route('GET', '/companies/([^/]+)/users', function ($req, $body, $q, $cid) use ($api) {
            $s = strtolower($q['search'] ?? '');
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
                return [400, ['error' => ['code' => 'VALIDATION_ERROR', 'message' => 'Idempotency-Key header is required']]];
            }
            foreach ($api->users as $u) {
                if (strtolower($u['email']) === strtolower($body['email'])) {
                    return $conflict('A user with this email already exists');
                }
            }
            $uid = Client::uuid4();
            $api->users[$uid] = ['id' => $uid, 'company_id' => $cid, 'email' => $body['email'], 'role' => $body['role'], 'status' => 'invited',
                'first_name' => $body['first_name'] ?? null, 'last_name' => $body['last_name'] ?? null,
                '_locations' => array_values($body['location_ids'] ?? []), '_products' => [], 'invited_at' => null];
            if (!empty($body['send_invitation'])) {
                $api->invitations[] = $uid;
                $api->users[$uid]['invited_at'] = $api->tick();
            }
            return [201, ['data' => ['type' => 'company_user', 'attributes' => $api->userAttrs($api->users[$uid])],
                'meta' => ['invitation_link' => 'https://app.example.com/accept?token=SECRET']]];
        });
        $getUser = function (string $uid) use ($api, $notFound) {
            isset($api->users[$uid]) || $notFound();
            return [200, ['data' => ['type' => 'company_user', 'attributes' => $api->userAttrs($api->users[$uid])]]];
        };
        $this->route('GET', '/companies/([^/]+)/users/([^/]+)', fn ($req, $body, $q, $cid, $uid) => $getUser($uid));
        $this->route('PATCH', '/companies/([^/]+)/users/([^/]+)', function ($req, $body, $q, $cid, $uid) use ($api, $getUser, $notFound) {
            isset($api->users[$uid]) || $notFound();
            if (isset($body['location_ids'])) {
                $api->users[$uid]['_locations'] = array_values($body['location_ids']);
            }
            if (isset($body['department'])) {
                $api->users[$uid]['department'] = $body['department'];
            }
            return $getUser($uid);
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/deactivate', function ($req, $body, $q, $cid, $uid) use ($api, $conflict, $getUser, $notFound) {
            isset($api->users[$uid]) || $notFound();
            if ($api->users[$uid]['status'] === 'deactivated') {
                return $conflict('User is already deactivated');
            }
            $api->users[$uid]['status'] = 'deactivated';
            $api->revokeKeys('owner_deactivated', static fn (array $u): bool => $u['id'] === $uid);
            return $getUser($uid);
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/resend-invitation', function ($req, $body, $q, $cid, $uid) use ($api, $conflict, $notFound) {
            isset($api->users[$uid]) || $notFound();
            if ($api->users[$uid]['status'] !== 'invited') {
                return $conflict('User does not have a pending invitation');
            }
            $api->invitations[] = $uid;
            $api->users[$uid]['invited_at'] = $api->tick();
            return [202, ['data' => ['type' => 'invitation_resend', 'attributes' => ['user_id' => $uid, 'email' => $api->users[$uid]['email']]]]];
        });
        $this->route('POST', '/companies/([^/]+)/users/([^/]+)/reactivate', function ($req, $body, $q, $cid, $uid) use ($api, $getUser, $notFound) {
            isset($api->users[$uid]) || $notFound();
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
                            return [409, ['error' => ['code' => 'CONFLICT', 'message' => "Extension {$clash[0]} is monitored at another location"]]];
                        }
                    }
                }
            }
            $api->mappings[$uid] = $body['mappings'];
            return [200, ['data' => $body['mappings']]];
        });
        $this->route('GET', '/locations/([^/]+)/users', fn ($req, $body, $q, $lid) => [200, self::page(array_map(fn ($u) => $api->locUser($u, $lid), $api->locationUsers($lid)), 'location_user')]);
        $this->route('GET', '/locations/([^/]+)/users/([^/]+)', function ($req, $body, $q, $lid, $uid) use ($api, $notFound) {
            isset($api->users[$uid]) || $notFound();
            return [200, ['data' => ['type' => 'location_user', 'attributes' => $api->locUser($api->users[$uid], $lid)]]];
        });
        $this->route('POST', '/locations/([^/]+)/users/([^/]+)/products/([^/]+)/enable', function ($req, $body, $q, $lid, $uid, $key) use ($api, $notFound) {
            isset($api->users[$uid]) || $notFound();
            $api->addProduct($uid, $lid, $key);
            return [200, ['data' => ['product_key' => $key, 'enabled' => true]]];
        });
        $this->route('POST', '/locations/([^/]+)/users/([^/]+)/products/([^/]+)/disable', function ($req, $body, $q, $lid, $uid, $key) use ($api, $notFound) {
            isset($api->users[$uid]) || $notFound();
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

        // conversation data (a user login; an administrator login gets empty lists, as on the API)
        $this->route('GET', '/locations', function () use ($api) {
            $viewer = $api->viewer();
            if ($viewer !== null) {
                $rows = [];
                foreach ($viewer['_locations'] as $lid) {
                    if (isset($api->locations[$lid])) {
                        $rows[] = ['id' => $lid, 'location_name' => $api->locations[$lid]['location_name']];
                    }
                }
                return [200, self::page($rows, 'location')];
            }
            return [200, self::page($api->visibleLocations, 'location')];
        });
        $this->route('GET', '/calls', function ($req, $body, $q) use ($api, $isAdmin) {
            if ($isAdmin()) {
                return $api->paged($q, [], 'calls', ['total_calls' => 0, 'missed_calls' => 0]);
            }
            $lids = isset($q['location_id']) ? explode(',', $q['location_id']) : null;
            $term = $q['search'] ?? null;
            $rows = array_values(array_filter($api->callRows, static fn ($r) => $api->inScope($r) && (!$lids || in_array($r['location_id'] ?? null, $lids, true))
                && (!$term || str_contains(($r['caller_number'] ?? '') . ($r['summary'] ?? ''), $term))));
            return $api->paged($q, $rows, 'calls', ['total_calls' => count($rows), 'missed_calls' => 0]);
        });
        $this->route('GET', '/calls/([^/]+)', fn ($req, $body, $q, $cid) => isset($api->callDetails[$cid]) && $api->inScope($api->callDetails[$cid]) ? [200, ['data' => $api->callDetails[$cid]]]
            : [404, ['error' => ['code' => 'NOT_FOUND', 'message' => 'not found']]]);
        $this->route('GET', '/calls/([^/]+)/transcript', fn () => [200, ['data' => ['transcript' => [['time' => 0.0, 'speaker' => 'Speaker 1', 'name' => 'Sam', 'text' => 'Hello']]]]]);
        $this->route('GET', '/alerts', function ($req, $body, $q) use ($api, $isAdmin) {
            if ($isAdmin()) {
                return $api->paged($q, [], 'alerts', ['total' => 0]);
            }
            // as published: caller or callee name or number, summary text, or an exact lowercase alert id
            $term = strtolower($q['search'] ?? '');
            $rows = [];
            foreach ($api->alertRows as $a) {
                if (!$api->alertInScope($a)) {
                    continue;
                }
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
        $this->route('GET', '/tasks', function ($req, $body, $q) use ($api, $isAdmin) {
            if ($isAdmin()) {
                return [200, ['data' => [], 'meta' => ['has_more' => false, 'next_cursor' => null]]];
            }
            $open = ($q['status'] ?? null) === 'open';
            $rows = array_values(array_filter($api->taskRows, static fn ($t) => (!$open || in_array($t['status'], ['pending', 'in_progress', 'overdue'], true))
                && $api->inScope($api->callDetails[$t['call_id'] ?? ''] ?? ['location_id' => $t['location_id'] ?? null])));
            return [200, ['data' => $rows, 'meta' => ['has_more' => false, 'next_cursor' => null]]];
        });
        $this->route('GET', '/insights/dashboard', function () use ($api) {
            $viewer = $api->viewer();
            if ($viewer !== null) {
                $has = false;
                foreach ($viewer['_products'] as $p) {
                    $has = $has || in_array('insights-hub', $p, true);
                }
                if (!$has) {
                    return [403, ['error' => ['code' => 'FORBIDDEN', 'message' => 'Insights Hub access is needed']]];
                }
            }
            return [200, ['data' => $api->insights]];
        });
    }

    /** The seeded person this request signed in as (`client(asUser:)`), or null for a generic login. @return array<string,mixed>|null */
    private function viewer(): ?array
    {
        if ($this->requestRole !== 'frontline_user' || $this->requestEmail === null) {
            return null;
        }
        foreach ($this->users as $u) {
            if ($u['email'] === $this->requestEmail) {
                return $u;
            }
        }
        return null;
    }

    /** Locations where the person is in an alert group (a manager of that team). @return list<string> */
    private function alertLocations(array $viewer): array
    {
        $out = [];
        foreach ($this->groups as $g) {
            if (in_array($g['group_name'], ['Customer Threats', 'Upset Customers', 'Low Sentiment Calls'], true) && in_array($viewer['id'], $g['members'] ?? [], true)) {
                $out[] = $g['location_id'];
            }
        }
        return $out;
    }

    /** What the platform shows a person: a manager their teams' calls, a Base User their own lines' calls. @param array<string,mixed> $row */
    private function inScope(array $row): bool
    {
        $viewer = $this->viewer();
        if ($viewer === null) {
            return true;
        }
        if (in_array($row['location_id'] ?? null, $this->alertLocations($viewer), true)) {
            return true;
        }
        $lines = [];
        foreach ($this->mappings[$viewer['id']] ?? [] as $m) {
            $lines = array_merge($lines, $m['monitored_numbers']);
        }
        return (in_array($row['callee_number'] ?? null, $lines, true) || in_array($row['caller_number'] ?? null, $lines, true))
            && in_array($row['location_id'] ?? null, $viewer['_locations'], true);
    }

    /** @param array<string,mixed> $alert */
    private function alertInScope(array $alert): bool
    {
        $viewer = $this->viewer();
        if ($viewer === null) {
            return true;
        }
        $call = $this->callDetails[$alert['call_id'] ?? ''] ?? [];
        return in_array($call['location_id'] ?? null, $this->alertLocations($viewer), true);
    }
}
