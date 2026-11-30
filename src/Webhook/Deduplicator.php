<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

use IntelligenceCloud\Exception\InvalidRequestError;

/**
 * Recognises an exact re-delivery, and never hides newer data or loses an event.
 *
 * Check, store, then remember:
 *
 *     if ($dedup->seen($event)) { return 204; }          // an exact re-delivery you already stored
 *     $store->upsert(Deduplicator::upsertKey($event), $event->raw);   // your durable write, keyed on the call id
 *     $dedup->remember($event);                          // only after the write succeeded
 *     return 204;                                        // on a storage failure answer 5xx and do not remember
 *
 * `seen` only checks; it records nothing, so a delivery whose storage failed is processed again when
 * the sender retries. A delivery's identity is its event type, location and call (or alert) id AND its
 * content (a hash of the canonical JSON; the payload carries no per-delivery version). A later
 * delivery for the same call with changed content is not seen: upsert it.
 *
 * Takes an event object, a parsed body (array) or the raw request body; a string that is not JSON is
 * refused (InvalidRequestError), because an id alone cannot tell newer data apart. The same names in
 * every SDK: `seen` / `remember`.
 *
 * The default store is in memory, per process: with more than one worker or process pass a shared
 * store (see PdoDedupStore).
 */
final class Deduplicator
{
    private readonly DedupStore $store;

    public function __construct(?DedupStore $store = null, int $capacity = 10_000)
    {
        $this->store = $store ?? new InMemoryDedupStore($capacity);
    }

    /**
     * True when this exact delivery was remembered before. Records nothing.
     *
     * @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $event
     */
    public function seen(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $event): bool
    {
        return $this->store->has(Webhooks::deliveryKey(self::present($event)));
    }

    /**
     * Record this delivery. Call it after your durable write succeeded.
     *
     * @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $event
     */
    public function remember(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $event): void
    {
        $this->store->add(Webhooks::deliveryKey(self::present($event)));
    }

    /**
     * The call id (After Call) or alert id (First Alert) to store the delivery under.
     *
     * @param AfterCallEvent|FirstAlertEvent|string|array<string,mixed> $event
     */
    public static function upsertKey(AfterCallEvent|FirstAlertEvent|string|array $event): string
    {
        return Webhooks::upsertKey($event);
    }

    /**
     * True when `$event` is older than what you stored for the same key: see Webhooks::isOlder().
     *
     * @param AfterCallEvent|FirstAlertEvent|string|array<string,mixed> $event
     */
    public static function isOlder(AfterCallEvent|FirstAlertEvent|string|array $event, mixed $stored): bool
    {
        return Webhooks::isOlder($event, $stored);
    }

    /** @param AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array<string,mixed> $event */
    private static function present(AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array $event): AfterCallEvent|FirstAlertEvent|UnknownEvent|string|array
    {
        if ($event === '' || $event === []) {
            throw new InvalidRequestError('An event is required.');
        }
        return $event;
    }
}
