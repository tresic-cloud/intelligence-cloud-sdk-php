<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

final class TopicsView
{
    /**
     * @param array<string,int> $calls total, answered, unanswered
     * @param list<array<string,mixed>> $topics name, slug, call_count
     * @param list<array<string,mixed>> $rising name, slug, call_count, percentage_change
     */
    public function __construct(
        public readonly \DateTimeImmutable $since,
        public readonly \DateTimeImmutable $until,
        public readonly array $calls = [],
        public readonly array $topics = [],
        public readonly array $rising = [],
    ) {
    }
}
