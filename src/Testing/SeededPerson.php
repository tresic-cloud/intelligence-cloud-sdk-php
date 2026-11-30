<?php

declare(strict_types=1);

namespace IntelligenceCloud\Testing;

/** One person `FakeApi::seedCustomer()` created: sign in as them with `client(role: 'user', asUser: ...)`. */
final class SeededPerson
{
    /**
     * @param string $license "base_user" or "base_manager"
     * @param list<string> $teams location ids of their teams (Management not listed)
     * @param list<string> $lines
     */
    public function __construct(
        public readonly string $userId,
        public readonly string $email,
        public readonly string $license,
        public readonly array $teams,
        public readonly array $lines,
    ) {
    }
}
