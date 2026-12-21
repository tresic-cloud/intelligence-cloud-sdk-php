<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api\Generated;

use IntelligenceCloud\Client;
use IntelligenceCloud\Page;

/** Webhooks operations, generated from openapi.yaml. Do not edit by hand. */
class WebhooksApiBase
{
    public function __construct(protected readonly Client $c)
    {
    }

    /** Read the After Call webhook. `GET /locations/{locationId}/after-call/automation` @return array<string,mixed>|null */
    public function getAfterCallWebhook(string $locationId): ?array
    {
        return $this->c->call('getAfterCallWebhook', ['locationId' => $locationId], [], null);
    }

    /** Set the After Call webhook. `PUT /locations/{locationId}/after-call/automation` @return array<string,mixed>|null */
    public function saveAfterCallWebhook(string $locationId, array $body): ?array
    {
        return $this->c->call('saveAfterCallWebhook', ['locationId' => $locationId], [], $body);
    }

    /** Send a test After Call event. `POST /locations/{locationId}/after-call/automation/test` @return array<string,mixed>|null */
    public function testAfterCallWebhook(string $locationId): ?array
    {
        return $this->c->call('testAfterCallWebhook', ['locationId' => $locationId], [], null);
    }

    /** List a location's webhooks. `GET /locations/{locationId}/webhooks` @return array<string,mixed>|null */
    public function listLocationWebhooks(string $locationId): ?array
    {
        return $this->c->call('listLocationWebhooks', ['locationId' => $locationId], [], null);
    }

    /** Create a location webhook. `POST /locations/{locationId}/webhooks` @return array<string,mixed>|null */
    public function createLocationWebhook(string $locationId, array $body): ?array
    {
        return $this->c->call('createLocationWebhook', ['locationId' => $locationId], [], $body);
    }

    /** List a person's webhooks. `GET /locations/{locationId}/users/{userId}/webhooks` @return array<string,mixed>|null */
    public function listUserWebhooks(string $locationId, string $userId): ?array
    {
        return $this->c->call('listUserWebhooks', ['locationId' => $locationId, 'userId' => $userId], [], null);
    }

    /** Create a personal webhook for a person. `POST /locations/{locationId}/users/{userId}/webhooks` @return array<string,mixed>|null */
    public function createUserWebhook(string $locationId, string $userId, array $body): ?array
    {
        return $this->c->call('createUserWebhook', ['locationId' => $locationId, 'userId' => $userId], [], $body);
    }

    /** List your own webhooks. `GET /me/webhooks` @return array<string,mixed>|null */
    public function listMyWebhooks(): ?array
    {
        return $this->c->call('listMyWebhooks', [], [], null);
    }

    /** Create your own personal webhook. `POST /me/webhooks` @return array<string,mixed>|null */
    public function createMyWebhook(array $body): ?array
    {
        return $this->c->call('createMyWebhook', [], [], $body);
    }

    /** Read a webhook. `GET /webhooks/{webhookId}` @return array<string,mixed>|null */
    public function getWebhook(string $webhookId): ?array
    {
        return $this->c->call('getWebhook', ['webhookId' => $webhookId], [], null);
    }

    /** Change a webhook. `PATCH /webhooks/{webhookId}` @return array<string,mixed>|null */
    public function updateWebhook(string $webhookId, array $body): ?array
    {
        return $this->c->call('updateWebhook', ['webhookId' => $webhookId], [], $body);
    }

    /** Delete a webhook. `DELETE /webhooks/{webhookId}` @return array<string,mixed>|null */
    public function deleteWebhook(string $webhookId): ?array
    {
        return $this->c->call('deleteWebhook', ['webhookId' => $webhookId], [], null);
    }

    /** List a webhook's signing secrets. `GET /webhooks/{webhookId}/signing-secrets` @return array<string,mixed>|null */
    public function listWebhookSigningSecrets(string $webhookId): ?array
    {
        return $this->c->call('listWebhookSigningSecrets', ['webhookId' => $webhookId], [], null);
    }

    /** Create a new signing secret. `POST /webhooks/{webhookId}/signing-secrets` @return array<string,mixed>|null */
    public function createWebhookSigningSecret(string $webhookId): ?array
    {
        return $this->c->call('createWebhookSigningSecret', ['webhookId' => $webhookId], [], null);
    }

    /** Read a signing secret. `GET /webhooks/{webhookId}/signing-secrets/{secretId}` @return array<string,mixed>|null */
    public function getWebhookSigningSecret(string $webhookId, string $secretId): ?array
    {
        return $this->c->call('getWebhookSigningSecret', ['webhookId' => $webhookId, 'secretId' => $secretId], [], null);
    }

    /** Send a test event. `POST /webhooks/{webhookId}/test-deliveries` @return array<string,mixed>|null */
    public function testWebhook(string $webhookId): ?array
    {
        return $this->c->call('testWebhook', ['webhookId' => $webhookId], [], null);
    }

    /** List a webhook's deliveries. `GET /webhooks/{webhookId}/deliveries` */
    public function listWebhookDeliveries(string $webhookId, array $filters = []): Page
    {
        return $this->c->page('listWebhookDeliveries', ['webhookId' => $webhookId], $filters);
    }

    /** Every row of listWebhookDeliveries(), following cursors 100 at a time. @return \Generator<int, array<string,mixed>> */
    public function iterWebhookDeliveries(string $webhookId, array $filters = []): \Generator
    {
        return $this->c->iterate('listWebhookDeliveries', ['webhookId' => $webhookId], $filters);
    }

    /** Read a delivery and its attempts. `GET /webhooks/{webhookId}/deliveries/{deliveryId}` @return array<string,mixed>|null */
    public function getWebhookDelivery(string $webhookId, string $deliveryId): ?array
    {
        return $this->c->call('getWebhookDelivery', ['webhookId' => $webhookId, 'deliveryId' => $deliveryId], [], null);
    }

    /** Resend a delivery. `POST /webhooks/{webhookId}/deliveries/{deliveryId}/attempts` @return array<string,mixed>|null */
    public function resendWebhookDelivery(string $webhookId, string $deliveryId): ?array
    {
        return $this->c->call('resendWebhookDelivery', ['webhookId' => $webhookId, 'deliveryId' => $deliveryId], [], null);
    }
}
