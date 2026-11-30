<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\SsoApiBase;

/** Sso operations. Method names are the spec's operationIds. */
final class SsoApi extends SsoApiBase
{
    /**
     * Connect an OpenID Connect provider. `POST /companies/{companyId}/identity-provider`. The body
     * carries the client secret: it is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function connectIdentityProvider(string $companyId, #[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('connectIdentityProvider', ['companyId' => $companyId], [], $body);
    }
}
