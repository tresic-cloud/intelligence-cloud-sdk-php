<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\PayloadTooLargeError;
use IntelligenceCloud\Exception\WebhookPayloadError;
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
        $body = self::loadBody($body, $maxBytes);
        if (($body['type'] ?? null) !== 'end_of_call_summary') {
            $type = $body['type'] ?? null;
            $version = $body['version'] ?? null;
            return new UnknownEvent(is_string($type) ? $type : null, is_string($version) ? $version : null, $body);
        }
        $p = Projector::project($body, SpecTables::WEBHOOKS['afterCallSummary']);
        $call = $p['call'] ?? null;
        if (!is_array($call) || !isset($call['id']) || !is_string($call['id']) || $call['id'] === '') {
            throw new WebhookPayloadError('The event has no call.id.');
        }
        foreach (['location_id', 'timestamp'] as $k) {
            if (!isset($p[$k]) || !is_string($p[$k])) {
                throw new WebhookPayloadError("The event has no {$k}.");
            }
        }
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
        );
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
        $body = self::loadBody($body, $maxBytes);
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
        $alertId = is_string($rawId) ? trim($rawId) : null;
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
     * @return array<string,mixed>
     */
    private static function loadBody(string|array $body, int $maxBytes): array
    {
        if (is_string($body)) {
            if (strlen($body) > $maxBytes) {
                throw new PayloadTooLargeError(sprintf('The body is larger than %d bytes.', $maxBytes));
            }
            if (str_starts_with($body, "\xEF\xBB\xBF")) {
                $body = substr($body, 3);
            }
            try {
                $body = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new WebhookPayloadError('The body is not JSON.');
            }
        }
        if (!is_array($body) || array_is_list($body)) {
            throw new WebhookPayloadError('The body is not a JSON object.');
        }
        return $body;
    }

    // ------------------------------------------------------------------ keys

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
     * The identity of one exact delivery: event type, location, call (or alert) id, and a SHA-256 of the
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
            return sprintf('%s:%s:%s:%s', $ev->type, $ev->locationId, $ev->callId, self::canonicalHash($ev->raw));
        }
        if ($ev instanceof FirstAlertEvent) {
            return sprintf('first_alert:%s:%s', $ev->alertId, self::canonicalHash($ev->raw));
        }
        return sprintf('%s:%s', $ev->type ?? 'None', self::canonicalHash($ev->raw));
    }

    /** @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $item */
    private static function asEvent(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $item): AfterCallEvent|FirstAlertEvent|UnknownEvent
    {
        if (!is_string($item) && !is_array($item)) {
            return $item;
        }
        $body = self::loadBody($item, self::MAX_EVENT_BYTES);
        $ev = self::parseAfterCallEvent($body);
        if ($ev instanceof UnknownEvent) {
            try {
                return self::parseFirstAlertEvent($body);
            } catch (WebhookPayloadError) {
                return $ev;
            }
        }
        return $ev;
    }

    /** @param array<array-key,mixed> $raw */
    private static function canonicalHash(array $raw): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (!is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (!array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return $v;
        };
        $text = json_encode(
            $sort($raw),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_PRESERVE_ZERO_FRACTION,
        );
        return hash('sha256', $text);
    }
}
