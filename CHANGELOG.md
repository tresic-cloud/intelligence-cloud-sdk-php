# Changelog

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
