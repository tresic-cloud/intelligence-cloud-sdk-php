<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** Alert rule ids of a team, or null where there is none (Management has none). */
final class TeamRules
{
    public function __construct(
        public readonly ?string $customerThreat = null,
        public readonly ?string $upsetCustomer = null,
        public readonly ?string $lowSentiment = null,
    ) {
    }
}
