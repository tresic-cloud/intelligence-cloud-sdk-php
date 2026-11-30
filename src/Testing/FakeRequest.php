<?php

declare(strict_types=1);

namespace IntelligenceCloud\Testing;

/** One request the fake received (sign-in and token renewal are not logged; see `FakeApi::authLog()`). */
final class FakeRequest
{
    /**
     * @param string $path without the /api/v1 prefix
     * @param array<string,string> $query
     * @param string|null $operation the operationId it matched in the published spec
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly mixed $body,
        public readonly ?string $operation,
    ) {
    }
}
