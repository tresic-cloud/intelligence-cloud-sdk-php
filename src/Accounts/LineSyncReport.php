<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class LineSyncReport
{
    /** @param array<string,TeamLines> $teams by location id */
    public function __construct(public readonly array $teams = [], public readonly bool $applied = false)
    {
    }
}
