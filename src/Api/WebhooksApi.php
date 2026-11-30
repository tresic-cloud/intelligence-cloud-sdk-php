<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\WebhooksApiBase;

/** Webhooks operations. Method names are the spec's operationIds. */
final class WebhooksApi extends WebhooksApiBase
{
    /**
     * Set the After Call webhook. `PUT /locations/{locationId}/after-call/automation`. The body
     * carries the webhook address, which is a secret: it is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function saveAfterCallWebhook(string $locationId, #[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('saveAfterCallWebhook', ['locationId' => $locationId], [], $body);
    }
}
