<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * The helper needs the other kind of login. Account helpers (`$ic->accounts`) need an
 * administrator login; conversation helpers (`$ic->conversations`) need the person's own user
 * login: their own API key, or their deprecated email and password.
 */
class WrongLoginError extends IntelligenceCloudError
{
    public function __construct(public readonly ?string $role, public readonly string $needed)
    {
        $role = $role ?? 'unknown';
        parent::__construct($needed === 'admin'
            ? sprintf('This login has role "%s". Account helpers need an administrator login: create the client with an administrator\'s email and password.', $role)
            : sprintf('This login has role "%s". Conversation helpers need a user login: the person\'s own API key (the person whose calls, tasks and alerts you want), or their sign-in.', $role));
    }
}
