<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * A First Alert delivery. Take the alert id, answer 2xx, then read the alert with
 * `$ic->conversations->alert($event->alertId)`. Its debug and string forms show only the alert id
 * and time.
 *
 * Only the alert id is required; the other fields are null when the delivery does not carry them.
 *
 * The `first_alert_triggered` body also carries every rule that fired, highest priority first
 * (`$rules`; `$rule` is the first one's name, `alert.rule_name`), the person a personal webhook
 * belongs to (`$recipient`; null on a location webhook) and the `content` marker (`$content`:
 * `restricted` for a personal webhook of a company whose email content policy is restricted, which
 * leaves out names, numbers, matched conditions, sentiment, summary, keywords and topics; `full`
 * otherwise). An older body without them reads as no rules, no recipient and `full`.
 */
final class FirstAlertEvent implements \Stringable
{
    public const CONTENT_FULL = 'full';
    public const CONTENT_RESTRICTED = 'restricted';

    /**
     * @param array<string,mixed> $raw the decoded body as received
     * @param list<FirstAlertRule> $rules
     */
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
        public readonly array $rules = [],
        public readonly ?EventRecipient $recipient = null,
        public readonly string $content = self::CONTENT_FULL,
    ) {
    }

    /** True for the restricted body (`content: "restricted"`). */
    public function isRestricted(): bool
    {
        return $this->content === self::CONTENT_RESTRICTED;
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
