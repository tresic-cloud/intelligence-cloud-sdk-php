<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** People by license and the number of teams (Management is not counted). */
final class LicenseReport
{
    /** @param array<string,list<Member>> $members by license */
    public function __construct(
        public readonly int $baseUser,
        public readonly int $baseManager,
        public readonly int $integration,
        public readonly int $other,
        public readonly int $teams,
        public readonly array $members,
    ) {
    }
}
