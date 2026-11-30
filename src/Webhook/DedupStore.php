<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * Where the Deduplicator remembers delivery keys. Implement it over a shared store (a database or
 * cache) to recognise exact re-deliveries across workers.
 *
 * `has` only checks; `add` records, and is called after your durable write succeeded.
 */
interface DedupStore
{
    public function has(string $key): bool;

    /** Record $key. Recording a key that is already there is not an error. */
    public function add(string $key): void;
}
