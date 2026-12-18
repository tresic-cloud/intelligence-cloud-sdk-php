<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\WebhooksApiBase;

/**
 * Webhooks operations. Method names are the spec's operationIds.
 *
 * Webhooks (IDB-2901): `listLocationWebhooks`, `createLocationWebhook`, `getWebhook`, `updateWebhook`,
 * `deleteWebhook`; their signing secrets `listWebhookSigningSecrets`, `createWebhookSigningSecret`,
 * `getWebhookSigningSecret`; `testWebhook`; and the delivery log `listWebhookDeliveries` /
 * `iterWebhookDeliveries`, `getWebhookDelivery`, `resendWebhookDelivery`. Receivers check each
 * request with `IntelligenceCloud\Webhook\Webhooks::verify`.
 *
 * The After Call automation methods (`getAfterCallWebhook`, `saveAfterCallWebhook`,
 * `testAfterCallWebhook`) are deprecated: they still work, and the platform keeps their routes no
 * sooner than 5 April 2027; the SDK removes them in its next major version.
 */
final class WebhooksApi extends WebhooksApiBase
{
    /** The one deprecation notice the After Call automation methods raise, once per process. */
    public const AFTER_CALL_DEPRECATION = 'The After Call automation webhook methods (getAfterCallWebhook, saveAfterCallWebhook, setAfterCallWebhook, testAfterCallWebhook) are deprecated: the platform removes /locations/{id}/after-call/automation no sooner than 5 April 2027. Use $ic->webhooks->listLocationWebhooks, createLocationWebhook, updateWebhook and testWebhook; see the SDK README, "Webhooks".';

    private static bool $afterCallWarned = false;

    /**
     * Read the After Call webhook. `GET /locations/{locationId}/after-call/automation`
     *
     * @deprecated Use `listLocationWebhooks($locationId)` (the webhook whose `events` has
     *             `end_of_call_summary`) or `getWebhook($webhookId)`. Removed in the next major version.
     * @return array<string,mixed>|null
     */
    public function getAfterCallWebhook(string $locationId): ?array
    {
        self::afterCallNotice();
        return parent::getAfterCallWebhook($locationId);
    }

    /**
     * Set the After Call webhook. `PUT /locations/{locationId}/after-call/automation`. The body
     * carries the webhook address, which is a secret: it is kept out of exception traces.
     *
     * @deprecated Use `createLocationWebhook($locationId, ['url' => ..., 'events' => ['end_of_call_summary']])`
     *             or `updateWebhook($webhookId, [...])`. Removed in the next major version.
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function saveAfterCallWebhook(string $locationId, #[\SensitiveParameter] array $body): ?array
    {
        self::afterCallNotice();
        return $this->c->call('saveAfterCallWebhook', ['locationId' => $locationId], [], $body);
    }

    /**
     * Send a test After Call event. `POST /locations/{locationId}/after-call/automation/test`
     *
     * @deprecated Use `testWebhook($webhookId)`. Removed in the next major version.
     * @return array<string,mixed>|null
     */
    public function testAfterCallWebhook(string $locationId): ?array
    {
        self::afterCallNotice();
        return parent::testAfterCallWebhook($locationId);
    }

    /**
     * Create a location webhook. `POST /locations/{locationId}/webhooks`. Body: `url` (HTTPS),
     * `events` (today `['end_of_call_summary']`), optional `enabled` (default true) and
     * `receiver_drops_duplicates` (default false). The reply's `data.signing_secret` is the only
     * time the secret comes back without a view: store it. The URL is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function createLocationWebhook(string $locationId, #[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('createLocationWebhook', ['locationId' => $locationId], [], $body);
    }

    /**
     * Change a webhook. `PATCH /webhooks/{webhookId}`: `url`, `events`, `enabled`,
     * `receiver_drops_duplicates`; a field left out is kept. The URL is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function updateWebhook(string $webhookId, #[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('updateWebhook', ['webhookId' => $webhookId], [], $body);
    }

    /**
     * @internal Lets the SDK's own tests see the notice again; not part of the API.
     */
    public static function resetDeprecationNoticeForTests(): void
    {
        self::$afterCallWarned = false;
    }

    /**
     * One silenced E_USER_DEPRECATED per process (`@trigger_error`): it reaches error handlers and
     * logs but is never displayed or sent before your headers, as with password sign-in.
     */
    private static function afterCallNotice(): void
    {
        if (!self::$afterCallWarned) {
            self::$afterCallWarned = true;
            @trigger_error(self::AFTER_CALL_DEPRECATION, E_USER_DEPRECATED);
        }
    }
}
