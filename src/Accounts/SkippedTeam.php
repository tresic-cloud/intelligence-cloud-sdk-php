<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** A team `activateAlerts` skipped, and what it is missing. */
final class SkippedTeam
{
    /** @param list<string> $missing group names that have no Base Manager in them */
    public function __construct(
        public readonly string $locationId,
        public readonly string $team,
        public readonly array $missing,
    ) {
    }
}
