<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class AlertActivation
{
    /**
     * @param list<string> $switchedOn rule ids switched on
     * @param list<SkippedTeam> $skipped
     */
    public function __construct(
        public readonly array $switchedOn = [],
        public readonly array $skipped = [],
    ) {
    }
}
