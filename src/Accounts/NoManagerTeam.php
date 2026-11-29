<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** A team whose alert groups have no Base Manager: its alerts are on, and show in the app only. */
final class NoManagerTeam
{
    /** @param list<string> $missing group names that have no Base Manager in them */
    public function __construct(
        public readonly string $locationId,
        public readonly string $team,
        public readonly array $missing,
    ) {
    }
}
