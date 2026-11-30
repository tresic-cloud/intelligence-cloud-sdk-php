<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class AlertSettings
{
    public function __construct(
        public readonly ?AlertSetting $customerThreat = null,
        public readonly ?AlertSetting $upsetCustomer = null,
        /** Level only; it has no phrases. */
        public readonly ?AlertSetting $lowSentiment = null,
    ) {
    }
}
