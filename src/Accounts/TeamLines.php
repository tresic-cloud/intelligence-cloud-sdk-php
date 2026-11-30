<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** What `syncLines` changes (or would change) for one team. */
final class TeamLines
{
    /**
     * @param list<string> $lines the lines the team should hold
     * @param list<string> $other people who own a line here but read back as "other" (their line is kept; correct them)
     * @param array<string,LineDiff> $holders user id => change to the lines that Base Manager or integration user holds
     */
    public function __construct(
        public readonly string $team,
        public readonly array $lines,
        public readonly array $other,
        public readonly LineDiff $firstAlert,
        public readonly LineDiff $insightsHub,
        public readonly array $holders,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->firstAlert->isEmpty() && $this->insightsHub->isEmpty() && $this->holders === [];
    }
}
