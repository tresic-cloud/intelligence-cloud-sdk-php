<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * A First Alert delivery. Take the alert id, answer 2xx, then read the alert with
 * `$ic->conversations->alert($event->alertId)`. Its debug and string forms show only the alert id
 * and time.
 *
 * The published event schema is an open object (alert id, rule, location, call, time), so only the
 * alert id is required; the other fields are null when the delivery does not carry them.
 */
final class FirstAlertEvent implements \Stringable
{
    /** @param array<string,mixed> $raw the decoded body as received */
    public function __construct(
        public readonly string $alertId,
        public readonly ?string $rule = null,
        public readonly ?string $locationId = null,
        public readonly ?string $callId = null,
        public readonly ?\DateTimeImmutable $timestamp = null,
        public readonly bool $isTest = false,
        public readonly array $raw = [],
        /** @internal the RFC 8785 text of the whole payload */
        public readonly ?string $canonical = null,
    ) {
    }

    public function __toString(): string
    {
        return sprintf("FirstAlertEvent(alertId='%s', timestamp='%s')", $this->alertId, $this->timestamp?->format(DATE_ATOM) ?? '');
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['alertId' => $this->alertId, 'timestamp' => $this->timestamp?->format(DATE_ATOM)];
    }
}
