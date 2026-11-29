# Intelligence Cloud PHP SDK

PHP client for the Intelligence Cloud partner API (`https://app.intelligence.cloud/api/v1`).

- **Customers** with an administrator login: the account layer (`$ic->accounts`) creates and
  maintains a customer on Base User and Base Manager licenses, beside one method per API operation
  (companies, locations, users, products, connectors, First Alert, Insights Hub).
- **Conversations** with a user login: the conversation layer (`$ic->conversations`) gives a
  signed-in person their own calls, tasks and alerts; `$ic->intelligence` reads calls, transcripts,
  recordings, alerts, tasks and insights; and the After Call and First Alert webhooks.

Version 0.2.0. PHP 8.2 or later, Composer, Guzzle 7. The API reference is at
https://docs.intelligence.cloud/reference.html and the contract is
https://docs.intelligence.cloud/openapi.yaml.

## Contents

1. [Install](#install)
2. [Credentials](#credentials)
3. [Account layer: `$ic->accounts`](#account-layer-ic-accounts-admin)
4. [Conversation layer: `$ic->conversations`](#conversation-layer-ic-conversations-user-login)
5. [Quick start: conversation intelligence](#quick-start-conversation-intelligence)
6. [Rules the SDK applies for you](#rules-the-sdk-applies-for-you)
7. [Filters and paging](#filters-and-paging)
8. [Errors](#errors)
9. [Webhooks (plain PHP and Laravel)](#webhooks)
10. [Method list](#method-list)
11. [Examples](#examples)

## Install

```bash
composer require intelligence-cloud/sdk
```

Alternative, from the source download: unzip it into your project and add it as a Composer path
repository:

```bash
unzip php.zip -d vendor-src
composer config repositories.intelligence-cloud path vendor-src/php
composer require intelligence-cloud/sdk:0.2.0
```

Required extensions: `json`, plus what Guzzle needs (`curl` recommended).

## Credentials

Today every integration signs in with the email and password of a **dedicated integration user**.
Turn MFA off for that user's company (`mfaOff: true` in `createCustomer`, or
`$ic->companies->updateCompany($id, ['mfa_enforced' => false])`). **API keys arrive in December 2026.**

Use one client per credential:

| Credential | Role | Use it for |
|---|---|---|
| Admin | `reseller_admin` | `$ic->accounts`, `$ic->companies`, `$ic->users`, … |
| Frontline | `frontline_user` | `$ic->conversations` and `$ic->intelligence` (calls, alerts, tasks, insights) |

Admin logins get empty lists from the conversation-data endpoints by design. `$ic->intelligence`
checks the role once and throws `FrontlineRequiredError` instead of returning empty data.
`$ic->conversations` throws `WrongLoginError` for an administrator login, and `$ic->accounts`
throws it for a user login.

Keep credentials out of source code. Read them from your secret store or environment. Send secrets
to Tresic only through **security@tresic.cloud**, and report security issues there too.

```php
use IntelligenceCloud\Client;

$admin = new Client(email: getenv('IC_ADMIN_EMAIL'), password: getenv('IC_ADMIN_PASSWORD'));
$data  = new Client(email: getenv('IC_DATA_EMAIL'), password: getenv('IC_DATA_PASSWORD'),
                    userAgent: 'riverbend-bi-sync/1.0');
```

Constructor: `new Client(email, password, baseUrl = 'https://app.intelligence.cloud/api/v1',
tokenStore = null, timeout = 30, httpClient = null, userAgent = null, sleeper = null,
maxRetries = 3, connectorTimeout = 600, loginRateLimitWait = 60, maskNumbers = true,
appUrl = 'https://app.intelligence.cloud')`. `userAgent` is sent ahead of the SDK's own; `httpClient` is any Guzzle `ClientInterface`. If you pass your own HTTP client, keep
certificate verification on. The client never follows redirects, and refuses a `baseUrl` that is
not `https://` (except on localhost).

### Sign-in, tokens and sign-out

- The client signs in on first use and keeps the access and refresh tokens in its token store
  (memory by default).
- Sign-in is limited to 5 per minute. Sign in once per job and reuse the client. On a 429 at
  sign-in the client waits `loginRateLimitWait` seconds (60), once. Inside a web request pass
  `loginRateLimitWait: 0` to get a `RateLimitError` at once instead.
- A 429 on renewal is retried with the same refresh token (it was not used up); the client never
  signs in again because of it.
- The client renews the access token a minute before it expires, and once after a 401. Refresh
  tokens are single use: a spent one is never sent again, and the new pair is stored before it is used.
- `$ic->close()` forgets the tokens locally. It does **not** sign out.
- `$ic->logout()` signs out and **ends every session of that user, including the web app**. The SDK
  never calls it by itself.
- Sign-in returning `mfa_required` throws `MfaRequiredError`: "Integration users need MFA off for
  their company. API keys arrive in December 2026."
- Sign-in returning `password_expired: true` throws `PasswordExpiredError`: a person signs in to the
  app as the integration user and sets a new password; then update your secret store.

**Several workers, one integration user.** A refresh token sent twice ends the session everywhere.
The default `InMemoryTokenStore` is right for one process. When PHP-FPM workers or cron jobs share
an integration user, use `FileTokenStore`. It keeps the tokens in a 0600 file and serialises sign-in
and renewal with a file lock:

```php
use IntelligenceCloud\Auth\FileTokenStore;

$data = new Client(
    email: getenv('IC_DATA_EMAIL'),
    password: getenv('IC_DATA_PASSWORD'),
    tokenStore: new FileTokenStore('/var/lib/myapp/ic-tokens.json'), // outside the web root
);
```

To keep tokens in a shared store (a database or cache), implement
`IntelligenceCloud\Auth\TokenStore` (`get`, `set`, `withLock`). Store tokens like passwords.

## Account layer: `$ic->accounts` (admin)

A customer is one company with one or more **teams** (each a location in the API) and a
**Management** location named `<Company> - Management`.

- Each team has a connector to the phone system, five groups (Customer Threats, Upset Customers, Low
  Sentiment Calls, Insights Hub Access, Insights Hub Weekly Reports) and three alerts, each routed to
  its group: Customer Threat (priority high, sentiment below -20 and its phrases), Upset Customer
  (medium, below -20 and its phrases) and Low Sentiment (low, below -40).
- Management has its own connector, which captures the managers' own lines, and the Insights Hub
  Weekly Reports group for the company-wide reports. It has no alerts.
- A **Base User** has After Call on their own line at one team. A **Base Manager** has all three
  products, their own line at Management, every Base User line of the teams they run, and those
  teams' groups.

```php
use IntelligenceCloud\Accounts\{AlertSetting, AlertSettings, ConnectorSpec, CustomerSpec, PersonSpec, TeamSpec};

$phoneSystem = ConnectorSpec::netsapiens('https://pbx.example.com/ns-api/v2', 'riverbend.example.com', $phoneSystemKey);

$customer = $admin->accounts->createCustomer(new CustomerSpec(
    companyName: 'Riverbend Dental',
    admin: new PersonSpec('pat.lee@example.com', 'Pat', 'Lee', phoneNumber: '+15555550100'),
    team: new TeamSpec('Riverbend - Main', '1 River Rd', 'Springfield', 'IL', 'US', '62701',
                       vertical: '<vertical id or key>'),            // from $ic->locations->listVerticals()
    connector: $phoneSystem,                                         // used for the team and for Management
    alerts: new AlertSettings(
        customerThreat: new AlertSetting(phrases: $threatPhrases),   // from your Tresic contact
        upsetCustomer: new AlertSetting(phrases: $upsetPhrases),
    ),
    companyId: $savedCompanyId,                                      // null the first time; store $customer->companyId
    mfaOff: true,                                                    // the company has an integration user
));
$team = $customer->teams[0];

$admin->accounts->addBaseUser($customer, new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz'), $team, '2101');
$admin->accounts->addBaseManager($customer, new PersonSpec('dana.cho@example.com', 'Dana', 'Cho'), [$team], line: '2001');
$admin->accounts->activateAlerts($customer);   // once each team has a manager in its alert groups
```

- **Phrase lists come from you.** The SDK holds none; ask your Tresic contact for them. A customer
  can be created without them: Low Sentiment and every group are created, `$customer->pending` lists
  `"customer_threat"` and `"upset_customer"`, and `setAlerts` creates those alerts when the lists arrive.
- **Safe to re-run.** Every helper finds what exists before it writes; a second run with the same
  input writes nothing. A company is never adopted by its name alone: pass `companyId` from the
  first run. Without it, a same-named company is used only when its primary contact email is
  `admin.email`; otherwise `ConflictError` (`$errorCode` `company_name_conflict`) is thrown before
  anything is written.
- **A `Customer` is a snapshot.** Every helper that takes one re-reads the layout from its company
  id, so a `Customer` you hold from before an `addTeam` or `setConnector` is never out of date.
  Results are read-only objects; call `getCustomer($companyId)` for the current layout.
- **Stops are reported.** A helper that fails part-way throws `AccountError` with `$step`,
  `$result` (so far) and the cause (`cause()` or `getPrevious()`). Run it again with the same input
  to continue; `changeLicense` and `moveUser` also recognise a person they left part-way. A
  connector that does not become active stops `createCustomer`, `addTeam` and `setConnector` at the
  end, once everything else is built: `$step` is `"connectors"` and the cause is
  `ConnectorTimeoutError` or `ConnectorError` (with `$stateReason`).
- **Existing people keep their license.** `addBaseUser`, `addBaseManager` and `addIntegrationUser`
  refuse (`InvalidRequestError`, before any write) a person already set up with another license; use
  `changeLicense`.
- **Alerts start switched off.** `activateAlerts` switches them on for every team. A team does not need a manager: its alerts then show in the app only, and the result lists it.
- **Alert email is off** for every person the helpers create, managers included. People switch it
  on in their own settings.
- **Insights Hub "monitor all numbers" stays off.** The helpers never switch it on and switch it off
  where they find it on.
- **Cost on a large customer.** Each helper reads the customer's layout once per call (three lists per team plus the locations), and the people of every team for the helpers that work on people. One `addBaseUser` on a 10-team customer is about 65 requests; the cost grows with the number of teams and people. Run a batch of helpers in one process, one after another.
- **One process at a time per customer.** Every list (lines, group membership, products) is read, merged and written back, so do not run helpers for the same customer from several processes at the same time: the later write would replace the earlier one.
- **Invitations go last.** People are created without one; it is emailed once their products,
  groups and lines are in place (`invite: false` holds it back; `sendInvitations` sends it later).
- **Connectors.** `new ConnectorSpec($type, $config, name: null, timeout: 600)` takes the phone
  platform as the API names it and that platform's own settings; `ConnectorSpec::netsapiens($apiUrl,
  $domain, $apiKey)` is the shortcut for the documented one. Give the key in full each time: it is
  sent when a connector is created or repaired and is never kept, logged or shown. Any setting whose
  name contains key, secret, token, password, passwd, pwd, credential or auth is hidden at any depth
  in `var_dump`, `print_r`, `var_export`, `json_encode`, a string cast, `serialize` and exception
  messages and traces; `$spec->config()` returns the real values for sending. A new connector is
  checked every 10 seconds until it settles; its status is recorded on the team (`connectorStatus`,
  `connectorStateReason`). A re-run with a corrected key repairs a connector in `error`; it never
  creates a second one.

| Helper | Does | Returns |
|---|---|---|
| `createCustomer($spec)` | Company with all three products, SSO domain claim (optional), first team and Management, connector on each (if given), groups, alerts (switched off), Insights Hub | `Customer` |
| `getCustomer($companyId)` | Reads the layout back; a layout it does not recognise is listed in `pending` | `Customer` |
| `addTeam($customer, $team, $connector, alerts: null)` | A further team with its connector, groups, alerts (copying the first team's phrases and levels unless `alerts` sets them) and Insights Hub | `Team` |
| `setAlerts($customer, $alerts, team: null)` | Phrases and sentiment levels on one team or all; `null` keeps what is there; alerts keep their on or off state | rule ids changed |
| `setConnector($customer, $connector, team: null)` | Attaches a phone system to the named team, or the first team and Management; refuses where an active one exists | `list<Team>` |
| `addBaseUser($customer, $person, $team, $line, invite: true)` | After Call, their line on the team's connector, First Alert and Insights Hub lists and the team's managers | `Member` |
| `addBaseManager($customer, $person, $teams, line: null, companyReports: false, invite: true)` | All three products on each team and Management, own line at Management, the teams' lines and groups; `companyReports: true` adds the company-wide reports group | `Member` |
| `addIntegrationUser($customer, $person, invite: true)` | A data-reading user across every team: password sign-in, tagged `department: "integration"`, every line | `Member` |
| `changeLicense($customer, $userId, $to, teams: null, line: null)` | `"base_manager"` or `"base_user"`, moving their own line between the team and Management | `Member` |
| `moveUser($customer, $userId, $fromTeam, $toTeam)` | Moves a Base User's membership and line, or swaps one of a manager's teams; call history stays with the old team | `Member` |
| `changeLine($customer, $userId, $old, $new)` | A Base User's line: their mapping and the team's lists (a line another Base User still holds stays listed). A manager's own line at Management only | `Member` |
| `removeUser($customer, $userId, keepLines: false)` | Clears groups and lines, then deactivates; `notes` names teams left with no manager in an alert group (alerts are not changed) | `RemovalSummary` |
| `activateAlerts($customer, team: null)` | Switches alerts on for every team. `switchedOn` (rule ids) and `noManager` (teams whose alert groups have no manager, so their alerts show in the app only) | `AlertActivation` |
| `sendInvitations($customer, userIds: null)` | Sends invitations not yet sent or expired; re-sends to `userIds` | user ids |
| `listMembers($customer, license: null, team: null)` | Everyone, with license (`base_user`, `base_manager`, `integration`, `other`), teams and lines | `list<Member>` |
| `licenseReport($customer)` | People by license and the number of teams (Management not counted) | `LicenseReport` |
| `syncLines($customer, dryRun: false)` | Makes every line list match the people. Someone with After Call and one line who reads back as `other` keeps their line and is listed under `other` | `LineSyncReport` |
| `offboardCustomer($customer, deactivateCompany: true)` | Pauses webhooks, stops every connector, deactivates integration users and the company | `OffboardSummary` |

Every helper that takes `$customer` also takes a company id. `$team` is a `Team`, its location id or
its name. Lines need an **active** connector (a connector that reports `connected` is running too): a
refused mapping throws `AccountError` whose cause is `ExtensionMappingError`, and no invitation is
sent. An extension belongs to one location only: a clash throws `ConflictError` with the message
"Extension is already monitored at another location." Companies, locations and people are never
deleted; deactivate them. Connectors are stopped, not deleted.

## Conversation layer: `$ic->conversations` (user login)

Sign in as the person. The platform decides what each call returns: a Base User gets their own
calls, a Base Manager their teams'.

```php
$me = new Client(email: getenv('IC_DATA_EMAIL'), password: getenv('IC_DATA_PASSWORD'));

foreach ($me->conversations->calls() as $brief) {       // today, newest first
    echo $brief, "\n";                                   // CallBrief(id='…', when='…'): no content
}
$history = $me->conversations->callerHistory('5555550142', limit: 5);
$detail  = $me->conversations->brief($callId);          // summary, key points, tasks, sentiment, topics, alerts
$tasks   = $me->conversations->openTasks();
$board   = $me->conversations->teamView($teamId);       // for a manager: counts, alerts, open tasks, briefs
```

| Helper | Returns | Limits |
|---|---|---|
| `me()`, `teams()` | Who is signed in and the teams they can see. `me()->lines` is `null`: the API gives a user login no way to read its own lines | |
| `calls(day:, since:, until:, team:, number:, search:, limit: 50)` | `list<CallBrief>`, newest first; default today | window at most 31 days, `limit` at most 200 |
| `brief($callId)` | One `CallBrief` with key points, tasks, topics and the alerts it raised (read from one page of that day's alerts, so a day with more than 100 alerts can miss some) | no transcript, no recording |
| `transcript($callId)` | The transcript of one call | one call per request |
| `recordingLink($callId)` | A `RecordingLink` that expires; the SDK never downloads the audio | |
| `callerHistory($number, limit: 10)` | Recent briefs for one caller (last 31 days) | `limit` at most 50 |
| `openTasks(due:, team:)` | Open tasks with the id of the call each came from | up to 200 |
| `alerts(since:, until:, team:, limit: 50)` | `list<AlertBrief>` on this person's teams. `status:` throws `InvalidRequestError` and `holder` is `null`: the API has no alert status or holder yet | as `calls` |
| `alert($alertId)` | One alert with its call brief | |
| `teamView($team, day:, since:, until:)` | Counts, alerts, open tasks and briefs for one team | as `calls` |
| `topics(since:, until:, team:)` | Topic volumes and rising topics (default last 7 days) | needs Insights Hub access |
| `reference($callOrAlert)` | The id and its page in the app, to pass to another system in place of content | |
| `parseFirstAlertEvent($payload)` | A `FirstAlertEvent` | |

- **Caller numbers are masked** to their last four digits (`***0142`) unless the client was created
  with `maskNumbers: false`, also where a run of five or more digits appears in a name. Extensions
  are shown as they are.
- **Links**: `CallBrief::$link`, `AlertBrief::$link` and `reference()` give the page in the app,
  `<app>/after-call-copilot/calls/<id>` or `<app>/first-alert-copilot/alerts/<id>`; they carry only the id.
- `<app>` is `https://app.intelligence.cloud` unless you pass your own address:
  `new Client(..., appUrl: 'https://...')` (https only).
- **Limits are checked before any request**: a longer window, a larger limit, `number` with
  `search`, or a date without a time zone throws `InvalidRequestError`. `day:` takes `YYYY-MM-DD`
  (or a `DateTimeInterface`); "today" and `day:` are midnight to midnight in PHP's default time zone
  (`date_default_timezone_get()`), with that date's own offset, daylight saving included. `since:`
  and `until:` take a `DateTimeInterface` or an RFC 3339 string with an offset.
- **Nothing is logged.** The debug form (`var_dump`, `print_r`) and string form of a brief show its
  id and time only. Keep summaries, names and numbers out of your own logs too.
- An administrator login throws `WrongLoginError`. There is no helper that walks every call; for a
  bounded daily job use `$ic->intelligence->iterCalls`. Weekly reports have no API endpoint, so
  there is no helper for them; webhook deliveries are unsigned, so there is nothing to verify.

## Quick start: conversation intelligence

```php
$intel = $data->intelligence;
$intel->requireFrontline();

// One page of calls with a phone number in any format (partial digits match too).
$page = $intel->searchCalls(phone: '+1 (555) 555-0142', dateFrom: new DateTimeImmutable('-30 days'));
echo $page->total;
foreach ($page as $call) {
    echo $call['call_date'], ' ', $call['sentiment_label'], ' ', $call['top_highlight'], "\n";
}

// Every negative call this week, across all pages.
foreach ($intel->iterCalls(sentiment: 'negative', dateFrom: new DateTimeImmutable('monday this week')) as $call) {
    // …
}

$call  = $intel->getCall($callId);            // summary, analysis, sentiment, tasks
$lines = $intel->getTranscript($callId);      // [{time, speaker: "Speaker 1", name, text}, …]
$rec   = $intel->getRecordingUrl($callId);    // RecordingLink {url, expiresAt} or null

$alerts = $intel->searchAlerts(alertName: 'Customer Threat', dateFrom: new DateTimeImmutable('-1 day'));
$alert  = $intel->getAlert($alertId, withCall: true);       // the call under 'call'

$tasks = $intel->listTasks(status: 'overdue', todayStart: '2026-11-02T00:00:00-06:00');
$dash  = $intel->getInsightsDashboard(new DateTimeImmutable('-7 days'), new DateTimeImmutable());
```

### Recordings

`getRecordingUrl()` returns only the link and its expiry. The link is a signed HTTPS URL to a WAV
file. Fetch it with **no** Authorization header; Range requests work. It is valid for 120 minutes,
so ask for a fresh one when you need it. Anyone holding it can download the audio: treat it as a
secret and never log it.

### Calls and alerts as they happen

New calls arrive on the After Call webhook and alerts arrive on the First Alert webhook as they fire
(see [Webhooks](#webhooks)). Don't poll the API for new data: read it when a person asks for
something or when a webhook tells you to fetch details, and run scheduled jobs (exports, digests)
at most once a day over a bounded date window.

## Rules the SDK applies for you

- **Filters:** list methods accept only the filters the API supports. The API ignores unknown
  parameters silently, so the SDK refuses them before sending (`InvalidRequestError`; `FilterError` is its old name and still catches it). Enums and ranges are
  checked; dates must be full timestamps; `numbers` takes up to 25 entries and strips formatting
  (a North American number is sent as its last 10 digits: `+1 555-555-0142` becomes `5555550142`);
  `location_id` lists take up to 50 ids.
- **Full-replacement writes** (group members, a user's groups, locations and number mappings,
  First Alert monitored numbers, Insights Hub numbers and groups, company and location products,
  rule groups) have `add…` / `remove…` / `set…` helpers that read, merge and write. The First Alert
  helpers always resend the webhook URL so it is not cleared; `saveFirstAlertConfig` refuses a body
  without `webhook_url`.
- **User create** always sends an `Idempotency-Key`, a new UUID unless you pass one, reused on
  retries. If the create returns 422 but left the user behind, the SDK finds the user by email and
  applies `location_ids`.
- **Connectors:** `createConnector` and `reactivateConnector` wait until the connector is running (`active` or `connected`), `deactivateConnector`
  waits for `inactive`, checking every 10 seconds for up to 10 minutes (`connectorTimeout` on the
  client, `$timeout` per call; `wait: false` returns at once). `error` throws `ConnectorError` with
  `$stateReason`; no final status in time throws `ConnectorTimeoutError`.
- **Responses** carry only the fields in the published reference. Anything else is dropped. The
  one-time sign-in link a user create can return is never passed through or logged.
- **Test endpoints** (connector dry run, webhook tests) report only success and the HTTP status.
- **Retries:** 429 is retried up to 3 times, honouring `Retry-After` up to 60 seconds (a longer
  `Retry-After` throws `RateLimitError` with `$retryAfter` at once). 5xx is retried up to 3 times,
  with backoff and jitter, for GET, PATCH, PUT, DELETE and user create; never for other creates.

## Filters and paging

Low-level list methods take filters by their API names, exactly as in the reference:

```php
$page = $admin->users->listCompanyUsers($companyId, ['status' => 'active', 'limit' => 100]);
$next = $admin->users->listCompanyUsers($companyId, ['status' => 'active', 'limit' => 100, 'cursor' => $page->nextCursor]);

foreach ($admin->users->iterCompanyUsers($companyId, ['status' => 'active']) as $user) {
    echo $user['email'], "\n";
}
```

A `Page` has `items` (records with the `type`/`attributes` wrapper removed), `hasMore`,
`nextCursor`, `total`, `summary` (call, alert and task totals for the whole filter) and `raw`. It is
iterable and countable. Every list method has an `iter…` twin that follows cursors 100 at a time.
Single reads and writes return the response body as documented; `Client::unwrap($body)` returns the
record inside.

Default windows: calls, alerts and topic calls start at 00:00 UTC seven days ago. Tasks have no
default window. The Insights Hub dashboard needs `start` and `end`.

## Errors

Every error extends `IntelligenceCloud\Exception\IntelligenceCloudError`.

An API error's text is `HTTP <status> <code> (request_id <id>)` plus text the SDK wrote itself; the
server's own message is never in it (it is on `$e->serverMessage`, which can contain numbers or
names: don't log it). Log status, code and request_id, not exception text or response bodies.

| Class | When |
|---|---|
| `ApiError` | Any error response: `$status`, `$errorCode` (normalised from the API's error shapes), `$requestId`, `$operationId`. |
| `AuthError` | 401 after one renewal, or a refused sign-in. |
| `MfaRequiredError` | The integration user has MFA on. |
| `PasswordExpiredError` | The integration user's password has expired (an `AuthError`). |
| `NotFoundError` | 404. Also returned for records outside your login's scope: treat them as absent. |
| `ConflictError` | 409: duplicate name or email, already active or inactive. For an extension already monitored at another location the text says "Extension is already monitored at another location." and `$extensions` lists the extensions. `createCustomer` throws it with `$errorCode` `company_name_conflict` for a same-named company with another primary contact. |
| `ValidationError` | 400 or 422. |
| `RateLimitError` | 429 after retries; `$retryAfter` in seconds. |
| `InvalidRequestError` | Bad input, refused by the SDK before sending: an unsupported filter or field, a bad value, a window or limit over the maximum. `FilterError` is the old name, an alias of the same class. |
| `ConnectorError` | A connector ended in `error`: `$stateReason`, `$connectorStatus`, `$connectorId`, `$statusMessage`. |
| `ConnectorTimeoutError` | A connector did not settle in time (a `ConnectorError`). |
| `ExtensionMappingError` | A helper could not map a user's numbers: `$userId`, `cause()`. Nothing after it was changed. The cause of an `AccountError`. |
| `AccountError` | An account helper stopped part-way: `$step`, `$result` (so far), `cause()`. Run it again to continue. |
| `WrongLoginError` | An account helper with a user login, or a conversation helper with an administrator login: `$role`, `$needed`; the message says which login to use. |
| `FrontlineRequiredError` | `$ic->intelligence` was used with an admin login. |
| `WebhookPayloadError` | The webhook body is not a JSON object, or is a malformed After Call event or a First Alert event without an alert id. |
| `PayloadTooLargeError` | The webhook body is over `Webhooks::MAX_EVENT_BYTES` (256 KB); answer 413. |

```php
use IntelligenceCloud\Exception\{ConflictError, NotFoundError, ValidationError};

try {
    $admin->users->setNumbers($companyId, $userId, $connectorId, ['2101']);
} catch (ConflictError $e) {
    // Release $e->extensions at the other location first.
} catch (ValidationError $e) {
    // e.g. the connector is not active yet
} catch (NotFoundError $e) {
    // the user or connector is gone, or not yours
}
```

Quote `$e->requestId` when you contact support.

## Webhooks

Webhooks are how your integration hears about new calls and alerts: the After Call webhook for every
call, the First Alert webhook for each alert as it fires. Subscribe to them; don't poll the API for
new data.

### Configure (admin)

The After Call webhook sends one event per call (`type: end_of_call_summary`) to one HTTPS URL per
location, for **every call at the location**.

```php
$admin->intelligence->setAfterCallWebhook($locationId, 'https://hooks.example.com/ic/' . getenv('IC_WEBHOOK_TOKEN') . '/after-call');
$result = $admin->intelligence->testAfterCallWebhook($locationId);   // WebhookTestResult {success, httpStatus}
```

There is no delete: pause with `setAfterCallWebhook($locationId, $url, enabled: false)`.

The First Alert webhook is set in the location's First Alert configuration, keeping the monitored
numbers (read-merge-write):

```php
$admin->intelligence->setFirstAlertWebhook($locationId, 'https://hooks.example.com/ic/' . getenv('IC_ALERT_WEBHOOK_TOKEN') . '/alerts');
$result = $admin->intelligence->testFirstAlertWebhook($locationId);  // WebhookTestResult {success, httpStatus}
```

### Receive

- **HTTPS, with a long, unguessable path token** from the environment (`IC_WEBHOOK_TOKEN`, at least
  32 characters; make one with `php -r "echo bin2hex(random_bytes(32));"`), compared in constant
  time (`hash_equals`). Deliveries are not signed, so the URL is the secret. Keep it out of logs:
  redact the path in your web server, proxy, load balancer and APM.
- **Answer 2xx within 2 seconds**, then process asynchronously. Redirects count as failures.
- **Answer 2xx to event types you don't handle** (`parseAfterCallEvent` returns an `UnknownEvent`).
  Answer 400 only for a body that isn't a JSON object, 413 for one over 256 KB.
- **Deliveries repeat** (retries, calls with several legs). Store the call id first, then process:
  upsert on `call.id`, and when an id repeats re-read the call.
- **Treat an event as a notification.** Before you write anything from it into another system, read
  `$ic->intelligence->getCall($event->callId)` with your frontline integration user and use that.
- **Run a once-a-day catch-up** over the last 48 hours with `iterCalls()`, skipping ids you've
  handled. A delivery is dropped after three attempts and there is no replay (see
  `examples/nightly_catch_up.php`). The catch-up sees only calls on lines mapped to its user: map
  every line the location captures.
- Test locally by posting `examples/after-call-sample.json` to your receiver.

Plain PHP (`examples/webhook_receiver.php`):

```php
use IntelligenceCloud\Exception\{PayloadTooLargeError, WebhookPayloadError};
use IntelligenceCloud\Webhook\{Deduplicator, PdoDedupStore, UnknownEvent, Webhooks};

$token = (string) getenv('IC_WEBHOOK_TOKEN');       // at least 32 characters
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if (strlen($token) < 32 || !hash_equals('/ic/' . $token . '/after-call', $path)) {   // constant time
    http_response_code(404);
    exit;
}
try {
    $event = Webhooks::parseAfterCallEvent((string) file_get_contents('php://input', false, null, 0, Webhooks::MAX_EVENT_BYTES + 1));
} catch (PayloadTooLargeError) {
    http_response_code(413);
    exit;
} catch (WebhookPayloadError) {
    http_response_code(400);
    exit;
}
if ($event instanceof UnknownEvent || $event->isTest) {
    http_response_code(204);
    exit;
}
// The shared store keeps the call ids for every worker and across restarts; your worker reads them.
$dedup = new Deduplicator(new PdoDedupStore(new PDO(getenv('IC_QUEUE_DSN')), 'ic_after_call_queue'));
$dedup->isDuplicate($event);                        // stores the id the first time; a repeat is dropped
http_response_code(204);
```

Laravel (`examples/laravel/AfterCallWebhookController.php`):

```php
// routes/api.php
Route::post('/ic/{token}/after-call', AfterCallWebhookController::class);

// app/Http/Controllers/AfterCallWebhookController.php
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use IntelligenceCloud\Exception\{PayloadTooLargeError, WebhookPayloadError};
use IntelligenceCloud\Webhook\{UnknownEvent, Webhooks};

class AfterCallWebhookController
{
    public function __invoke(Request $request, string $token)
    {
        // services.intelligence_cloud.webhook_token = env('IC_WEBHOOK_TOKEN'), at least 32 characters
        if (!hash_equals((string) config('services.intelligence_cloud.webhook_token'), $token)) {
            return response('', 404);
        }
        try {
            $event = Webhooks::parseAfterCallEvent($request->getContent());
        } catch (PayloadTooLargeError) {
            return response('', 413);
        } catch (WebhookPayloadError) {
            return response('', 400);
        }
        if ($event instanceof UnknownEvent) {
            return response('', 204);
        }
        // Cache::add is atomic: true only for the first delivery of this call id.
        if (!$event->isTest && Cache::add('ic:after-call:' . $event->callId, 1, now()->addDays(2))) {
            ProcessAfterCallEvent::dispatch($event->callId);   // the call id only; the job reads the call
        }
        return response('', 204);
    }
}
```

`Deduplicator::isDuplicate($eventOrId)` returns true for a repeat and records a first sighting (the
same name and meaning in every Intelligence Cloud SDK; `isNew` is its deprecated opposite).
`PdoDedupStore` keeps the ids in a database table shared by every worker.

`AfterCallEvent` has `callId`, `locationId`, `timestamp`, `isTest`, `call`, `summary`, `location`,
`raw`, and `callType()`, `callerNumber()`, `calleeNumber()`, `durationSeconds()`, `summaryText()`,
`sentiment()`.

### Receive First Alert

The First Alert webhook posts the alert that fired: the alert id, the rule, the location, the call
and the time. Read only the alert id, answer 2xx at once, then fetch the alert and its call with a
frontline integration user in Manager Alerts (`examples/first_alert_webhook_receiver.php`):

```php
$alertId = alertIdFrom((string) file_get_contents('php://input', false, null, 0, 65536));  // see the example
if ($alertId === null) {
    http_response_code(204);                       // nothing this receiver handles
    exit;
}
$repeat = $alertDedup->isDuplicate($alertId);      // a second Deduplicator over a shared store, keyed on the alert id
http_response_code(204);
fastcgi_finish_request();                          // answer now, work afterwards (PHP-FPM)

if (!$repeat) {
    $alert = $data->intelligence->getAlert($alertId, withCall: true);   // null when not visible
    if ($alert !== null) {
        pageOnCallManager($alert['id'], $alert['call_id']);             // ids only; never log the summary
    }
}
```

If your receiver was unavailable, read the window you missed once and skip alerts you have already
handled. Alerts are dated by their call, so start the window 30 minutes before the receiver went down:

```php
foreach ($data->intelligence->iterAlerts(dateFrom: $wentDown->modify('-30 minutes'), dateTo: $cameBack) as $alert) {
    if (!$alertDedup->isDuplicate($alert['id'])) {
        handleAlert($alert['id']);
    }
}
```

## Method list

Every API operation is a method named after its `operationId`, grouped by reference section. Path
ids come first, then the request body as an array with the field names from the reference, then
filters as an array.

| Namespace | Methods |
|---|---|
| `$ic->resellers` | `getResellerBranding`, `updateResellerBranding`, `getResellerSmtpSettings`, `saveResellerSmtpSettings`, `deleteResellerSmtpSettings` |
| `$ic->companies` | `listCompanies` / `iterCompanies`, `createCompany`, `getCompaniesMfaSummary`, `getCompany`, `updateCompany`, `deactivateCompany`, `reactivateCompany`, `getCompanyBranding`, `updateCompanyBranding`; helpers `addProducts`, `removeProducts`, `findCompanies`, `findCompany` |
| `$ic->sso` | `listCompanyDomains`, `claimCompanyDomain`, `removeCompanyDomain`, `listDomainVerifications`, `verifyDomain`, `getIdentityProvider`, `connectIdentityProvider`, `disconnectIdentityProvider`, `testIdentityProvider` |
| `$ic->products` | `listProducts`, `listCompanyProducts`, `listUserProducts`, `enableUserProduct`, `disableUserProduct` |
| `$ic->locations` | `listVerticals`, `listCompanyLocations` / `iterCompanyLocations`, `createLocation`, `getLocation`, `updateLocation`, `deactivateLocation`, `reactivateLocation`; helpers `addProducts`, `removeProducts`, `findLocation` |
| `$ic->groups` | `listUserGroups` / `iterUserGroups`, `createUserGroup`, `getUserGroup`, `updateUserGroup`, `deleteUserGroup`, `getUserGroupMembership`, `setUserGroupMembership`; helpers `addMembers`, `removeMembers`, `addUserToGroups`, `removeUserFromGroups`, `userGroupIds`, `findGroup` |
| `$ic->connectors` | `listConnectorTypes`, `testConnector`, `listLocationConnectors` / `iterLocationConnectors`, `createConnector`, `getConnector`, `updateConnector`, `deactivateConnector`, `reactivateConnector`, `listCompanyConnectors` / `iterCompanyConnectors`; helpers `waitForStatus`, `findConnector` |
| `$ic->firstAlert` | `listAlertRules` / `iterAlertRules`, `createAlertRule`, `getAlertRule`, `updateAlertRule`, `deleteAlertRule`, `duplicateAlertRule`, `getFirstAlertConfig`, `saveFirstAlertConfig`, `testFirstAlertWebhook`, `getAlertNotificationPreferences`, `setAlertEmailPreferences`, `setAlertDigestPreferences`; helpers `addMonitoredNumbers`, `removeMonitoredNumbers`, `setMonitoredNumbers`, `addRuleGroups`, `removeRuleGroups`, `findRule` |
| `$ic->insightsHub` | `getInsightsHubSetup`, `saveInsightsHubSetup`, `updateInsightsHubSetup`, `getInsightsHubConfig`, `updateInsightsHubConfig`, `getUserInsightsHubAccess`; helpers `addNumbers`, `removeNumbers`, `setNumbers`, `addGroups`, `removeGroups` |
| `$ic->users` | `listCompanyUsers` / `iterCompanyUsers`, `createCompanyUser`, `getCompanyUser`, `updateCompanyUser`, `deactivateCompanyUser`, `reactivateCompanyUser`, `resendInvitation`, `resetPassword`, `getUserNumberMappings`, `setUserNumberMappings`, `listLocationUsers` / `iterLocationUsers`, `getLocationUser`; helpers `findUserByEmail`, `addLocations`, `removeLocations`, `userNumbers`, `addNumbers`, `removeNumbers`, `setNumbers` |
| `$ic->afterCallSettings` | `getUserAfterCallSettings`, `updateUserAfterCallSettings` |
| `$ic->account` | `getMe`, `listVisibleLocations` / `iterVisibleLocations` |
| `$ic->calls` | `listCalls` / `iterCalls`, `getCall`, `getCallTranscript` |
| `$ic->alerts` | `listAlerts` / `iterAlerts`, `getAlertsDashboard` |
| `$ic->tasks` | `listTasks` / `iterTasks` |
| `$ic->insights` | `getInsightsDashboard`, `listTopicCalls` / `iterTopicCalls` |
| `$ic->webhooks` | `getAfterCallWebhook`, `saveAfterCallWebhook`, `testAfterCallWebhook` |
| `$ic->intelligence` | `whoami`, `requireFrontline`, `searchCalls` / `iterCalls`, `getCall`, `getTranscript`, `getRecordingUrl`, `searchAlerts` / `iterAlerts`, `getAlert($alertId, withCall: false)`, `getAlertsDashboard`, `listTasks` / `iterTasks`, `getInsightsDashboard`, `listTopicCalls` / `iterTopicCalls`, `getAfterCallWebhook`, `setAfterCallWebhook`, `testAfterCallWebhook`, `getFirstAlertWebhook`, `setFirstAlertWebhook`, `testFirstAlertWebhook` |
| `$ic->accounts` | see [Account layer](#account-layer-ic-accounts-admin): `createCustomer`, `getCustomer`, `addTeam`, `setAlerts`, `setConnector`, `addBaseUser`, `addBaseManager`, `addIntegrationUser`, `changeLicense`, `moveUser`, `changeLine`, `removeUser`, `activateAlerts`, `sendInvitations`, `listMembers`, `licenseReport`, `syncLines`, `offboardCustomer` |
| `$ic->conversations` | see [Conversation layer](#conversation-layer-ic-conversations-user-login): `me`, `teams`, `calls`, `brief`, `transcript`, `recordingLink`, `callerHistory`, `openTasks`, `alerts`, `alert`, `teamView`, `topics`, `reference`, `parseFirstAlertEvent` |
| `$ic` | `logout`, `close`, `call($operationId, $path, $query, $body)`, `Client::unwrap($body)` |

Also: `Webhooks::parseAfterCallEvent`, `Webhooks::parseFirstAlertEvent`, `FirstAlertEvent`, `UnknownEvent`, `Deduplicator`, `DedupStore`,
`InMemoryDedupStore`, `PdoDedupStore`, `Page`, the error classes, and the account-layer value objects in
`IntelligenceCloud\Accounts` (`CustomerSpec`, `TeamSpec`, `ConnectorSpec`, `PersonSpec`, `AlertSetting`,
`AlertSettings`, `Customer`, `Team`, `Member`, …) and the conversation-layer ones in
`IntelligenceCloud\Conversations` (`CallBrief`, `AlertBrief`, `TaskBrief`, `Reference`, …).

The `$ic->intelligence` search helpers take named arguments:
`searchCalls(phone:, text:, dateFrom:, dateTo:, status:, sentiment:, hasOpenTasks:, multiLeg:, locationIds:, companyId:, limit:, cursor:)`
and `searchAlerts(alertName:, numbers:, text:, sentiment:, dateFrom:, dateTo:, locationIds:, topic:, companyId:, limit:, cursor:)`.
`phone` and `text` both map to the API's one search field: pass one or the other.

## Examples

| File | What |
|---|---|
| `examples/create_customer.php` | Create a customer, add a Base User and a Base Manager, switch the alerts on (dry run unless `--apply`) |
| `examples/manage_people.php` | Change a license, move a person, change a line, remove a person, check the lines |
| `examples/my_day.php` | A person's day: today's call briefs, open tasks and alerts, with masked numbers and no content in logs |
| `examples/search_calls.php` | Calls, transcript, recording link (prints counts and ids only) |
| `examples/webhook_receiver.php` | Plain PHP After Call receiver |
| `examples/first_alert_webhook_receiver.php` | Plain PHP First Alert receiver that fetches each alert and its call |
| `examples/laravel/AfterCallWebhookController.php` | Laravel receiver |
| `examples/nightly_catch_up.php` | Once-a-day catch-up over the last 48 hours |
| `examples/after-call-sample.json` | A sample After Call event to post to your receiver locally |

The admin examples read `IC_ADMIN_EMAIL` and `IC_ADMIN_PASSWORD`; the frontline examples (and `my_day.php`, which is the person's own login) read
`IC_DATA_EMAIL` and `IC_DATA_PASSWORD`. The receivers read `IC_WEBHOOK_TOKEN` /
`IC_ALERT_WEBHOOK_TOKEN` (at least 32 characters) and `IC_QUEUE_DSN` (a PDO DSN for the shared
store).

## License

Intelligence Cloud SDK Licence. Copyright (c) 2026 Creo Solutions, Inc. d/b/a Tresic. Partners, their customers and contractors working for either may use, copy, modify and distribute the SDK solely to access Intelligence Cloud. Use of the API is governed by the Intelligence Cloud API and SDK Terms (https://docs.intelligence.cloud/terms/api) and your agreement with Tresic or your provider. Provided as is. See `LICENSE`.
