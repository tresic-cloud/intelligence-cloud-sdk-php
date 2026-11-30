<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

final class Me
{
    /**
     * @param list<TeamRef> $teams
     * @param list<string>|null $lines the person's own lines; the API gives a user login no way to read them yet: null
     */
    public function __construct(
        public readonly string $userId,
        public readonly ?string $email,
        public readonly ?string $name,
        public readonly ?string $role,
        public readonly ?string $companyId,
        public readonly array $teams = [],
        public readonly ?array $lines = null,
    ) {
    }
}
