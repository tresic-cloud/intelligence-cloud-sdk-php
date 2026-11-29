<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** Group ids of a team (Management has weeklyReports only). */
final class TeamGroups
{
    public function __construct(
        public readonly ?string $customerThreats = null,
        public readonly ?string $upsetCustomers = null,
        public readonly ?string $lowSentimentCalls = null,
        public readonly ?string $insightsHubAccess = null,
        public readonly ?string $weeklyReports = null,
    ) {
    }
}
