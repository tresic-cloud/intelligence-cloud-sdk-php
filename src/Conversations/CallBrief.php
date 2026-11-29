<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

/**
 * One call, without transcript or recording. Its debug form (var_dump, print_r) and string form
 * show only the id and time: the call's content never reaches a log by accident.
 */
final class CallBrief implements \Stringable
{
    /**
     * @param string|null $direction inbound, outbound, internal, missed, forwarded or unknown
     * @param string|null $callerNumber last four digits unless the client has maskNumbers: false
     * @param list<string> $keyPoints from brief(); empty in list results
     * @param list<TaskBrief> $tasks from brief(); see taskCount in list results
     * @param list<string> $topics
     * @param list<string> $alerts names of the alerts the call raised (brief() only)
     * @param string|null $link the call's page in the app (an id-only address)
     */
    public function __construct(
        public readonly string $id,
        public readonly ?\DateTimeImmutable $when = null,
        public readonly ?string $direction = null,
        public readonly ?string $status = null,
        public readonly ?int $durationSeconds = null,
        public readonly ?string $callerName = null,
        public readonly ?string $callerNumber = null,
        public readonly ?string $calleeName = null,
        public readonly ?string $calleeNumber = null,
        public readonly ?string $summary = null,
        public readonly array $keyPoints = [],
        public readonly array $tasks = [],
        public readonly ?int $taskCount = null,
        public readonly ?string $sentiment = null,
        public readonly ?int $sentimentScore = null,
        public readonly array $topics = [],
        public readonly array $alerts = [],
        public readonly ?string $locationId = null,
        public readonly ?string $link = null,
    ) {
    }

    public function __toString(): string
    {
        return sprintf("CallBrief(id='%s', when='%s')", $this->id, $this->when?->format(DATE_ATOM) ?? '');
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'when' => $this->when?->format(DATE_ATOM)];
    }
}
