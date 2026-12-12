<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * Password sign-in only: the user's company has sign-in codes (MFA) on, so no tokens were issued.
 * Use an API key instead. Password sign-in is deprecated and will be retired on 31 March 2027.
 */
class MfaRequiredError extends AuthError
{
    public const MESSAGE = 'Sign-in codes are on for the company of this user, so no tokens were issued. Use an API key instead: password sign-in is deprecated and will be retired on 31 March 2027.';

    public function __construct(?string $operationId = 'login')
    {
        parent::__construct(200, 'mfa_required', self::MESSAGE, null, $operationId, null, true);
    }

    protected function describe(?string $text): string
    {
        return (string) $text;
    }
}
