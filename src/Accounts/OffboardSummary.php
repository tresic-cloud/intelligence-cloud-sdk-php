<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class OffboardSummary
{
    /**
     * @param list<string> $webhooksPaused location ids
     * @param list<string> $firstAlertWebhooksCleared location ids
     * @param list<string> $connectorsDeactivated connector ids
     * @param list<string> $integrationUsersDeactivated user ids
     */
    public function __construct(
        public readonly array $webhooksPaused = [],
        public readonly array $firstAlertWebhooksCleared = [],
        public readonly array $connectorsDeactivated = [],
        public readonly array $integrationUsersDeactivated = [],
        public readonly bool $companyDeactivated = false,
    ) {
    }
}
