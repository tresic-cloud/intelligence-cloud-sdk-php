<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class PersonSpec
{
    public function __construct(
        public readonly string $email,
        public readonly string $firstName,
        public readonly string $lastName,
        public readonly ?string $phoneNumber = null,
        /** "password", or "sso" once the customer's single sign-on is connected. */
        public readonly string $authMethod = 'password',
    ) {
    }
}
