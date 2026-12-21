<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * An After Call webhook delivery (`type: end_of_call_summary`), projected to the published
 * schema. `$callId` is the same id as GET /calls/{callId}: de-duplicate on it, and fetch full
 * detail with getCall($event->callId).
 *
 * A personal webhook's event also carries `$recipient` (the person it belongs to; null on a location
 * webhook) and, for a company whose email content policy is restricted, `$content` `restricted`: the
 * caller's and callee's names and numbers and the summary are then left out.
 */
final class AfterCallEvent
{
    /**
     * @param array<string,mixed> $call
     * @param array<string,mixed>|null $summary
     * @param array<string,mixed> $location
     * @param array<string,mixed> $raw the whole projected payload
     */
    public function __construct(
        public readonly string $version,
        public readonly string $type,
        public readonly bool $isTest,
        public readonly string $locationId,
        public readonly string $timestamp,
        public readonly string $callId,
        public readonly array $call,
        public readonly ?array $summary,
        public readonly array $location,
        public readonly array $raw,
        /** @internal the RFC 8785 text of the projected event the delivery key is hashed from */
        public readonly ?string $canonical = null,
        public readonly ?EventRecipient $recipient = null,
        public readonly string $content = FirstAlertEvent::CONTENT_FULL,
    ) {
    }

    /** True for the restricted body (`content: "restricted"`). */
    public function isRestricted(): bool
    {
        return $this->content === FirstAlertEvent::CONTENT_RESTRICTED;
    }

    /** @deprecated Read the property `$callType`. */
    public function callType(): ?string
    {
        return isset($this->call['call_type']) ? (string) $this->call['call_type'] : null;
    }

    /** @deprecated Read the property `$callerNumber`. */
    public function callerNumber(): ?string
    {
        return isset($this->call['caller_number']) ? (string) $this->call['caller_number'] : null;
    }

    /** @deprecated Read the property `$calleeNumber`. */
    public function calleeNumber(): ?string
    {
        return isset($this->call['callee_number']) ? (string) $this->call['callee_number'] : null;
    }

    /** @deprecated Read the property `$durationSeconds`. */
    public function durationSeconds(): ?int
    {
        return isset($this->call['duration_seconds']) ? (int) $this->call['duration_seconds'] : null;
    }

    /** @deprecated Read the property `$summaryText`. */
    public function summaryText(): ?string
    {
        return isset($this->summary['text']) ? (string) $this->summary['text'] : null;
    }

    /** @deprecated Read the property `$sentiment`. */
    public function sentiment(): ?string
    {
        return isset($this->summary['sentiment']) ? (string) $this->summary['sentiment'] : null;
    }

    /**
     * Read-only values as properties: `callType`, `callerNumber`, `calleeNumber`, `durationSeconds`,
     * `summaryText` and `sentiment` (null when the event does not carry them).
     */
    public function __get(string $name): string|int|null
    {
        return match ($name) {
            'callType' => $this->callType(),
            'callerNumber' => $this->callerNumber(),
            'calleeNumber' => $this->calleeNumber(),
            'durationSeconds' => $this->durationSeconds(),
            'summaryText' => $this->summaryText(),
            'sentiment' => $this->sentiment(),
            default => throw new \Error(sprintf('Undefined property: %s::$%s', self::class, $name)),
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['callType', 'callerNumber', 'calleeNumber', 'durationSeconds', 'summaryText', 'sentiment'], true) && $this->$name !== null;
    }
}
