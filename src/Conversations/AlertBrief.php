<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

/** One First Alert hit. Its debug and string forms show only the id and time. */
final class AlertBrief implements \Stringable
{
    /**
     * @param list<string> $alerts the alert (rule) names that fired
     * @param list<string> $topics
     * @param string|null $holder who holds the alert; the API does not publish it yet
     * @param CallBrief|null $call set by alert()
     * @param string|null $link the alert's page in the app (an id-only address)
     */
    public function __construct(
        public readonly string $id,
        public readonly ?string $callId = null,
        public readonly ?\DateTimeImmutable $when = null,
        public readonly array $alerts = [],
        public readonly ?string $callerName = null,
        public readonly ?string $callerNumber = null,
        public readonly ?string $calleeName = null,
        public readonly ?string $calleeNumber = null,
        public readonly ?string $summary = null,
        public readonly ?string $sentiment = null,
        public readonly ?int $sentimentScore = null,
        public readonly array $topics = [],
        public readonly ?string $holder = null,
        public readonly ?CallBrief $call = null,
        public readonly ?string $link = null,
    ) {
    }

    public function withCall(?CallBrief $call): self
    {
        return new self($this->id, $this->callId, $this->when, $this->alerts, $this->callerName, $this->callerNumber, $this->calleeName, $this->calleeNumber, $this->summary, $this->sentiment, $this->sentimentScore, $this->topics, $this->holder, $call, $this->link);
    }

    public function __toString(): string
    {
        return sprintf("AlertBrief(id='%s', when='%s')", $this->id, $this->when?->format(DATE_ATOM) ?? '');
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'when' => $this->when?->format(DATE_ATOM)];
    }
}
