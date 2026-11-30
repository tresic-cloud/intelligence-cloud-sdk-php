<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
use IntelligenceCloud\Internal\CanonicalJson;
use IntelligenceCloud\Internal\Dates;
use IntelligenceCloud\Internal\Ids;
use IntelligenceCloud\Internal\Projector;
use IntelligenceCloud\Internal\SpecTables;

/**
 * Receiver helpers for the After Call webhook.
 *
 * Deliveries are not signed: use a long, unguessable HTTPS URL and treat it as a secret.
 * Answer 2xx within 2 seconds and do the work afterwards. Redirects count as failures.
 * Treat an event as a notification: confirm it with getCall($event->callId) before you write
 * anything from it into another system. The same call can arrive more than once: upsert on call.id.
 */
final class Webhooks
{
    /** Largest body parseAfterCallEvent accepts by default (256 KB). Answer 413 above it. */
    public const MAX_EVENT_BYTES = 262144;

    /**
     * Parse and check an After Call delivery. Fields outside the published schema are dropped.
     *
     * Returns UnknownEvent for any other event type (answer 2xx and ignore it). Throws
     * PayloadTooLargeError for a body over $maxBytes (answer 413) and WebhookPayloadError for a
     * body that is not a JSON object or a malformed After Call event (answer 400).
     *
     * @param string|array<string,mixed> $body the raw request body, or the decoded JSON
     */
    public static function parseAfterCallEvent(string|array $body, int $maxBytes = self::MAX_EVENT_BYTES): AfterCallEvent|UnknownEvent
    {
        [$assoc, $tree] = self::load($body, $maxBytes);
        return self::afterCall($assoc, $tree);
    }

    /**
     * @param array<string,mixed> $body
     */
    private static function afterCall(array $body, mixed $tree): AfterCallEvent|UnknownEvent
    {
        if (($body['type'] ?? null) !== 'end_of_call_summary') {
            $type = $body['type'] ?? null;
            $version = $body['version'] ?? null;
            return new UnknownEvent(is_string($type) ? $type : null, is_string($version) ? $version : null, $body, CanonicalJson::serialize($tree));
        }
        $p = Projector::project($body, SpecTables::WEBHOOKS['afterCallSummary']);
        // A field the published event marks required that is missing, or has the wrong JSON type, is refused.
        foreach (['version' => 'string', 'type' => 'string', 'is_test' => 'boolean', 'location_id' => 'string', 'timestamp' => 'string', 'call' => 'object', 'location' => 'object'] as $k => $t) {
            self::requireType($p, $k, $t, 'event');
        }
        $call = $p['call'];
        foreach (['id' => 'string', 'call_type' => 'string', 'duration_seconds' => 'integer', 'call_date' => 'string'] as $k => $t) {
            self::requireType($call, $k, $t, 'call');
        }
        foreach ([['call.id', $call['id']], ['location_id', $p['location_id']]] as [$name, $value]) {
            if (!Ids::isPlain($value)) {
                throw new WebhookPayloadError(sprintf("The event's %s is not an id of letters, digits, '-' and '_' (at most 128 characters).", $name));
            }
        }
        $canonical = CanonicalJson::serialize(CanonicalJson::project($tree, SpecTables::WEBHOOKS['afterCallSummary']));
        return new AfterCallEvent(
            version: (string) ($p['version'] ?? ''),
            type: 'end_of_call_summary',
            isTest: (bool) ($p['is_test'] ?? false),
            locationId: $p['location_id'],
            timestamp: $p['timestamp'],
            callId: $call['id'],
            call: $call,
            summary: isset($p['summary']) && is_array($p['summary']) ? $p['summary'] : null,
            location: isset($p['location']) && is_array($p['location']) ? $p['location'] : [],
            raw: $p,
            canonical: $canonical,
        );
    }

    /** @param array<string,mixed> $where */
    private static function requireType(array $where, string $key, string $type, string $name): void
    {
        $v = $where[$key] ?? null;
        $ok = match ($type) {
            'string' => is_string($v),
            'boolean' => is_bool($v),
            'integer' => is_int($v) || (is_float($v) && is_finite($v) && floor($v) === $v),
            'object' => is_array($v) && ($v === [] || !array_is_list($v)),
            default => false,
        };
        if (!array_key_exists($key, $where) || !$ok) {
            throw new WebhookPayloadError(sprintf('%s.%s is missing or is not a JSON %s.', $name, $key, $type));
        }
    }

    /**
     * Parse a First Alert delivery into a FirstAlertEvent. Throws PayloadTooLargeError (answer 413)
     * above $maxBytes and WebhookPayloadError (answer 400) for a body that is not a JSON object or
     * carries no alert id.
     *
     * @param string|array<string,mixed> $body the raw request body, or the decoded JSON
     */
    public static function parseFirstAlertEvent(string|array $body, int $maxBytes = self::MAX_EVENT_BYTES): FirstAlertEvent
    {
        [$body, $tree] = self::load($body, $maxBytes);
        return self::firstAlert($body, $tree);
    }

    /** @param array<string,mixed> $body */
    private static function firstAlert(array $body, mixed $tree): FirstAlertEvent
    {
        $sub = static fn (string $k): array => is_array($body[$k] ?? null) && !array_is_list($body[$k]) ? $body[$k] : [];
        $alert = $sub('alert');
        $rule = $sub('rule');
        $call = $sub('call');
        $loc = $sub('location');
        // The first place that has an id decides: a top-level alert_id that is not a string is refused
        // rather than passed over for a nested one.
        if (array_key_exists('alert_id', $body)) {
            $rawId = $body['alert_id'];
        } elseif (array_key_exists('id', $alert)) {
            $rawId = $alert['id'];
        } else {
            $rawId = $body['id'] ?? null;
        }
        $alertId = is_string($rawId) ? $rawId : null; // surrounding whitespace is refused, not trimmed
        if ($alertId === null || !Ids::isPlain($alertId)) {
            throw new WebhookPayloadError("The event has no valid alert id (letters, digits, '-' and '_', at most 128 characters).");
        }
        $stamp = self::firstString($body['timestamp'] ?? null, $body['fired_at'] ?? null, $body['created_at'] ?? null, $alert['created_at'] ?? null);
        $when = null;
        if ($stamp !== null) {
            try {
                $when = (new \DateTimeImmutable($stamp))->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Exception) {
                $when = null;
            }
        }
        return new FirstAlertEvent(
            alertId: $alertId,
            rule: self::firstString(
                $body['rule_name'] ?? null,
                $rule['name'] ?? null,
                is_string($body['rule'] ?? null) ? $body['rule'] : null,
                $body['alert_name'] ?? null,
                $alert['rule_name'] ?? null,
                $alert['name'] ?? null,
            ),
            locationId: self::plainId(self::firstString($body['location_id'] ?? null, $loc['id'] ?? null, $alert['location_id'] ?? null)),
            callId: self::plainId(self::firstString($body['call_id'] ?? null, $call['id'] ?? null, $alert['call_id'] ?? null)),
            timestamp: $when,
            isTest: ($body['is_test'] ?? null) === true,
            raw: $body,
            canonical: CanonicalJson::serialize($tree),
        );
    }

    private static function firstString(mixed ...$values): ?string
    {
        foreach ($values as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        return null;
    }

    private static function plainId(?string $value): ?string
    {
        return Ids::isPlain($value) ? $value : null;
    }

    /**
     * The decoded JSON object of a delivery: raw bytes or a string (a leading BOM is ignored) or an
     * already decoded array.
     *
     * @param string|array<string,mixed> $body
     * @return array{0:array<string,mixed>,1:mixed} the object as an array, and as a tree that keeps objects apart from arrays
     */
    private static function load(string|array $body, int $maxBytes): array
    {
        if (is_string($body)) {
            if (strlen($body) > $maxBytes) {
                throw new PayloadTooLargeError(sprintf('The body is larger than %d bytes.', $maxBytes));
            }
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            $tree = CanonicalJson::decode($body); // keeps objects apart from arrays; refuses duplicate keys
            if (!$tree instanceof \stdClass) {
                throw new WebhookPayloadError('The body is not a JSON object.');
            }
            $assoc = json_decode($body, true, 65);
            return [is_array($assoc) ? $assoc : [], $tree];
        }
        if (!is_array($body) || array_is_list($body)) {
            throw new WebhookPayloadError('The body is not a JSON object.');
        }
        return [$body, CanonicalJson::fromArray($body)];
    }

    // ------------------------------------------------------------------ keys

    /**
     * True when `$event` is older than what you stored for the same key (`$stored`: the stored event, its
     * body, its raw text, or its timestamp as a DateTimeInterface or an RFC 3339 string). Compares the
     * events' own `timestamp` fields; false when either has none, and false when they are equal (the later
     * arrival wins). Use it between `seen()` and your write, so an out-of-order delivery does not overwrite
     * newer data.
     *
     * @param AfterCallEvent|FirstAlertEvent|string|array<string,mixed> $event
     */
    public static function isOlder(AfterCallEvent|FirstAlertEvent|string|array $event, mixed $stored): bool
    {
        $new = self::eventTime($event);
        $old = self::eventTime($stored);
        return $new !== null && $old !== null && $new < $old;
    }

    private static function eventTime(mixed $value): ?\DateTimeImmutable
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }
        if ($value instanceof FirstAlertEvent) {
            return $value->timestamp;
        }
        if ($value instanceof AfterCallEvent) {
            return Dates::parseTimestamp($value->timestamp);
        }
        if (is_string($value) && !str_starts_with(ltrim($value, "\xEF\xBB\xBF \t\r\n"), '{')) {
            return trim($value) === '' ? null : Dates::parseTimestamp($value);
        }
        if (!is_string($value) && !is_array($value)) {
            return null;
        }
        try {
            $ev = self::asEvent($value);
        } catch (WebhookPayloadError) {
            return null;
        }
        if ($ev instanceof AfterCallEvent) {
            return Dates::parseTimestamp($ev->timestamp);
        }
        return $ev instanceof FirstAlertEvent ? $ev->timestamp : null;
    }

    /**
     * The RFC 8785 (JSON Canonicalization Scheme) text of a JSON document: keys sorted as the RFC orders them,
     * numbers as ECMAScript writes them, only the mandatory string escapes, no whitespace. The text
     * a delivery key is hashed from, the same in every SDK. Throws WebhookPayloadError for invalid UTF-8,
     * lone surrogates, duplicate keys and numbers that are not finite.
     */
    public static function canonicalJson(string $json): string
    {
        return CanonicalJson::serialize(CanonicalJson::decode($json));
    }

    /**
     * The key to store a delivery under: the call id for an After Call event, the alert id for a First
     * Alert event. Store by it and upsert: a later delivery for the same call replaces the earlier one.
     *
     * @param AfterCallEvent|FirstAlertEvent|string|array<string,mixed> $event an event, its parsed body or the raw body
     */
    public static function upsertKey(AfterCallEvent|FirstAlertEvent|string|array $event): string
    {
        $ev = self::asEvent($event);
        if ($ev instanceof AfterCallEvent) {
            return $ev->callId;
        }
        if ($ev instanceof FirstAlertEvent) {
            return $ev->alertId;
        }
        throw new WebhookPayloadError('Not an After Call or First Alert event.');
    }

    /**
     * The identity of one exact delivery: event type, location, call (or alert) id, and a hash of the
     * canonical JSON of the parsed event (keys sorted, no whitespace, characters other than controls
     * unescaped: the same text Python's json.dumps(sort_keys=True, separators=(",", ":"),
     * ensure_ascii=False) gives). A re-delivery of the same content has the same key; a later delivery
     * with newer data does not. The same key in every SDK language.
     *
     * @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $event
     */
    public static function deliveryKey(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $event): string
    {
        if (is_string($event) && !str_starts_with(ltrim($event, "\xEF\xBB\xBF \t\r\n"), '{')) {
            throw new InvalidRequestError('seen(event) and remember(event) take the event, its parsed body or the raw request body, not an id: an id alone cannot tell newer data apart.');
        }
        $ev = self::asEvent($event);
        if ($ev instanceof AfterCallEvent) {
            return sprintf('%s:%s:%s:%s', $ev->type, $ev->locationId, $ev->callId, self::canonicalHash($ev->canonical ?? CanonicalJson::serialize(CanonicalJson::fromArray($ev->raw))));
        }
        if ($ev instanceof FirstAlertEvent) {
            return sprintf('first_alert:%s:%s', $ev->alertId, self::canonicalHash($ev->canonical ?? CanonicalJson::serialize(CanonicalJson::fromArray($ev->raw))));
        }
        return sprintf('%s:%s', $ev->type ?? 'unknown', self::canonicalHash($ev->canonical ?? CanonicalJson::serialize(CanonicalJson::fromArray($ev->raw))));
    }

    /** @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $item */
    private static function asEvent(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $item): AfterCallEvent|FirstAlertEvent|UnknownEvent
    {
        if (!is_string($item) && !is_array($item)) {
            return $item;
        }
        [$body, $tree] = self::load($item, self::MAX_EVENT_BYTES);
        $ev = self::afterCall($body, $tree);
        if ($ev instanceof UnknownEvent) {
            try {
                return self::firstAlert($body, $tree);
            } catch (WebhookPayloadError $e) {
                if (array_key_exists('alert_id', $body)) {
                    throw $e; // a body that carries an alert id is a First Alert event: a bad id is refused
                }
                return $ev;
            }
        }
        return $ev;
    }

    private static function canonicalHash(string $canonical): string
    {
        return hash('sha256', $canonical);
    }
}
