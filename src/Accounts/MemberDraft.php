<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** @internal A member while a helper works on them; frozen into a Member for the caller. */
final class MemberDraft
{
    /**
     * @param list<string> $teams
     * @param list<string> $lines
     * @param list<string> $notes
     */
    public function __construct(
        public string $userId,
        public string $email,
        public string $license,
        public array $teams = [],
        public array $lines = [],
        public bool $created = false,
        public bool $invited = false,
        public array $notes = [],
    ) {
    }

    public function freeze(): Member
    {
        return new Member($this->userId, $this->email, $this->license, $this->teams, $this->lines, $this->created, $this->invited, $this->notes);
    }
}
