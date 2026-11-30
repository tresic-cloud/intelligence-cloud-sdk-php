<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** A team (a location in the API), or the Management location. */
final class Team
{
    public function __construct(
        public readonly string $locationId,
        public readonly string $name,
        /** "team" or "management". */
        public readonly string $kind = 'team',
        public readonly TeamGroups $groups = new TeamGroups(),
        public readonly TeamRules $rules = new TeamRules(),
        public readonly ?string $connectorId = null,
        public readonly ?string $connectorStatus = null,
        public readonly ?string $connectorStateReason = null,
    ) {
    }
}
