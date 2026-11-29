<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class RemovalSummary
{
    /**
     * @param list<string> $releasedLines
     * @param list<string> $notes teams whose alert groups are left with no Base Manager
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $license,
        public readonly array $releasedLines = [],
        public readonly bool $deactivated = false,
        public readonly array $notes = [],
    ) {
    }
}
