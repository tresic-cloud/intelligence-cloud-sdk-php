<?php

declare(strict_types=1);

namespace IntelligenceCloud\Api;

use IntelligenceCloud\Api\Generated\WebhooksApiBase;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Internal\Ids;

/**
 * Webhooks operations. Method names are the spec's operationIds.
 *
 * Personal webhooks (IDB-3067): `listUserWebhooks`, `createUserWebhook` (an admin, for a frontline
 * user at their location) and `listMyWebhooks`, `createMyWebhook` (the signed-in person's own; an API
 * key is refused with ApiKeyNotAllowedError before sending). A person who is not a frontline user is
 * refused with ValidationError, `errorCode` `WEBHOOK_OWNER_NOT_ELIGIBLE` (422).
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
     * Create a personal webhook for a person. `POST /locations/{locationId}/users/{userId}/webhooks`.
     * Body as createLocationWebhook. The person must be a frontline user assigned to the location:
     * anyone else is refused with ValidationError, `errorCode` `WEBHOOK_OWNER_NOT_ELIGIBLE` (422).
     * The reply carries the first `signing_secret`. The URL is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function createUserWebhook(string $locationId, string $userId, #[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('createUserWebhook', ['locationId' => $locationId, 'userId' => $userId], [], $body);
    }

    /**
     * Create your own personal webhook. `POST /me/webhooks`. Needs a signed-in person: with an API
     * key the client throws ApiKeyNotAllowedError before sending. Body as createLocationWebhook. A
     * person who is not a frontline user is refused with ValidationError, `errorCode`
     * `WEBHOOK_OWNER_NOT_ELIGIBLE` (422). The URL is kept out of exception traces.
     *
     * @param array<string,mixed> $body
     * @return array<string,mixed>|null
     */
    public function createMyWebhook(#[\SensitiveParameter] array $body): ?array
    {
        return $this->c->call('createMyWebhook', [], [], $body);
    }

    /**
     * Create a new signing secret. `POST /webhooks/{webhookId}/signing-secrets`. The previous secret
     * keeps signing for 24 hours. Always sends an Idempotency-Key (a new UUID unless you pass one),
     * reused on retries, so a network failure or 5xx is retried without making a second secret.
     * A key you pass must be non-blank, without control characters (InvalidRequestError otherwise,
     * nothing sent): a blank header is no key to the API, and a retry could then make a second secret.
     *
     * If the API answers that this key already made a secret (409 `SECRET_ALREADY_CREATED`: an
     * earlier try made it and its reply was lost), the SDK reads that secret at the address the API
     * names in `Location` and returns it, only when that address is this webhook's
     * `.../webhooks/{webhookId}/signing-secrets/{UUID}`; any other address rethrows the
     * ConflictError. That reply has no `previous`. Reading a secret is audited and rate-limited like
     * any view. Any other 409 is thrown as ConflictError.
     *
     * @return array<string,mixed>|null
     */
    public function createWebhookSigningSecret(string $webhookId, ?string $idempotencyKey = null): ?array
    {
        if ($idempotencyKey !== null && (trim($idempotencyKey) === '' || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1)) {
            throw new InvalidRequestError('createWebhookSigningSecret: idempotencyKey must be non-blank text without control characters (a UUID is best), or left out for a new one.');
        }
        $key = $idempotencyKey ?? Client::uuid4();
        try {
            return $this->c->call('createWebhookSigningSecret', ['webhookId' => $webhookId], [], null, [
                'headers' => ['Idempotency-Key' => $key],
            ]);
        } catch (ConflictError $e) {
            $secretId = $e->errorCode === 'SECRET_ALREADY_CREATED' ? self::secretIdFromLocation($e->location, $webhookId) : null;
            if ($secretId === null) {
                throw $e;
            }
            return $this->getWebhookSigningSecret($webhookId, $secretId);
        }
    }

    /**
     * Change a webhook. `PATCH /webhooks/{webhookId}`: `url`, `events`, `enabled`,
     * `receiver_drops_duplicates`; a field left out is kept. Switching on a personal webhook whose
     * person is no longer a frontline user is refused (422 `WEBHOOK_OWNER_NOT_ELIGIBLE`). The URL is kept out of exception traces.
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
     * The secret id of `.../webhooks/{webhookId}/signing-secrets/{secretId}`, or null for anything else:
     * no Location, another webhook (its id compared without regard to case), or a secret id that is not
     * a hyphenated UUID. The query and fragment are ignored; the `/api/v1` prefix may be there or not.
     */
    private static function secretIdFromLocation(?string $location, string $webhookId): ?string
    {
        if ($location === null || $location === '') {
            return null;
        }
        $path = explode('#', explode('?', $location, 2)[0], 2)[0];
        $parts = explode('/', rtrim($path, '/'));
        $n = count($parts);
        if ($n < 4
            || $parts[$n - 4] !== 'webhooks'
            || $parts[$n - 2] !== 'signing-secrets'
            || strtolower($parts[$n - 3]) !== strtolower($webhookId)
            || !Ids::isUuid($parts[$n - 1])) {
            return null;
        }
        return $parts[$n - 1];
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
