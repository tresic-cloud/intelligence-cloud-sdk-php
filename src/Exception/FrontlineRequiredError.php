<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * The login is not a frontline user, so conversation data would come back empty. Admin and reseller
 * logins and keys get no conversation data; use the frontline user's own API key. A WrongLoginError,
 * kept under this name for `$ic->intelligence`.
 */
class FrontlineRequiredError extends WrongLoginError
{
    public function __construct(?string $role)
    {
        parent::__construct($role, 'user');
        $this->message = sprintf(
            'This login has role "%s". Conversation data endpoints return empty lists to admin logins and admin keys: '
            . 'use the frontline user\'s own API key.',
            $role ?? 'unknown',
        );
    }
}
