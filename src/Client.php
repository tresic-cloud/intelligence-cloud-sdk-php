<?php

declare(strict_types=1);

namespace IntelligenceCloud;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use IntelligenceCloud\Accounts\Accounts;
use IntelligenceCloud\Api\AccountApi;
use IntelligenceCloud\Api\AfterCallSettingsApi;
use IntelligenceCloud\Api\AlertsApi;
use IntelligenceCloud\Api\CallsApi;
use IntelligenceCloud\Api\CompaniesApi;
use IntelligenceCloud\Api\ConnectorsApi;
use IntelligenceCloud\Api\FirstAlertApi;
use IntelligenceCloud\Api\GroupsApi;
use IntelligenceCloud\Api\InsightsApi;
use IntelligenceCloud\Api\InsightsHubApi;
use IntelligenceCloud\Api\LocationsApi;
use IntelligenceCloud\Api\ProductsApi;
use IntelligenceCloud\Api\ResellersApi;
use IntelligenceCloud\Api\SsoApi;
use IntelligenceCloud\Api\TasksApi;
use IntelligenceCloud\Api\UsersApi;
use IntelligenceCloud\Api\WebhooksApi;
use IntelligenceCloud\Conversations\Conversations;
use IntelligenceCloud\Intelligence\Intelligence;
use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Auth\Tokens;
use IntelligenceCloud\Auth\TokenStore;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\ApiKeyNotAllowedError;
use IntelligenceCloud\Exception\AuthError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\MfaRequiredError;
use IntelligenceCloud\Exception\NetworkError;
use IntelligenceCloud\Exception\NotFoundError;
use IntelligenceCloud\Exception\PasswordExpiredError;
use IntelligenceCloud\Exception\RateLimitError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Internal\ApiKey;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Internal\Projector;
use IntelligenceCloud\Internal\Query;
use IntelligenceCloud\Internal\SpecTables;
use Psr\Http\Message\ResponseInterface;

/**
 * Intelligence Cloud partner API client. One client per credential.
 *
 *     $ic = new Client(apiKey: getenv('IC_API_KEY'));
 *     $ic = new Client();                     // the same: reads IC_API_KEY
 *     $me = $ic->intelligence->whoami();
 *
 * **API key (recommended).** The key goes on every request as `Authorization: Bearer <key>`. There is
 * no sign-in, no token and no renewal; a 401 with a key is final (AuthError, code API_KEY_INVALID:
 * the key is expired, revoked or its user is deactivated). A request that is not available with a key
 * throws ApiKeyNotAllowedError. The key acts as the user it belongs to, with that user's permissions.
 *
 * **Email and password (deprecated).** Signing in with an email and password still works and will
 * be retired on 31 March 2027. Everything below about sign-in, tokens and renewal applies to it only.
 *
 * Operations are grouped by reference section: $ic->companies, $ic->locations, $ic->users, …
 * $ic->intelligence holds the conversation-intelligence helpers, $ic->accounts creates and
 * maintains customers (administrator login) and $ic->conversations is what a signed-in person does
 * with their own calls, tasks and alerts (user login).
 *
 * - Signs in on the first call and keeps the tokens in the token store (memory by default).
 * - Renews the access token before it expires and once after a 401. Refresh tokens are single
 *   use: the spent one is never sent again, and the new one is stored before it is used.
 * - One retry policy (README "Retries"): a network failure or 5xx on GET, PATCH, PUT, DELETE, user
 *   create and signing-secret create (idempotency key), sign-in and renewal is retried with backoff and jitter, up to
 *   `maxRetries`; 429 waits Retry-After up to 60 seconds, a longer one throws RateLimitError at once.
 * - One API request, with its sign-in or renewal, retries and waits, never runs past `deadline` (120 s).
 * - A refresh token is sent again ONLY after a 429 or a failure where the request never left; any
 *   other outcome means sign in again. A used refresh token ends every session of the login.
 * - A failed transfer throws NetworkError with nothing of the HTTP library's exception attached.
 * - Never follows redirects, and refuses a base URL that is not https (localhost excepted).
 * - Drops every response field that is not in the published schema.
 * - Never calls logout on its own. logout() ends ALL of the user's sessions, web app included.
 */
final class Client
{
    public const VERSION = '0.6.0';
    public const PASSWORD_DEPRECATION = 'Signing in with an email and password is deprecated and will be retired on 31 March 2027. Use an API key: see https://docs.intelligence.cloud/sdk/moving-from-0-3';

    /**
     * Operations the platform never accepts with an API key (sign-in, sign-in codes, and a person's
     * own webhooks on /me/webhooks: a key is not a person). The client refuses them before sending. Setting `mfa_enforced` with updateCompany is refused the same way.
     * Any other 403 API_KEY_NOT_ALLOWED from the platform becomes ApiKeyNotAllowedError.
     */
    private const REFUSED_WITH_KEY = ['login', 'refresh', 'logout', 'getCompaniesMfaSummary', 'listMyWebhooks', 'createMyWebhook'];

    private static bool $passwordWarned = false;
    public const DEFAULT_BASE_URL = 'https://app.intelligence.cloud/api/v1';
    public const DEFAULT_APP_URL = 'https://app.intelligence.cloud';
    public const DEFAULT_DEADLINE = 120.0;

    /** Renew this many seconds before the access token expires. */
    private const RENEW_MARGIN = 60;
    /** Longest Retry-After the client waits on; anything longer is thrown as RateLimitError. */
    public const MAX_RETRY_AFTER = 60;

    private readonly string $baseUrl;
    private readonly TokenStore $tokenStore;
    private readonly ClientInterface $http;
    private readonly \Closure $sleeper;
    private readonly string $userAgent;

    /** Test endpoints: never pass on server error text. */
    private const REDACT_ERRORS = ['testConnector', 'testFirstAlertWebhook', 'testAfterCallWebhook', 'testWebhook', 'saveResellerSmtpSettings', 'testIdentityProvider'];
    /** Number-mapping writes: a 409 is the extension-conflict check; the SDK replaces its text. */
    private const EXTENSION_CONFLICT = ['setUserNumberMappings', 'updateUserAfterCallSettings'];
    /** POSTs that are safe to repeat on a 5xx: each carries an Idempotency-Key, reused on every try. */
    private const RETRY_SAFE_POST = ['createCompanyUser', 'createWebhookSigningSecret'];

    public readonly ResellersApi $resellers;
    public readonly CompaniesApi $companies;
    public readonly SsoApi $sso;
    public readonly ProductsApi $products;
    public readonly LocationsApi $locations;
    public readonly GroupsApi $groups;
    public readonly ConnectorsApi $connectors;
    public readonly FirstAlertApi $firstAlert;
    public readonly InsightsHubApi $insightsHub;
    public readonly UsersApi $users;
    public readonly AfterCallSettingsApi $afterCallSettings;
    public readonly AccountApi $account;
    public readonly CallsApi $calls;
    public readonly AlertsApi $alerts;
    public readonly TasksApi $tasks;
    public readonly InsightsApi $insights;
    public readonly WebhooksApi $webhooks;
    public readonly Intelligence $intelligence;
    public readonly Accounts $accounts;
    public readonly Conversations $conversations;
    /** Show only the last four digits of caller numbers in $ic->conversations. */
    public readonly bool $maskNumbers;
    /** The app address used for page links (https only, no trailing slash). */
    public readonly string $appUrl;
    /** Write requests attempted; account helpers use it to tell a clean stop from a partial one. */
    private int $writes = 0;
    private readonly float $deadline;
    private readonly \Closure $clock;
    private ?float $deadlineAt = null;
    /** @var array<string,mixed> */
    private array $signedInUser = [];
    private readonly ?string $email;
    private readonly ?string $password;
    private readonly ?string $apiKey;

    /**
     * Pass `apiKey`, or `email` and `password` (deprecated), never both. With none of the three the
     * client reads the API key from the IC_API_KEY environment variable.
     */
    public function __construct(
        ?string $email = null,
        #[\SensitiveParameter] ?string $password = null,
        string $baseUrl = self::DEFAULT_BASE_URL,
        ?TokenStore $tokenStore = null,
        private readonly float $timeout = 30.0,
        ?ClientInterface $httpClient = null,
        ?string $userAgent = null,
        ?callable $sleeper = null,
        private readonly int $maxRetries = 3,
        /** Seconds to wait for a connector to settle after create, reactivate or deactivate. */
        private readonly float $connectorTimeout = 600.0,
        /**
         * Seconds to wait, once, when sign-in answers 429 (sign-in is limited to 5 per minute).
         * 0 throws RateLimitError at once, which suits code running inside a web request.
         */
        private readonly float $loginRateLimitWait = 60.0,
        /** Show only the last four digits of caller numbers in `$ic->conversations` (default). false shows them in full. */
        bool $maskNumbers = true,
        /** The app address for page links in `$ic->conversations`: https only. A provider's own portal address goes here. */
        string $appUrl = self::DEFAULT_APP_URL,
        /**
         * Seconds one API request may take in all: its sign-in or renewal, every retry and every wait.
         * When the time left cannot cover the next wait the request stops at once.
         */
        float $deadline = self::DEFAULT_DEADLINE,
        /** Replaces the clock (seconds, monotonic) the deadline reads: for tests. */
        ?callable $clock = null,
        /** An Intelligence Cloud API key (`icl_live_…`). Keep it in a secrets manager, never in code. */
        #[\SensitiveParameter] ?string $apiKey = null,
    ) {
        if ($apiKey === null && $email === null && $password === null) {
            $env = getenv('IC_API_KEY');
            if (!is_string($env) || $env === '') {
                throw new InvalidRequestError('Give apiKey (or set IC_API_KEY), or email and password.');
            }
            $apiKey = $env;
        }
        if ($apiKey !== null && ($email !== null || $password !== null)) {
            throw new InvalidRequestError('Use either apiKey or email and password, not both.');
        }
        if ($apiKey !== null) {
            if ($tokenStore !== null) {
                throw new InvalidRequestError('tokenStore is not used with an API key: there are no tokens to keep.');
            }
            if (!ApiKey::isValid($apiKey)) {
                throw new InvalidRequestError('apiKey: this is not an Intelligence Cloud API key. Check that it was copied whole.');
            }
        } elseif ($email === null || $email === '' || $password === null || $password === '') {
            throw new InvalidRequestError('Give apiKey (or set IC_API_KEY), or email and password.');
        } elseif (!self::$passwordWarned) {
            self::$passwordWarned = true;
            @trigger_error(self::PASSWORD_DEPRECATION, E_USER_DEPRECATED);
        }
        $this->email = $email;
        $this->password = $password;
        $this->apiKey = $apiKey;
        if (!($deadline > 0)) {
            throw new InvalidRequestError('deadline: a number of seconds above 0');
        }
        if (!($timeout > 0)) {
            throw new InvalidRequestError('timeout: a number of seconds above 0');
        }
        $this->deadline = $deadline;
        $this->clock = $clock !== null ? \Closure::fromCallable($clock) : static fn (): float => hrtime(true) / 1e9;
        $this->maskNumbers = $maskNumbers;
        $this->appUrl = self::checkAppUrl($appUrl);
        $this->baseUrl = rtrim($baseUrl, '/');
        self::checkBaseUrl($this->baseUrl);
        $this->tokenStore = $tokenStore ?? new InMemoryTokenStore();
        // A client you pass in must keep certificate verification on. Redirects are never followed.
        $this->http = $httpClient ?? new GuzzleClient(['allow_redirects' => false]);
        $this->sleeper = $sleeper !== null
            ? \Closure::fromCallable($sleeper)
            : static function (float $seconds): void {
                if ($seconds > 0) {
                    usleep((int) round($seconds * 1_000_000));
                }
            };
        $base = 'intelligence-cloud-php/' . self::VERSION;
        $this->userAgent = $userAgent !== null && $userAgent !== '' ? $userAgent . ' ' . $base : $base;

        $this->resellers = new ResellersApi($this);
        $this->companies = new CompaniesApi($this);
        $this->sso = new SsoApi($this);
        $this->products = new ProductsApi($this);
        $this->locations = new LocationsApi($this);
        $this->groups = new GroupsApi($this);
        $this->connectors = new ConnectorsApi($this);
        $this->firstAlert = new FirstAlertApi($this);
        $this->insightsHub = new InsightsHubApi($this);
        $this->users = new UsersApi($this);
        $this->afterCallSettings = new AfterCallSettingsApi($this);
        $this->account = new AccountApi($this);
        $this->calls = new CallsApi($this);
        $this->alerts = new AlertsApi($this);
        $this->tasks = new TasksApi($this);
        $this->insights = new InsightsApi($this);
        $this->webhooks = new WebhooksApi($this);
        $this->intelligence = new Intelligence($this);
        $this->accounts = new Accounts($this);
        $this->conversations = new Conversations($this);
    }

    /** @return array<string,string> */
    public function __debugInfo(): array
    {
        if ($this->apiKey !== null) {
            return ['baseUrl' => $this->baseUrl, 'authMethod' => 'api_key', 'apiKey' => ApiKey::redact($this->apiKey)];
        }
        return ['baseUrl' => $this->baseUrl, 'authMethod' => 'password', 'email' => $this->email, 'password' => '<redacted>'];
    }

    /** How this client authenticates: "api_key" or "password". The key itself is never exposed. */
    public function authMethod(): string
    {
        return $this->apiKey !== null ? 'api_key' : 'password';
    }

    // ------------------------------------------------------------------ public core

    /**
     * Call one documented operation by its operationId and return the projected response body.
     *
     * @param array<string,string> $path   path parameters, e.g. ['companyId' => '…']
     * @param array<string,mixed>  $query  filters (checked against the spec)
     * @param array<string,mixed>|list<mixed>|null $body JSON body (top-level keys checked against the spec)
     * @param array<string,mixed>  $options internal: headers, retryHeaders, rawPick
     * @return array<string,mixed>|null null for 204 responses
     */
    public function call(string $operationId, array $path = [], array $query = [], #[\SensitiveParameter] ?array $body = null, array $options = []): ?array
    {
        $op = SpecTables::OPERATIONS[$operationId] ?? null;
        if ($op === null) {
            throw new InvalidRequestError(sprintf('Unknown operation "%s".', $operationId));
        }
        if ($this->apiKey !== null) {
            $this->refuseWithKey($operationId, $op, $body);
        }
        $path = $this->buildPath($op['path'], $path, $operationId);
        $qs = Query::build($operationId, $op['query'], $query);
        if ($body !== null) {
            $this->checkBody($operationId, $op, $body);
        }
        if ($op['method'] !== 'GET') {
            $this->writes++;
        }
        $retrySafe = in_array($op['method'], ['GET', 'PUT', 'PATCH', 'DELETE'], true) || in_array($operationId, self::RETRY_SAFE_POST, true);
        $options['fresh'] = !$retrySafe; // a write that must not be sent twice never rides a reused connection
        $options['redactErrors'] = in_array($operationId, self::REDACT_ERRORS, true);
        $options['requestedNumbers'] = $body !== null ? self::requestedNumbers($body) : [];
        $options['extensionConflict'] = in_array($operationId, self::EXTENSION_CONFLICT, true) || $options['requestedNumbers'] !== [];
        $headers = $options['headers'] ?? [];
        // The body goes into the closure wrapped: a closure's captured variables show in a trace.
        $secret = new \SensitiveParameterValue($body);
        $res = $this->budget(function () use ($op, $path, $qs, $headers, $operationId, $retrySafe, $options, $secret) {
            return $this->exchange($op['method'], $path, $qs, $secret->getValue(), $headers, $operationId, true, true, $retrySafe, false, $options);
        });
        $status = $res->getStatusCode();
        $decoded = $this->decode($res);
        if ($status >= 300) { // redirects are not followed and count as errors
            throw $this->errorFor($status, $decoded, $res, $operationId, $options);
        }
        if ($status === 204 || $decoded === null) {
            return null;
        }
        if (($options['rawPick'] ?? null) !== null) {
            // Internal: pick named fields out of the raw body; nothing else is returned.
            return ($options['rawPick'])($decoded);
        }
        $projected = Projector::project($decoded, $op['resp']);
        return is_array($projected) ? $projected : null;
    }

    /**
     * Sign out. This ends ALL of this user's sessions, including the web app and any other job
     * using the same integration user. Most integrations never call it; the SDK never calls it
     * for you.
     */
    public function logout(): void
    {
        if ($this->apiKey !== null) {
            // There is no session to end: a key is revoked in the app.
            throw new InvalidRequestError('logout() is for email and password sign-in; a client with an API key needs none.');
        }
        $this->call('logout');
        $this->tokenStore->set(null);
    }

    /**
     * Forget the tokens held by this client without signing out. Other sessions are untouched.
     */
    public function close(): void
    {
        $this->tokenStore->set(null);
    }

    // ------------------------------------------------------------------ paging

    /**
     * One page of a list operation.
     *
     * @internal used by the namespaces
     * @param array<string,string> $path
     * @param array<string,mixed> $filters
     */
    public function page(string $operationId, array $path, array $filters): Page
    {
        return Page::fromResponse($this->call($operationId, $path, $filters) ?? []);
    }

    /**
     * Follow cursors with limit=100 and yield every row (attributes unwrapped).
     *
     * @internal used by the namespaces
     * @param array<string,string> $path
     * @param array<string,mixed> $filters
     * @return \Generator<int, array<string,mixed>>
     */
    public function iterate(string $operationId, array $path, array $filters): \Generator
    {
        if (array_key_exists('cursor', $filters)) {
            throw new InvalidRequestError('Iterators follow cursors themselves: leave "cursor" out.');
        }
        // Check the filters now, so a bad filter fails at the call and not at the first foreach.
        Query::build($operationId, SpecTables::OPERATIONS[$operationId]['query'] ?? [], $filters);
        return $this->paginate($operationId, $path, $filters);
    }

    /** @return \Generator<int, array<string,mixed>> */
    private function paginate(string $operationId, array $path, array $filters): \Generator
    {
        $filters['limit'] ??= 100;
        $seen = [];
        while (true) {
            $page = $this->page($operationId, $path, $filters);
            foreach ($page->items as $item) {
                yield $item;
            }
            $next = $page->nextCursor;
            if (!$page->hasMore || $next === null || isset($seen[$next])) {
                return;
            }
            $seen[$next] = true;
            $filters['cursor'] = $next;
        }
    }

    /**
     * The record inside a response body: `data.attributes` when present, else `data`.
     *
     * @return mixed
     */
    public static function unwrap(mixed $body): mixed
    {
        if (is_array($body) && array_key_exists('data', $body)) {
            $d = $body['data'];
            if (is_array($d) && isset($d['attributes']) && is_array($d['attributes'])) {
                return $d['attributes'];
            }
            return $d;
        }
        return $body;
    }

    // ------------------------------------------------------------------ auth

    private function accessToken(): string
    {
        $t = $this->tokenStore->get();
        if ($t === null) {
            return $this->renew(null)->accessToken;
        }
        if ($t->expiresWithin(self::RENEW_MARGIN)) {
            return $this->renew($t->accessToken)->accessToken;
        }
        return $t->accessToken;
    }

    /**
     * Sign in now and return the signed-in user. The client also signs in by itself on first use.
     *
     * @return array<string,mixed>
     */
    public function login(): array
    {
        if ($this->apiKey !== null) {
            throw new InvalidRequestError('login() is for email and password sign-in; a client with an API key needs none.');
        }
        return $this->budget(fn () => $this->tokenStore->withLock(function (): array {
            $this->signIn();
            return $this->signedInUser;
        }));
    }

    /**
     * Renew under the store lock. If another process already renewed (the stored access token is
     * no longer $stale), use its tokens.
     */
    private function renew(#[\SensitiveParameter] ?string $stale): Tokens
    {
        $stale = new \SensitiveParameterValue($stale); // a captured variable would show in a trace
        return $this->tokenStore->withLock(function () use ($stale): Tokens {
            $stale = $stale->getValue();
            $cur = $this->tokenStore->get();
            if ($cur !== null && $cur->accessToken !== $stale && !$cur->expiresWithin(self::RENEW_MARGIN)) {
                return $cur;
            }
            if ($cur !== null && $cur->refreshToken !== null) {
                $rt = $cur->refreshToken;
                // Mark it spent before sending: a refresh token is never sent twice.
                $this->tokenStore->set($cur->withSpentRefreshToken());
                try {
                    $fresh = $this->refreshWith($rt);
                } catch (RateLimitError $e) {
                    // Refused before it was used: keep it for the next attempt.
                    $this->tokenStore->set($cur);
                    throw $e;
                }
                if ($fresh !== null) {
                    return $fresh;
                }
            }
            return $this->signIn();
        });
    }

    /**
     * Renew with the refresh token. The token is sent again ONLY after a 429 (the server did not use
     * it) or after a failure where the request provably never left this machine. A 5xx, a failure
     * after the request left, or an unreadable answer may have used it: it is never resent, and the
     * caller signs in instead (null). Sending a used refresh token ends every session of the login.
     */
    private function refreshWith(#[\SensitiveParameter] string $refreshToken): ?Tokens
    {
        $attempt = 0;
        while (true) {
            try {
                $res = $this->exchange('POST', '/auth/refresh', [], ['refresh_token' => $refreshToken], [], 'refresh', false, false, true, true, ['fresh' => true], false);
            } catch (NetworkError) {
                return null;
            }
            if ($res->getStatusCode() !== 429) {
                break;
            }
            $wait = $this->backoff($attempt, $res->getHeaderLine('Retry-After'));
            if ($attempt >= $this->maxRetries || $wait === null || !$this->wait($wait)) {
                throw new RateLimitError(429, 'rate_limited', 'Renewal was rate limited.', self::retryAfterSeconds($res), null, 'refresh', true);
            }
            $attempt++;
        }
        if ($res->getStatusCode() !== 200) {
            return null; // spent, expired, revoked or refused: sign in again
        }
        $body = $this->decode($res);
        return is_array($body) && isset($body['access_token']) ? $this->saveTokens($body) : null;
    }

    private function signIn(): Tokens
    {
        $body = ['email' => $this->email, 'password' => $this->password];
        $waited = false;
        while (true) {
            $res = $this->exchange('POST', '/auth/login', [], $body, [], 'login', false, false, true, true, ['fresh' => true], true);
            if ($res->getStatusCode() === 429 && !$waited && $this->loginRateLimitWait > 0) {
                // Wait once, but only when Retry-After fits the configured wait: a longer one fails at
                // once with RateLimitError::$retryAfter instead of blocking first.
                $ra = self::retryAfterSeconds($res);
                if ($ra === null || $ra <= $this->loginRateLimitWait) {
                    $waited = true;
                    if (!$this->wait($ra ?? $this->loginRateLimitWait)) {
                        break; // the deadline cannot cover the wait: RateLimitError below
                    }
                    continue;
                }
            }
            break;
        }
        $status = $res->getStatusCode();
        $decoded = $this->decode($res);
        if ($status === 200 && is_array($decoded) && ($decoded['status'] ?? null) === 'mfa_required') {
            throw new MfaRequiredError();
        }
        if ($status === 200 && is_array($decoded) && !empty($decoded['password_expired'])) {
            throw new PasswordExpiredError();
        }
        if ($status === 200 && is_array($decoded) && isset($decoded['access_token'])) {
            $this->signedInUser = is_array($decoded['user'] ?? null) ? $decoded['user'] : [];
            return $this->saveTokens($decoded);
        }
        throw $this->errorFor($status, $decoded, $res, 'login', []);
    }

    /** @param array<string,mixed> $body */
    private function saveTokens(#[\SensitiveParameter] array $body): Tokens
    {
        $expiresIn = (int) ($body['expires_in'] ?? 900);
        $tokens = new Tokens(
            (string) $body['access_token'],
            isset($body['refresh_token']) ? (string) $body['refresh_token'] : null,
            time() + max(0, $expiresIn),
        );
        // Store the new pair before the new access token is used.
        $this->tokenStore->set($tokens);
        return $tokens;
    }

    // ------------------------------------------------------------------ the deadline

    /** Run $fn with the deadline of one API request, unless one is already running (sign-in inside a request). */
    private function budget(\Closure $fn): mixed
    {
        if ($this->deadlineAt !== null) {
            return $fn();
        }
        $this->deadlineAt = ($this->clock)() + $this->deadline;
        try {
            return $fn();
        } finally {
            $this->deadlineAt = null;
        }
    }

    private function remaining(): float
    {
        return $this->deadlineAt === null ? INF : $this->deadlineAt - ($this->clock)();
    }

    /** Sleep $seconds if the deadline leaves room; otherwise return false without sleeping. */
    private function wait(float $seconds): bool
    {
        if ($seconds > $this->remaining()) {
            return false;
        }
        ($this->sleeper)($seconds);
        return true;
    }

    // ------------------------------------------------------------------ transport

    /**
     * Send with the retry policy (README "Retries"): a network failure or 5xx is retried up to
     * maxRetries with backoff when $idempotent (reads, updates, deletes, user create and
     * signing-secret create with their idempotency key, sign-in, token renewal); renewal retries a network failure only when the
     * request never left ($onlyUnsent) and never a 5xx, so a refresh token is never sent twice. A 429
     * honours Retry-After up to MAX_RETRY_AFTER when $retry429; a longer one is returned at once.
     * Returns the final response; the caller turns a status into an error.
     *
     * @param array<string,string> $query
     * @param array<string,string> $headers
     * @param array<string,mixed> $options
     */
    private function exchange(
        string $method,
        string $path,
        array $query,
        #[\SensitiveParameter] ?array $body,
        array $headers,
        string $operationId,
        bool $auth,
        bool $retry429,
        bool $idempotent,
        bool $onlyUnsent,
        array $options = [],
        bool $retry5xx = true,
    ): ResponseInterface {
        $attempt = 0;
        $renewed = false;
        while (true) {
            $token = $auth ? ($this->apiKey ?? $this->accessToken()) : null;
            $options['attempt'] = $attempt;
            try {
                $res = $this->transfer($method, $path, $query, $body, $headers, $operationId, $token, $options);
            } catch (NetworkError $e) {
                if ($e->kind !== 'decoding' && $idempotent && $attempt < $this->maxRetries && !($onlyUnsent && $e->requestSent)) {
                    if (!$this->wait($this->backoff($attempt, null) ?? 0.0)) {
                        throw new NetworkError('timeout', 'deadline reached', $e->requestSent, $operationId);
                    }
                    $attempt++;
                    continue;
                }
                throw $e;
            }
            $status = $res->getStatusCode();
            if ($auth && $status === 401 && !$renewed && $this->apiKey === null) {
                $renewed = true;
                $this->renew($token);
                continue;
            }
            $retryable = ($status === 429 && $retry429) || ($status >= 500 && $idempotent && $retry5xx);
            if ($retryable && $attempt < $this->maxRetries) {
                $wait = $this->backoff($attempt, $res->getHeaderLine('Retry-After'));
                if ($wait === null || !$this->wait($wait)) {
                    return $res; // Retry-After above the limit, or past the deadline: fail now, never wait first
                }
                $attempt++;
                continue;
            }
            return $res;
        }
    }

    /**
     * One attempt. Throws NetworkError (nothing chained: the HTTP library's exception holds the
     * request, and with it the body and the Authorization header).
     *
     * @param array<string,string> $query
     * @param array<string,string> $headers
     * @param array<string,mixed> $options
     */
    private function transfer(
        string $method,
        string $path,
        array $query,
        #[\SensitiveParameter] ?array $body,
        array $headers,
        string $operationId,
        #[\SensitiveParameter] ?string $token,
        array $options,
    ): ResponseInterface {
        $remaining = $this->remaining();
        if ($remaining < 0.005) {
            // Guzzle turns a timeout under a millisecond into 0 (no timeout): stop here instead of sending
            throw new NetworkError('timeout', 'deadline reached', false, $operationId);
        }
        $seconds = max(0.001, min($this->timeout, $remaining));
        $h = $this->baseHeaders() + $headers;
        if ($token !== null) {
            $h['Authorization'] = 'Bearer ' . $token;
        }
        $req = ['headers' => $h, 'http_errors' => false, 'allow_redirects' => false, 'timeout' => $seconds, 'connect_timeout' => max(0.001, $seconds * 0.2)];
        if ($query !== []) {
            $req['query'] = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        if ($body !== null) {
            try {
                $json = json_encode($body === [] && ($options['emptyObject'] ?? false) ? new \stdClass() : $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (\JsonException) {
                // No previous, no value: the body can hold a connection key.
                throw new InvalidRequestError(sprintf('%s: the request body cannot be encoded as JSON (invalid UTF-8 in a value?).', $operationId));
            }
            // A stream, not a string: a failed request keeps its options in the exception trace.
            $req['body'] = Utils::streamFor($json);
            $req['headers']['Content-Type'] = 'application/json';
        }
        if (isset($options['retryHeaders']) && ($options['attempt'] ?? 0) > 0) {
            $req['headers'] = $options['retryHeaders'] + $req['headers'];
        }
        if ($options['fresh'] ?? false) {
            // libcurl silently resends a request on a new connection when a reused one is reset before
            // the answer: for a request that must not be sent twice, every request opens its own.
            $req['curl'] = [CURLOPT_FRESH_CONNECT => true, CURLOPT_FORBID_REUSE => true];
        }
        $failure = null;
        try {
            return $this->http->request($method, $this->baseUrl . $path, $req);
        } catch (GuzzleException $e) {
            $failure = self::classify($e);
        }
        // Thrown outside the catch block: nothing of the Guzzle exception is kept as a previous error.
        throw new NetworkError($failure[0], $failure[1], $failure[2], $operationId);
    }

    /**
     * What a failed transfer was, from the cURL error number and the transfer figures the handler
     * reports in the handler context. Returns [kind, detail, requestSent].
     *
     * A failure counts as "never left" (requestSent false; the server cannot have acted) ONLY when
     * both `request_size` and `pretransfer_time` are 0 (no request bytes were prepared or written) AND
     * the error is one that happens before a request: 6 (could not resolve, 5 for a proxy), 7 (could
     * not connect), 35, 51, 58, 60 (TLS), or 28 (a timeout, before the connection was made). On a
     * connection that was already open (keep-alive) `connect_time` is 0 even though the request was
     * written, so it is not used; a reused connection that times out shows a request size and a pretransfer
     * time. When the context lacks those two figures (another handler, a test double) the failure may
     * have left. When unsure the answer is "may have left".
     *
     * @return array{0:string,1:string,2:bool}
     */
    private static function classify(\Throwable $e): array
    {
        $ctx = method_exists($e, 'getHandlerContext') ? $e->getHandlerContext() : [];
        $errno = isset($ctx['errno']) && is_int($ctx['errno']) ? $ctx['errno'] : null;
        $name = (new \ReflectionClass($e))->getShortName();
        $detail = $errno !== null ? sprintf('%s, cURL error %d', $name, $errno) : $name;
        $nothingWritten = isset($ctx['request_size'], $ctx['pretransfer_time'])
            && is_numeric($ctx['request_size']) && is_numeric($ctx['pretransfer_time'])
            && (int) $ctx['request_size'] === 0 && (float) $ctx['pretransfer_time'] === 0.0;
        $unsent = $nothingWritten && in_array($errno, [5, 6, 7, 28, 35, 51, 58, 60], true);
        $kind = $errno === 28 ? 'timeout' : (in_array($errno, [23, 61], true) ? 'decoding' : 'transport');
        return [$kind, $detail, !$unsent];
    }

    /** @return array<string,string> */
    private function baseHeaders(): array
    {
        return ['Accept' => 'application/json', 'User-Agent' => $this->userAgent];
    }

    private function decode(ResponseInterface $res): mixed
    {
        $raw = (string) $res->getBody();
        if ($raw === '') {
            return null;
        }
        try {
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /** Retry-After in seconds, or null when absent or not a number of seconds. */
    private static function retryAfterSeconds(ResponseInterface $res): ?float
    {
        $v = $res->getHeaderLine('Retry-After');
        return preg_match('/\A[0-9]{1,9}(\.[0-9]+)?\z/', $v) === 1 ? (float) $v : null;
    }

    /**
     * Seconds to wait before the next try, or null when Retry-After asks for more than
     * MAX_RETRY_AFTER seconds. $attempt counts from 0: about 0.5, 1 and 2 seconds plus up to half again.
     */
    private function backoff(int $attempt, ?string $retryAfter): ?float
    {
        if ($retryAfter !== null && preg_match('/\A[0-9]{1,9}(\.[0-9]+)?\z/', $retryAfter) === 1) {
            $wait = (float) $retryAfter;
            return $wait > self::MAX_RETRY_AFTER ? null : $wait;
        }
        $base = min(8.0, 0.5 * (2 ** $attempt));
        return $base + (mt_rand() / mt_getrandmax()) * ($base / 2);
    }

    /** @param array<string,mixed> $options */
    private function errorFor(int $status, mixed $body, ResponseInterface $res, string $operationId, array $options): ApiError
    {
        [$code, $message, $requestId] = self::normaliseError($status, $body);
        // The exception text never carries the server's message; $sdkText marks text the SDK wrote.
        $sdk = false;
        if (!empty($options['redactErrors'])) {
            // Test endpoints can echo raw server-side error text: pass on the status only.
            $message = sprintf('Request failed (HTTP %d).', $status);
            $sdk = true;
        }
        if ($status === 404 && $body === null) {
            $message = 'Not found (non-JSON response). A query string over about 2,000 characters is refused this way.';
            $sdk = true;
        }
        if ($status >= 300 && $status < 400) {
            $message = 'Redirect refused: the SDK does not follow redirects. Check the base URL.';
            $sdk = true;
        }
        if ($status === 409 && !empty($options['extensionConflict'])) {
            return new ConflictError(
                $status,
                $code,
                ConflictError::EXTENSION_CONFLICT_MESSAGE,
                $requestId,
                $operationId,
                self::conflictExtensions(is_string($message) ? $message : '', $options['requestedNumbers'] ?? []),
                null,
                true,
            );
        }
        if ($status === 403 && $code === ApiKeyNotAllowedError::CODE) {
            $op = SpecTables::OPERATIONS[$operationId] ?? null;
            return new ApiKeyNotAllowedError($op !== null ? $op['method'] . ' ' . $op['path'] : $operationId, null, $requestId, $operationId);
        }
        if ($status === 401 && $this->apiKey !== null) {
            // Expired, revoked, or its user deactivated: the API gives no reason, and a key is never retried.
            return new AuthError($status, $code ?? 'API_KEY_INVALID', 'The API key cannot be used: it is expired or revoked, or its user is deactivated.', $requestId, $operationId, null, true);
        }
        return match (true) {
            $status === 401 => new AuthError($status, $code, $message, $requestId, $operationId, null, $sdk),
            $status === 404 => new NotFoundError($status, $code, $message, $requestId, $operationId, null, $sdk),
            $status === 409 => new ConflictError($status, $code, $message, $requestId, $operationId, [], null, $sdk, $res->hasHeader('Location') ? $res->getHeaderLine('Location') : null),
            $status === 400, $status === 422 => new ValidationError($status, $code, $message, $requestId, $operationId, null, $sdk),
            $status === 429 => new RateLimitError($status, $code, $message, self::retryAfterSeconds($res), $requestId, $operationId, $sdk),
            default => new ApiError($status, $code, $message, $requestId, $operationId, null, $sdk),
        };
    }

    /**
     * Normalise the three error shapes: {error:{code,message,request_id}}, {error:{type,message}}
     * and the flat {statusCode,message}; also {error:"text"}.
     *
     * @return array{0:?string, 1:string, 2:?string}
     */
    public static function normaliseError(int $status, mixed $body): array
    {
        if (is_array($body)) {
            $e = $body['error'] ?? null;
            if (is_array($e)) {
                $code = $e['code'] ?? $e['type'] ?? null;
                $msg = $e['message'] ?? null;
                $rid = $e['request_id'] ?? null;
                return [
                    is_string($code) && $code !== '' ? $code : null,
                    is_string($msg) && $msg !== '' ? $msg : sprintf('HTTP %d', $status),
                    is_string($rid) && $rid !== '' ? $rid : null,
                ];
            }
            if (is_string($e) && $e !== '') {
                return [null, $e, null];
            }
            if (isset($body['message']) && is_string($body['message'])) {
                return [null, $body['message'], null];
            }
        }
        return [null, sprintf('HTTP %d', $status), null];
    }

    /**
     * The requested extensions that the server's 409 message mentions. Nothing else from the
     * message is kept.
     *
     * @param list<string> $requested
     * @return list<string>
     */
    public static function conflictExtensions(string $message, array $requested): array
    {
        preg_match_all('/[0-9*#+]+/', $message, $m);
        $out = [];
        foreach ($m[0] ?? [] as $tok) {
            if (in_array($tok, $requested, true) && !in_array($tok, $out, true)) {
                $out[] = $tok;
            }
        }
        return $out;
    }

    /**
     * Every number listed under `monitored_numbers` anywhere in a request body.
     *
     * @return list<string>
     */
    public static function requestedNumbers(mixed $body): array
    {
        $out = [];
        if (!is_array($body)) {
            return $out;
        }
        foreach ($body as $key => $value) {
            $found = ($key === 'monitored_numbers' && is_array($value))
                ? array_map(static fn ($v) => (string) $v, array_values(array_filter($value, 'is_scalar')))
                : self::requestedNumbers($value);
            foreach ($found as $n) {
                if (!in_array($n, $out, true)) {
                    $out[] = $n;
                }
            }
        }
        return $out;
    }

    /** Refuse a base URL that is not https, except on localhost. */
    private static function checkBaseUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($scheme === 'https' && $host !== '') {
            return;
        }
        if ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return;
        }
        throw new InvalidRequestError('baseUrl must be an https:// URL (http is accepted for localhost only).');
    }

    /** @param array<string,string> $params */
    private function buildPath(string $template, array $params, string $operationId): string
    {
        return (string) preg_replace_callback('/\{(\w+)\}/', function (array $m) use ($params, $operationId): string {
            $v = $params[$m[1]] ?? null;
            if (!is_string($v) || $v === '') {
                throw new InvalidRequestError(sprintf('%s needs %s.', $operationId, $m[1]));
            }
            return rawurlencode(Ids::requirePath($v, $operationId . ' ' . $m[1]));
        }, $template);
    }

    /**
     * @param array<string,mixed> $op
     * @param array<mixed> $body
     */
    private function checkBody(string $operationId, array $op, #[\SensitiveParameter] array $body): void
    {
        $allowed = $op['body'];
        if ($allowed === null || array_is_list($body) && $body !== []) {
            return;
        }
        $unknown = array_diff(array_keys($body), $allowed);
        if ($unknown !== []) {
            throw new InvalidRequestError(sprintf(
                '%s does not accept the field(s) %s. Accepted: %s.',
                $operationId,
                implode(', ', $unknown),
                implode(', ', $allowed),
            ));
        }
    }

    /**
     * Throw ApiKeyNotAllowedError for a request the platform never accepts with an API key.
     *
     * @param array<string,mixed> $op
     * @param array<mixed>|null $body
     */
    private function refuseWithKey(string $operationId, array $op, #[\SensitiveParameter] ?array $body): void
    {
        if (in_array($operationId, self::REFUSED_WITH_KEY, true)) {
            throw new ApiKeyNotAllowedError($op['method'] . ' ' . $op['path'], null, null, $operationId);
        }
        if ($operationId === 'updateCompany' && is_array($body) && array_key_exists('mfa_enforced', $body)) {
            throw new ApiKeyNotAllowedError(
                $op['method'] . ' ' . $op['path'],
                'Changing sign-in codes (mfa_enforced) is not available with an API key. Change it in the Admin UI.',
                null,
                $operationId,
            );
        }
    }

    // ------------------------------------------------------------------ helpers for namespaces

    /** @internal number of write requests attempted so far. */
    public function writeCount(): int
    {
        return $this->writes;
    }

    /** The app address for page links: https only, trailing slash removed. */
    private static function checkAppUrl(string $url): string
    {
        $parts = parse_url($url);
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || (string) ($parts['host'] ?? '') === '') {
            throw new InvalidRequestError('appUrl must be an https:// URL.');
        }
        return rtrim($url, '/');
    }

    /** @internal wait between connector status checks (uses the injected sleeper). */
    public function pause(float $seconds): void
    {
        ($this->sleeper)($seconds);
    }

    /** @internal seconds to wait for a connector to settle. */
    public function connectorTimeout(): float
    {
        return $this->connectorTimeout;
    }

    /** Lower-case UUID v4 for Idempotency-Key. */
    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }
}
