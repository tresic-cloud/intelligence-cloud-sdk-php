<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

/** A team (location) this person can see. */
final class TeamRef
{
    public function __construct(
        public readonly string $locationId,
        public readonly string $name,
        /** "team" or "management". */
        public readonly string $kind = 'team',
    ) {
    }
}
