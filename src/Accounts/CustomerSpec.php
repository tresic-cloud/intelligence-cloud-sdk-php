<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class CustomerSpec
{
    public function __construct(
        public readonly string $companyName,
        /** The primary contact, invited as company admin; phoneNumber is required. */
        public readonly PersonSpec $admin,
        /** The first team. */
        public readonly TeamSpec $team,
        /** Used for the team and for Management. */
        public readonly ?ConnectorSpec $connector = null,
        public readonly ?AlertSettings $alerts = null,
        /** Default: the signed-in reseller. */
        public readonly ?string $resellerId = null,
        public readonly ?string $companyCode = null,
        /**
         * The company to use, from an earlier run. Without it, a company with the same name is used
         * only when its primary contact email is admin.email; otherwise ConflictError is thrown.
         */
        public readonly ?string $companyId = null,
        /**
         * Deprecated: switches sign-in codes off for the company, for an integration user that signs in
         * with an email and password. Removed with password sign-in. Not available with an API key
         * (ApiKeyNotAllowedError before anything is written).
         */
        public readonly bool $mfaOff = false,
        public readonly ?string $ssoDomain = null,
        /** Reactivate a company or location found inactive. */
        public readonly bool $reactivate = false,
    ) {
    }
}
