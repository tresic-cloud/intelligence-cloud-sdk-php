<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * The request did not complete: no connection, a timeout, or an answer that could not be read.
 *
 * `$status` is 0 and `$errorCode` is `network_error` or `timeout`. `$kind` is `transport`, `timeout`
 * or `decoding`. `$requestSent` is false when the request provably never left this machine (no
 * connection was made), so the server cannot have acted on it; when unsure it is true.
 *
 * The HTTP library's exception is deliberately not chained: it holds the request, and a request can
 * hold a password, a token or a connection key.
 */
class NetworkError extends ApiError
{
    public function __construct(public readonly string $kind, string $detail, public readonly bool $requestSent = true, ?string $operationId = null)
    {
        parent::__construct(0, $kind === 'timeout' ? 'timeout' : 'network_error', sprintf('the request did not complete (%s)', $detail), null, $operationId, null, true);
    }
}
