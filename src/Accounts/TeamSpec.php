<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** A team's location. `$vertical` is a vertical id, or its key or name from `$ic->locations->listVerticals()`. */
final class TeamSpec
{
    public function __construct(
        public readonly string $name,
        public readonly string $street,
        public readonly string $city,
        public readonly string $state,
        public readonly string $country,
        public readonly string $zipcode,
        public readonly string $vertical,
    ) {
    }
}
