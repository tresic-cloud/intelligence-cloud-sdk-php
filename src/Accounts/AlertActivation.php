<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class AlertActivation
{
    /**
     * @param list<string> $switchedOn rule ids switched on
     * @param list<NoManagerTeam> $noManager teams whose alert groups have no Base Manager, with the missing groups; their alerts show in the app only
     */
    public function __construct(
        public readonly array $switchedOn = [],
        public readonly array $noManager = [],
    ) {
    }
}
