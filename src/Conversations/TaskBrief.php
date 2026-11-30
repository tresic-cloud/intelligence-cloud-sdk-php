<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

final class TaskBrief implements \Stringable
{
    public function __construct(
        public readonly string $id,
        public readonly ?string $title = null,
        public readonly ?string $status = null,
        public readonly ?string $dueDate = null,
        public readonly ?string $callId = null,
        public readonly ?string $description = null,
    ) {
    }

    public function __toString(): string
    {
        return sprintf('TaskBrief(id=%s, status=%s, dueDate=%s)', $this->id, (string) $this->status, (string) $this->dueDate);
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'status' => $this->status, 'dueDate' => $this->dueDate];
    }
}
