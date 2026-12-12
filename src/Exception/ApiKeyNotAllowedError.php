<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * 403 API_KEY_NOT_ALLOWED: the request is not available with an API key (sign-in, the MFA settings,
 * and a few catalogue reads). `$operation` is the method and path template, for example
 * "PATCH /companies/{companyId}". The SDK throws it before sending when it knows the platform refuses
 * the request with a key, and maps the platform's own 403 to it. Make the change in the Admin UI.
 */
class ApiKeyNotAllowedError extends ApiError
{
    public const CODE = 'API_KEY_NOT_ALLOWED';

    public function __construct(
        public readonly string $operation,
        ?string $message = null,
        ?string $requestId = null,
        ?string $operationId = null,
    ) {
        parent::__construct(403, self::CODE, $message ?? sprintf('%s is not available with an API key.', $operation), $requestId, $operationId, null, true);
    }
}
