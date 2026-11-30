<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\ResellersApiBase;

/** Resellers operations. Method names are the spec's operationIds. */
final class ResellersApi extends ResellersApiBase
{
    /**
     * Save outbound email (SMTP) settings. `PATCH /resellers/{resellerId}/smtp-settings`. The body
     * carries the SMTP password: it is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function saveResellerSmtpSettings(string $resellerId, #[\SensitiveParameter] array $body): ?array
    {
        // Not parent::...(): that frame would show the body in a trace.
        return $this->c->call('saveResellerSmtpSettings', ['resellerId' => $resellerId], [], $body);
    }
}
