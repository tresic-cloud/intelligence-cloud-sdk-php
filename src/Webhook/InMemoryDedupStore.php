<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/** The last delivery keys, least recently used dropped first, in this process only. */
final class InMemoryDedupStore implements DedupStore
{
    /** @var array<string,true> */
    private array $keys = [];

    public function __construct(private readonly int $capacity = 10_000)
    {
        if ($capacity < 1) {
            throw new \InvalidArgumentException('capacity must be at least 1');
        }
    }

    public function has(string $key): bool
    {
        if (!isset($this->keys[$key])) {
            return false;
        }
        unset($this->keys[$key]);
        $this->keys[$key] = true; // refresh recency
        return true;
    }

    public function add(string $key): void
    {
        unset($this->keys[$key]);
        $this->keys[$key] = true;
        if (count($this->keys) > $this->capacity) {
            unset($this->keys[array_key_first($this->keys)]);
        }
    }
}
