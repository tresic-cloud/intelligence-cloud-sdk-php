<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

use IntelligenceCloud\Internal\ApiKey;

/** Base class for every error this SDK throws. Its message never contains an API key. */
class IntelligenceCloudError extends \RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null)
    {
        parent::__construct(ApiKey::redact($message), $code, $previous);
    }
}
