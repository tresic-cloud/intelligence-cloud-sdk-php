# Changelog

## 0.6.0 (unreleased)

### What changed for callers

Nothing breaks. First Alert on the webhook model, and personal webhooks (IDB-3509; platform IDB-3067).
Older First Alert bodies parse as before, and the First Alert configuration's webhook methods keep
working and now raise a notice.

- **First Alert events:** `FirstAlertEvent::$rules` lists every rule that fired, highest priority first, as
  `FirstAlertRule` (`id`, `name`, `priority`, `matched`: the conditions that matched; empty when the body has
  none). `FirstAlertEvent::$recipient` is an `EventRecipient` (`userId`) on a personal webhook's event and
  null on a location webhook's. `FirstAlertEvent::$content` is `restricted` for a personal webhook of a
  company whose email content policy is restricted (no names, numbers, matched conditions, sentiment,
  summary, keywords or topics) and `full` otherwise; `isRestricted()` is the same as a boolean. `alertId`,
  `rule` (from `alert.rule_name`), `locationId`, `callId`, `timestamp`, the string and debug forms and the
  delivery key are unchanged; the constructor takes the new values as trailing optional arguments.
- **After Call events:** `AfterCallEvent::$recipient`, `$content` and `isRestricted()`, read from the
  optional `recipient` and `content` the published event now lists. A location webhook's event and its
  delivery key are unchanged.
- **Personal webhook methods on `$ic->webhooks`:** `listUserWebhooks($locationId, $userId)` and
  `createUserWebhook($locationId, $userId, $body)` (an admin, for a person at their location; an API key may
  call them), and `listMyWebhooks()` and `createMyWebhook($body)` (`/me/webhooks`: the signed-in person
  only; with an API key the client throws `ApiKeyNotAllowedError` before sending). They return the same
  webhook shape as `listLocationWebhooks` / `createLocationWebhook`. A person who is not a frontline user is
  refused with `ValidationError`, `$errorCode` `WEBHOOK_OWNER_NOT_ELIGIBLE` (422), on create and on
  `updateWebhook(..., ['enabled' => true])`. `FakeApi` does not serve them yet (501).
- **Deprecated:** `$ic->intelligence->getFirstAlertWebhook`, `setFirstAlertWebhook`,
  `testFirstAlertWebhook` and `$ic->firstAlert->testFirstAlertWebhook` (`webhook_url` and `test-webhook` on
  the First Alert configuration). The first call in a process raises one silenced `E_USER_DEPRECATED`
  (`FirstAlertApi::WEBHOOK_URL_DEPRECATION`), naming the replacements: a location webhook carrying
  `first_alert_triggered`, and `testWebhook`. They are removed no sooner than 90 days after the
  notice, in a new major SDK version. The configuration stays for the monitored numbers.
  `offboardCustomer` keeps clearing the address without a notice.
- The bundled spec tables (docs IDB-3507) add the four personal webhook operations, the
  `first_alert_triggered` event and the After Call event's `recipient` and `content`.
- README: "Personal webhooks", "Receive First Alert" and "Moving from 0.5".

## 0.5.0 (2026-12-21)

### What changed for callers

Nothing breaks. Signed webhooks and the new webhook routes of the platform (IDB-2901), and a frontline user's own API key reads their conversation data (IDB-3187). The routes are rolling
out: until they are available on your platform they answer 404 (`NotFoundError`).

- **`Webhooks::verify($body, $headers, $secret, tolerance: 300, now: null)`** checks a request's
  [Standard Webhooks](https://www.standardwebhooks.com/) signature and returns its `webhook-id`, with no network
  call. Give it the raw body (before any JSON decoding), the headers in any usual shape (`getallheaders()`,
  `$_SERVER`, PSR-7 `getHeaders()`, Laravel `headers->all()`; names matched without regard to case) and the
  webhook's `whsec_` secret, or a list of secrets while you switch to a new one. Any `v1` signature matching any
  secret is accepted, compared with `hash_equals`; the timestamp must be within `tolerance` seconds (default
  300) either way. Tested against the Standard Webhooks specification's vector and every case of the platform's
  own signing library.
- **New error `WebhookSignatureError`** (an `IntelligenceCloudError`; answer 401) with `$reason`:
  `missing_headers`, `invalid_timestamp` (not digits only: a leading `+` or `-` is refused, as the platform does), `timestamp_too_old`, `timestamp_too_new` or `no_matching_signature`.
  A secret that is not `whsec_` + standard base64, no secret, or a tolerance under 1 second throws
  `InvalidRequestError`. No message or trace contains the secret, a signature or the body (`#[\SensitiveParameter]`).
- **Webhook methods on `$ic->webhooks`:** `listLocationWebhooks`, `createLocationWebhook` (its reply carries
  `signing_secret` once), `getWebhook`, `updateWebhook`, `deleteWebhook`; signing secrets
  `listWebhookSigningSecrets`, `createWebhookSigningSecret` (the previous secret keeps signing for 24 hours),
  `getWebhookSigningSecret`; `testWebhook`; the delivery log `listWebhookDeliveries` (a `Page`; filters `status`,
  `limit`, `cursor`) and `iterWebhookDeliveries`, `getWebhookDelivery` (with its attempts) and
  `resendWebhookDelivery`. Webhook addresses are kept out of exception traces; a test send's error text is
  reduced to its status, as for the other test endpoints. Webhook create, test sends and resends are never
  retried after a 5xx or an unknown outcome. `createWebhookSigningSecret($webhookId, $idempotencyKey = null)`
  sends an `Idempotency-Key` (a key you pass must be non-blank, with no control characters: `InvalidRequestError`
  otherwise, nothing sent) and is retried: when the API answers `409 SECRET_ALREADY_CREATED` (an earlier try
  made the secret) with this webhook's `.../signing-secrets/{UUID}` as its `Location`, it reads and returns that
  secret; any other address is thrown as the `ConflictError`. `ConflictError::$location` carries the reply's
  `Location` header.
- **Deprecated:** `$ic->webhooks->getAfterCallWebhook`, `saveAfterCallWebhook`, `testAfterCallWebhook` and
  `$ic->intelligence->getAfterCallWebhook`, `setAfterCallWebhook`, `testAfterCallWebhook`. They work as before;
  the platform removes their routes (`/locations/{id}/after-call/automation`) no sooner than 5 April 2027 and
  the SDK removes the methods in its next major version. The first call in a process raises one silenced
  `E_USER_DEPRECATED` notice (`WebhooksApi::AFTER_CALL_DEPRECATION`), as password sign-in does.
  `offboardCustomer` still pauses After Call webhooks through the old route, without the notice.
- Receivers: the README ("Verify"), `examples/webhook_receiver.php` and the Laravel controller verify each
  request once `IC_WEBHOOK_SECRET` is set (set it when your test send arrives signed). New
  `examples/signed_webhooks.php`.
- `FakeApi` does not serve the new routes yet: they answer 501 `NOT_IMPLEMENTED` there (an `ApiError`).
- **Frontline users' own API keys.** A frontline user creates their own key on the web app's API Keys page. The key acts exactly as that user does, conversation data included, so `$ic->conversations` and `$ic->intelligence` work with `new Client(apiKey: ...)` and need no password. Admin and reseller keys still get no conversation data (`FrontlineRequiredError`, `WrongLoginError`). No SDK code change was needed: both layers decide by the role `GET /me` returns.
- **Testing:** `FakeApi::client(role: 'user', apiKey: ...)` acts as a frontline user's own key (with `asUser:`, as that seeded person); `client(apiKey: ...)` without `role: 'user'` still acts as the reseller admin. `asUser:` on a key client needs `role: 'user'`, whatever the fake's default role; without it the client throws `InvalidRequestError`. A key belongs to one login in a fake: a key used for someone else throws `InvalidRequestError` ("This API key already belongs to another login in this fake; use FakeApi::newApiKey() for a second one."). As on the platform, deactivating a person revokes their keys for good (reactivating does not bring them back), and deactivating a company revokes every key of its people: the next request gets 401 `API_KEY_INVALID`. New `FakeApi::newApiKey()` makes a fresh valid key, so each person in a test can have their own.
- **Messages, the same in the three SDKs:** `FrontlineRequiredError`: "This login has role "X". Conversation data (calls, alerts, tasks, insights) needs a frontline_user login, such as a frontline user's own API key; admin logins get empty lists." `WrongLoginError` for the conversation helpers: "This login has role "X". Conversation helpers need a user login: a frontline user's own API key (the person whose calls, tasks and alerts you want), or their sign-in." `WrongLoginError` for the account helpers: "This login has role "X". Account helpers need an administrator login: create the client with an administrator's API key." (it used to say email and password). The README, docblocks and the conversation examples (`my_day.php`, `search_calls.php`, `nightly_catch_up.php`, `first_alert_webhook_receiver.php`) use the user's own key from `IC_USER_API_KEY`; the examples fall back to `IC_USER_EMAIL` and `IC_USER_PASSWORD` (deprecated) when it is not set, and with neither they stop with "Set IC_USER_API_KEY (a frontline user's own API key)".
- Email and password sign-in is unchanged: still deprecated, retired on 31 March 2027.

## 0.4.1 (2026-12-12)

### What changed for callers

The three SDKs now behave the same way with an API key.

- **`login()` and `logout()` on a client with an API key throw `InvalidRequestError`** ("... is for email and password sign-in; a client with an API key needs none."). They used to throw `ApiKeyNotAllowedError`. No request is made in either case. Code that caught `ApiKeyNotAllowedError` around these calls should catch `InvalidRequestError`.
- **An empty email or password counts as missing:** `new Client(email: '', password: 'x')` throws `InvalidRequestError` when it is built. The message for missing credentials is now "Give apiKey (or set IC_API_KEY), or email and password." in every case.
- Documentation: `ApiKeyNotAllowedError` no longer lists security settings among the requests no key may make. A key may read a company's security settings (`getCompanySecuritySettings`); changing them is not part of the published API.

## 0.4.0 (2026-12-12)

- **API key sign-in.** `new Client(apiKey: ...)`, or `IC_API_KEY` when no credentials are passed. The key goes on every request as a Bearer header; no sign-in, tokens or renewal. The key's shape and checksum are checked before any request (`InvalidRequestError`, without the value). A 401 with a key is final: `AuthError` with code `API_KEY_INVALID`, never retried. `apiKey` with `email` or `password`, or with `tokenStore`, throws `InvalidRequestError`. `$ic->authMethod()` returns `"api_key"` or `"password"`.
- **New error `ApiKeyNotAllowedError`** (an `ApiError`, 403 `API_KEY_NOT_ALLOWED`; `$operation` is the method and path template). Thrown before sending for sign-in, sign-out, the companies sign-in code summary and `mfa_enforced` on `updateCompany`; any other `API_KEY_NOT_ALLOWED` from the platform maps to it.
- **Email and password sign-in is deprecated** and will be retired on 31 March 2027. It works as in 0.3.0; the first such client in a process raises one silenced `E_USER_DEPRECATED` notice (`@trigger_error`, so it reaches error handlers and logs but is never displayed or sent before your headers). `email` and `password` are now optional constructor arguments; `apiKey` is a new named argument at the end.
- **`CustomerSpec` `mfaOff` is deprecated**: with a key `createCustomer` throws `ApiKeyNotAllowedError` before any write; with a password it works and raises a silenced deprecation notice, once per process. `MfaRequiredError`'s message now points to API keys.
- **Keys are redacted** in every error message, server message and `var_dump` of the client: `icl_<env>_<lookup id>_[REDACTED]`.
- **Testing:** `FakeApi::client(apiKey: FakeApi::FAKE_API_KEY)` acts as the reseller admin; `FakeApi::FAKE_REVOKED_API_KEY` gets 401 `API_KEY_INVALID` with `WWW-Authenticate`; requests sent with a key to sign-in, sign-in code, `/products` and `/connector-types` routes get 403 `API_KEY_NOT_ALLOWED`. The fake's own password clients and `seedCustomer` do not raise the deprecation notices.
- Live suite: the admin tests use `IC_API_KEY` when it is set.

## 0.3.0 (2026-12-01)

### What changed for callers

- **Bad input never reaches the network.** Every helper of `$ic->accounts` and `$ic->conversations` checks its arguments before it signs in or sends anything. A 40-day window, `limit: 500` or `alerts(status: ...)` throw `InvalidRequestError` with no request made, even with the network down, and cost no sign-in. A value of the wrong type is refused by PHP's own types (a `TypeError`), also before any request.
- **Token renewal never resends a refresh token that may have been used.** It is sent again only after a 429 or a failure where the request provably never left (cURL error 6 could not resolve, 7 could not connect, 35/51/58/60 TLS, 28 before any connection was made); after a 5xx, a timeout after sending, a connection reset, an unreadable answer or any failure without a cURL error number the client signs in instead. Sending a used refresh token ends every session of the login. README "Retries" has the whole mapping.
- **`new Client(deadline: 120)`** bounds one API request, with its sign-in, renewal, retries and waits; when the time left cannot cover the next wait it stops at once (`RateLimitError`, `NetworkError` kind `"timeout"`, or the last 5xx). Each attempt gets at most `timeout` as Guzzle's `timeout` (and a fifth of it as `connect_timeout`). `clock:` replaces the clock in tests. `$ic->login()` signs in now and returns the user.
- **Arguments are read once and type-checked.** A generator passed as `teams`, `userIds` or `phrases` is read a single time; an empty or wrongly shaped value anywhere in a spec or argument throws `InvalidRequestError` before any request.
- **One retry policy, written down** (README "Retries"). Network failures and 5xx are now retried on sign-in too, and on token renewal when the request never left. A 429 whose `Retry-After` is longer than the wait limit throws `RateLimitError` at once with `$retryAfter` (a sign-in 429 with `Retry-After: 120` used to wait 60 seconds and then fail). `Retry-After` is read as seconds only; `RateLimitError::$retryAfter` is a float. User creation keeps retrying with its idempotency key.
- **One error tree in every SDK language** (README "Errors"). New `NetworkError` (an `ApiError`, status 0, `$kind` `transport | timeout | decoding`, `$requestSent`; the Guzzle exception is never attached). `AccountError::find(ConflictError::class)` returns the first error of that class in the cause chain: a clashing line is `AccountError` → `ExtensionMappingError` → `ConflictError`. `FrontlineRequiredError` is a `WrongLoginError`.
- **Events: store by call id and upsert.** A later After Call delivery for the same call can carry newer data. `Deduplicator::seen($event)` only checks whether this exact delivery (same event type, location, call id and canonical-JSON content) was remembered; `remember($event)` records it and is called after your durable write, so a delivery whose storage failed is processed when it is retried. Both take an event, a parsed body (array) or the raw body; a plain id throws `InvalidRequestError`. New `Webhooks::upsertKey($event)` (also `Deduplicator::upsertKey`) returns the call id (or alert id) to store under, and `Webhooks::deliveryKey($event)` the delivery key, which is the same text as the Python SDK's for the same event (a test pins three vectors). The README receiver section and `examples/webhook_receiver.php` follow this and use the path `/ic/after-call/{token}`.
- **`PdoDedupStore`** keeps delivery keys in a table (schema in the README), has `createTable()`, and throws an error that names `createTable()` when the table is missing.
- **First Alert payload is not final.** `Webhooks::parseFirstAlertEvent` (also `Conversations::parseFirstAlertEvent`) accepts any id of letters, digits, `-` and `_` up to 128 characters, kept as sent (it used to accept only UUIDs and lower-case them); the first of `alert_id`, `alert.id`, `id` that is present decides, and a top-level `alert_id` that is not a string is refused; `raw` holds the whole payload.
- **`IntelligenceCloud\Testing\FakeApi`**: a supported fake API for your tests and CI, autoloaded, no development dependency. `client(role: 'admin' | 'user')`, fictional seed data (`seedCustomer`, `seedCalls`), failure knobs (`$connectorOutcome`, `failNext` for each HTTP and network failure, `failWrite`, `networkDown`, `rateLimit`, `expireAccessTokens`), a request log and `authLog()`, refresh-token reuse that ends every session as on the platform, and strict refusal of requests the published spec does not define, including value types, enums and formats of top-level fields. README "Testing your code" lists the whole supported surface; the SDK's own tests use it.
- **Secrets**: `#[\SensitiveParameter]` is on every body or argument that can carry one: `createConnector`, `updateConnector`, `testConnector`, `saveResellerSmtpSettings`, `connectIdentityProvider`, `saveAfterCallWebhook`, `saveFirstAlertConfig`, `testFirstAlertWebhook`, `createCompanyUser`, and the webhook address arguments of `$ic->intelligence`; each is overridden in its API class so no generated frame shows the body in a trace. The 0.2.0 guarantees stand.
- A `Customer` stays current: its public fields read through to the live state (after `addTeam`, `$customer->teams` has the new team), and a helper that is given one first makes one cheap live read of the company's location list, reads the layout again if teams or Management differ, takes group and rule ids from a live listing of each team it touches, and refuses a `Customer` whose teams do not belong to its company. A company id makes the helper read the layout. README "How many requests" gives the counts, pinned by a test (PHP's own: they include that extra read).
- **Review round.** Request bodies reach closures wrapped (`SensitiveParameterValue`), so a trace of a failure holds no secret; the deadline stops at once under 5 ms left and floors cURL timeouts at 1 ms; a path argument must be 1 to 128 characters without `/ \ ? # %`, whitespace or control characters; dates are strict RFC 3339 / `YYYY-MM-DD`; free text and number arguments are strings of at most 200 characters; `Retry-After` is read only as `digits[.digits]` (at most 9 integer digits); delivery keys hash RFC 8785 canonical JSON (`Webhooks::canonicalJson()`), and a body with duplicate keys, lone surrogates or non-finite numbers is refused; After Call events need their required fields (a whole-number `duration_seconds` such as 184.0 is an integer); `Customer::$refreshedAt` says when the fields were last read; `FakeApi::failNext(..., afterProcessing: true)` replaces `afterRotation`, failures come before the platform acts by default, the network kind `reused_timeout` was added, and strict mode refuses connector types other than `netsapiens` and mixed-case UUIDs.
- **Final check.** Sign-in, token renewal and every create without an idempotency key use a connection of their own (`CURLOPT_FRESH_CONNECT`, `CURLOPT_FORBID_REUSE`): libcurl no longer resends them silently on a new connection after a reused one is reset (cost: one connection per write). Sign-in is retried after a failure that never left and after a 5xx, not after a timeout or reset once the request was sent. Events: `call.id`, `location_id` and a First Alert alert id must be plain ids (`WebhookPayloadError` otherwise), nesting deeper than 64 levels is refused, an event without a string `type` is keyed `unknown:...`. Surrounding whitespace in an id is refused, not trimmed; ids that are `"1"` or a decimal are refused (what PHP makes of `true` and a float in a file without strict types). Date-times need a capital `T` and `Z`. Webhook addresses (`url`, `*_url`) are masked in the `FakeApi` request log. No `mbstring` requirement. Enum membership is not checked client-side (query values and connector types go out as given; the platform decides, and a strict `FakeApi` refuses them); the connector-type list read before connector writes is gone (one request fewer in `createCustomer` and `addTeam`). A live team read lists groups and rules only, and a team already read in the same helper call is not read again; request counts equal the Python SDK's table in every row. README: strict-types note, connection cost, sign-in retry row, portable lock-row recipe.
- **Values are properties, actions are methods.** New read-only properties: `FakeApi::$writes` and `$authLog`, `SeededCustomer::$companyId`, `AccountError::$cause` and `ExtensionMappingError::$cause`, and on `AfterCallEvent` `callType`, `callerNumber`, `calleeNumber`, `durationSeconds`, `summaryText`, `sentiment`. The zero-argument methods they replace (`writes()`, `authLog()`, `companyId()`, `cause()`, `callType()` and the others) still return the same value and are deprecated. Methods with arguments (`writesSince`, `count`) and actions stay methods. `connectorTimeout` is documented as the low-level connector methods' default only (account helpers use `ConnectorSpec::$timeout`); error messages name the parameters as the caller wrote them (`number` and `search`, `phone` and `text`, `hasOpenTasks`, `taskId`, `url`).
- **Developer round.** Lines must be the whole value `\+?[0-9*#]{1,32}`; every helper that returns a `Member` reports all of the person's current teams (`addBaseUser`, `addBaseManager`); `conversations->teams()` lists teams first in name order and Management last; `Webhooks::isOlder($event, $stored)` (also `Deduplicator::isOlder`) compares the events' own timestamps (equal timestamps: the later arrival wins) and the receiver flow is parse, seen, compare with what is stored, upsert, remember; a connector found still settling when a helper runs again is checked again and restarted once if it does not settle. Testing module: `client(asUser:)` signs in as a seeded person (scope follows their license), `seedCustomer()` returns `people` (`SeededPerson`), `seedCalls(recording:, topics:)`, `$connectorOutcome` applies to later connection attempts and `settleConnector()` settles a waiting one, `failNext(signIn:)`, `$requests` logs every request with its `answer`, `$authLog` logs every sign-in and renewal attempt, non-strict mode lets an unlisted connector type through. Shared behaviour scenarios (`fake_behaviour_vectors.json`) and line vectors are asserted. README: "Upgrading from 0.2", `setAlerts` and the worked ten-team total (2,497 requests) in the request counts, `sleeper` and `clock` documented as test hooks.
- `addTeam`'s connector is not nullable.
- Connector waits count the check intervals, so a replaced `sleeper` cannot spin for the whole timeout.
- README: "Retries" with worst-case blocking time and the cURL mapping, "Testing your code", "Running helpers from more than one process" (a `flock` recipe and a database advisory lock), "How many requests", the error tree. SDK documentation links point to the SDK pages (https://docs.intelligence.cloud/sdk/, /sdk/quick-start, /sdk/reference, /sdk/events, /sdk/configuration, /sdk/downloads, /sdk/testing); API links stay https://docs.intelligence.cloud/api and https://docs.intelligence.cloud/reference.
- Examples use one fictional customer, Riverbend Auto Group, and the variables `IC_ADMIN_EMAIL` / `IC_ADMIN_PASSWORD` and `IC_USER_EMAIL` / `IC_USER_PASSWORD`.

### Breaking changes

| 0.2.0 | 0.3.0 |
|---|---|
| `Deduplicator::isDuplicate($eventOrCallId)` and `isNew()` checked and recorded in one call, keyed on the call id | Removed, with no alias: `seen($event)` checks, `remember($event)` records after your write. A plain id throws `InvalidRequestError` |
| A custom `DedupStore` needed `add(string $id): bool` | It needs `has(string $key): bool` and `add(string $key): void` |
| `PdoDedupStore` table with a 64-character `id`, `received_at` and `processed_at` | One `id VARCHAR(512)` and `received_at`; `createTable()` creates it; an existing table needs `ALTER` (or a new table name) |
| `FrontlineRequiredError` derived from `IntelligenceCloudError` only | It is a `WrongLoginError` |
| A transport failure was an `ApiError` (status 0) with the Guzzle exception chained | It is a `NetworkError` (still an `ApiError`, status 0) with nothing chained |
| `RateLimitError::$retryAfter` was an int and could come from an HTTP date | A float, read from a number of seconds only |
| No overall time limit | `deadline: 120` seconds per API request (sign-in, renewal, retries and waits included); raise it for long Retry-After waits |
| An id inside an app link could be any string | Links carry only ids of letters, digits, `-` and `_`; `reference()` refuses others and briefs with such an id have `link` null |
| `parseFirstAlertEvent` refused non-UUID ids and lower-cased ids | Ids of letters, digits, `-` and `_` (at most 128), kept as sent |
| A sign-in 429 always waited `loginRateLimitWait` once | It waits only when `Retry-After` fits that limit; otherwise throws at once |
| Helpers signed in before checking arguments | They check first; with a bad argument no request is sent (your mocks may see fewer requests) |
| A helper re-read the customer's layout on every call, also for a `Customer` you passed | A `Customer` stays current (its fields read through to the live state); a helper makes one location-list read and reads the layout only when it differs; group and rule ids always come from a live listing |
| `addTeam(..., ?ConnectorSpec $connector, ...)` | `ConnectorSpec $connector` (a missing connector is a `TypeError`) |
| A webhook receiver path of `/ic/{token}/after-call` in the examples | `/ic/after-call/{token}` (the path is yours to choose; the examples and docs use this one) |

## 0.2.0 (2026-11-29)

Two new layers. `$ic->accounts` replaces `$ic->workflows`; `$ic->conversations` is new. Every generated resource method and every `$ic->intelligence` helper keeps its name and behaviour.

- **Account layer, `$ic->accounts`** (administrator login): create and maintain a customer on Base User and Base Manager licenses. A customer is a company with teams and a `<Company> - Management` location. Each team gets its own connector, five groups (Customer Threats, Upset Customers, Low Sentiment Calls, Insights Hub Access, Insights Hub Weekly Reports) and three alerts (Customer Threat, Upset Customer, Low Sentiment), each routed to its group. Management gets its own connector, which captures the managers' own lines, and the weekly reports group; it has no alerts. Helpers: `createCustomer`, `getCustomer`, `addTeam`, `setAlerts`, `setConnector`, `addBaseUser`, `addBaseManager`, `addIntegrationUser`, `changeLicense`, `moveUser`, `changeLine`, `removeUser`, `activateAlerts`, `sendInvitations`, `listMembers`, `licenseReport`, `syncLines`, `offboardCustomer`. Specs and results are read-only objects in `IntelligenceCloud\Accounts`.
- Every account helper finds what exists before it writes: a second run with the same input writes nothing. A helper that stops part-way throws `AccountError` with the step, the result so far and the cause. A helper that takes a `Customer` re-reads the layout from its company id, so a `Customer` you hold is never out of date.
- A customer can be created without the phrase lists: Low Sentiment and every group are created, `Customer::$pending` lists the two phrase alerts, and `setAlerts` creates them when the lists arrive. `AlertSettings` sets the phrases and the sentiment level of each alert; `null` keeps what is there. Alerts are created switched off; `activateAlerts` switches them on for every team; a team does not need a manager, and the result lists the teams whose alert groups have none (`noManager`).
- Alert email is off for every person the helpers create, managers included (0.1.x switched it on for managers). Insights Hub "monitor all numbers" stays off.
- `new ConnectorSpec($type, $config, name: null, timeout: 600)` takes any connector type the API accepts with that type's own settings; `ConnectorSpec::netsapiens($apiUrl, $domain, $apiKey)` is the shortcut for the documented one. Values whose names contain key, secret, token, password, passwd, pwd, credential or auth, at any depth, are hidden in `var_dump`, `print_r`, `var_export`, `json_encode`, string casts, `serialize` and exception messages and traces; a spec cannot be restored from its serialized form. Request bodies and the settings arguments are marked `#[\SensitiveParameter]`, and the SDK sends request bodies as streams, so a failed request keeps the key out of the exception trace. `addTeam` requires a connector; `setConnector` attaches one to a customer created without it.
- **Conversation layer, `$ic->conversations`** (the person's own login): `me`, `teams`, `calls`, `brief`, `transcript`, `recordingLink`, `callerHistory`, `openTasks`, `alerts`, `alert`, `teamView`, `topics`, `reference`, `parseFirstAlertEvent`. Caller numbers are masked to their last four digits (also inside names) unless the client is created with `maskNumbers: false`. Windows are at most 31 days and lists at most 200 (`callerHistory` 50), checked before any request. "Today" and `day:` are worked out per date in PHP's default time zone. The debug and string forms of a `CallBrief` or `AlertBrief` show only its id and time.
- `CallBrief::$link`, `AlertBrief::$link` and `reference()` give the call or alert page in the app. `new Client(appUrl: ...)` sets the app address (https only; default `https://app.intelligence.cloud`).
- A connector that does not become active stops `createCustomer`, `addTeam` and `setConnector` with `AccountError` (step `"connectors"`, cause `ConnectorTimeoutError` or `ConnectorError`) once everything else is built; run again to finish. A connector that reports `connected` is running, like `active`.
- `addBaseUser`, `addBaseManager` and `addIntegrationUser` refuse a person already set up with another license; `changeLicense` converts. `changeLicense` and `moveUser` continue from where an earlier run stopped.
- `Webhooks::parseFirstAlertEvent` and `FirstAlertEvent` parse the First Alert webhook, beside `parseAfterCallEvent`.
- New errors: `AccountError` and `WrongLoginError` (an account helper with a user login, or a conversation helper with an administrator login). `InvalidRequestError` is the name of the error for input refused before any request; `FilterError` stays as an alias of the same class, so existing `catch (FilterError $e)` blocks keep working.
- Spec tables regenerated: connector status `connected` is accepted as a filter.
- Examples: `examples/create_customer.php` replaces the provisioning example, `examples/manage_people.php` replaces the manage-users example, and `examples/my_day.php` shows the conversation layer.

Removed in 0.2.0, with no aliases:

| 0.1.x | 0.2.0 |
|---|---|
| `$ic->workflows` (the `Workflows` class) | `$ic->accounts` |
| the 0.1.x provisioning helper and its spec and result types | `createCustomer`, `CustomerSpec`, `Customer` |
| `new ConnectorSpec($apiUrl, $domain, $apiKey)` | `ConnectorSpec::netsapiens($apiUrl, $domain, $apiKey)`, or `new ConnectorSpec($type, $config)` |
| `threatPhrases` | `alerts` (`AlertSettings`: phrases and sentiment level per alert) |
| the 0.1.x customer read-back helper | `getCustomer` |
| `addFrontlineUser` | `addBaseUser` |
| `addManager` | `addBaseManager` (own line now captured at Management; alert email now off) |
| the 0.1.x alert activation helper | `activateAlerts` |
| `changeUserExtension` | `changeLine` |
| `listFrontlineUsers`, `listManagers`, `listIntegrationUsers` | `listMembers(license: ...)` |
| `syncNumbers` | `syncLines` |
| the 0.1.x user result type, `UserSpec`, `LocationSpec`, the 0.1.x defaults class | `Member`, `PersonSpec`, `TeamSpec`; defaults are internal |
| "Manager Alerts" group, two rules | Three groups and three rules per team |

A customer built with 0.1.x is not converted automatically: `getCustomer` lists what its layout is missing in `Customer::$pending`.

## 0.1.1 (2026-11-29)

- Insights Hub "monitor all numbers" is never switched on. `provisionSeatCustomer` used to set `monitor_all_numbers` to true; it now leaves it off and switches it off where an earlier run switched it on. Insights Hub covers the lines listed for the location, which `addFrontlineUser` already adds. Re-run `provisionSeatCustomer` for customers set up with 0.1.0.

## 0.1.0

### 2026-11-18 (Base Intelligence Seat manager lines)

- On the Base Intelligence Seat a manager's own phone line is not captured.
  `addManager($customer, $user, $activateAlerts = true)` no longer takes `$ownExtension`: a manager
  is mapped to exactly the end-user lines at the location, and their own extension is never mapped,
  nor added to First Alert or Insights Hub.
- `syncNumbers` sets every manager's mapping to exactly the lines (as for integration users); a
  number on a manager that is not a line is removed.

### 2026-11-17 (review 2)

- Licence: the Intelligence Cloud SDK Licence (Copyright (c) 2026 Creo Solutions, Inc. d/b/a Tresic), the same text in every SDK: partners, their customers and contractors may use, copy, modify and distribute the SDK solely to access Intelligence Cloud; provided as is.
- `provisionSeatCustomer` never adopts a company found by name alone: pass `companyId` (new on
  `SeatCustomerSpec`), or the name and the primary contact email must both match. A same-named
  company with another contact throws `ConflictError` (`$errorCode` `company_name_conflict`) before
  anything is written. New `$ic->companies->findCompanies()`.
- The connector is found by its NetSapiens domain (else its name). One in `error` or `inactive`, or
  with changed settings, gets the spec's settings and key (`updateConnector`) and is restarted.
- Integration users: new `addIntegrationUser`, `listIntegrationUsers` and `Workflows::isIntegration`
  (company-user `department: "integration"`). They are never end users or managers and are kept on
  all lines like managers. `removeUser` releases only an end user's line, and only when no other
  active end user holds it; removing an integration user (or any non-manager holding several lines)
  releases nothing. Lines count only end users holding exactly one number. A manager has all three
  products. `SeatCustomer::$excludeUserIds` / `$excludeEmails` hide users from every workflow.
  `syncNumbers` reports `integration_users`.
- New `offboardCustomer`: pause the After Call webhook, clear the First Alert webhook, stop the
  connector, deactivate integration users, deactivate the company.
- `Webhooks::parseAfterCallEvent` returns `UnknownEvent` for other event types, and takes
  `$maxBytes` (default `Webhooks::MAX_EVENT_BYTES`, 256 KB; larger throws `PayloadTooLargeError`).
  New `PdoDedupStore` (a shared, persistent `DedupStore`). `Deduplicator::isNew` is deprecated in
  favour of `isDuplicate`.
- Exception text never carries the server's message (`$serverMessage` holds it). New
  `PasswordExpiredError`.
- `Retry-After` is honoured up to 60 seconds; longer throws `RateLimitError`. A 429 on renewal
  retries the same refresh token instead of signing in. New `loginRateLimitWait` option (default 60).
- No redirects are followed (Guzzle `allow_redirects: false`); a non-https `baseUrl` is refused
  outside localhost.
- Alert `numbers`: a North American number is sent as its last 10 digits.
- PHP 8.2 or later. Examples read path tokens from `IC_WEBHOOK_TOKEN` / `IC_ALERT_WEBHOOK_TOKEN`
  (32 characters or more), answer 413 / 2xx for unknown types, use the shared store, and print or
  queue ids only. `examples/after-call-sample.json` added. The `test-live` Composer script is gone.

### First release

- `Client`: sign-in with an integration user, token renewal with single-use refresh tokens, a
  file-locked token store for several workers, retries with backoff on 429 and 5xx, one error
  hierarchy, and response projection to the published schema.
- Every documented API operation as a method named after its `operationId`, grouped by reference
  section (`$ic->companies`, `$ic->users`, …), with an `iter…` twin for every list and
  read-merge-write helpers for full-replacement writes.
- Client-side checks: unknown filters, date-only values, more than 25 `numbers` and more than 50
  `location_id` values are refused before the request is sent.
- `$ic->workflows`: `provisionSeatCustomer`, `getSeatCustomer`, `addFrontlineUser`, `addManager`,
  `changeUserExtension`, `removeUser`, `listFrontlineUsers`, `listManagers`, `syncNumbers`.
- `$ic->intelligence`: calls, transcripts, recording links, alerts, tasks, insights, and webhook
  configuration.
- Webhook receiver helpers: `Webhooks::parseAfterCallEvent`, `Deduplicator`.
- Connector create, reactivate and deactivate wait for the final status, checking every 10 seconds
  for up to 10 minutes (`connectorTimeout`, default 600; `ConnectorsApi::$checkInterval`).
- New calls and alerts reach you on the After Call and First Alert webhooks (2026-11-17).
  `examples/first_alert_webhook_receiver.php` is a First Alert receiver: it reads only the alert id,
  answers at once and fetches the alert and its call with `getAlert($alertId, withCall: true)`.
  The README covers a one-off catch-up after an outage.
