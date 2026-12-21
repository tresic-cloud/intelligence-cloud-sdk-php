<?php

declare(strict_types=1);

namespace IntelligenceCloud\Exception;

/**
 * A webhook request failed `Webhooks::verify`: answer 401 and do not process it.
 *
 * `$reason` says why, as one of the constants below, so you can count failures by kind. The message
 * never contains the secret, a signature or the body.
 *
 * - `missing_headers`: `webhook-id`, `webhook-timestamp` or `webhook-signature` is absent or empty.
 * - `invalid_timestamp`: `webhook-timestamp` is not a whole number of seconds in digits only (a sign is refused).
 * - `timestamp_too_old` / `timestamp_too_new`: it is further from your clock than the tolerance
 *   (5 minutes by default). A replayed request, or a clock that is wrong: check NTP.
 * - `no_matching_signature`: no `v1` signature matches any of your secrets. The body was changed
 *   (verify the raw body, before any JSON decoding), the secret is wrong, or the request is not ours.
 *
 * A secret that is not `whsec_` + base64 is a configuration error and throws `InvalidRequestError`
 * instead (answer 500, not 401).
 */
class WebhookSignatureError extends IntelligenceCloudError
{
    public const MISSING_HEADERS = 'missing_headers';
    public const INVALID_TIMESTAMP = 'invalid_timestamp';
    public const TIMESTAMP_TOO_OLD = 'timestamp_too_old';
    public const TIMESTAMP_TOO_NEW = 'timestamp_too_new';
    public const NO_MATCHING_SIGNATURE = 'no_matching_signature';

    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
}
