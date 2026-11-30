<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** A person at the customer, with the license read back from how they are set up. */
final class Member
{
    /**
     * @param string $license "base_user", "base_manager", "integration" or "other"
     * @param list<string> $teams location ids (Management is not listed)
     * @param list<string> $lines
     * @param list<string> $notes
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $email,
        public readonly string $license,
        public readonly array $teams = [],
        public readonly array $lines = [],
        public readonly bool $created = false,
        /** An invitation was emailed by this call. */
        public readonly bool $invited = false,
        public readonly array $notes = [],
    ) {
    }
}
