<?php

declare(strict_types=1);

namespace IntelligenceCloud\Conversations;

/** One team's counts, alerts, open tasks and briefs for a window. */
final class TeamView
{
    /**
     * @param string $team location id
     * @param array<string,int> $counts
     * @param list<AlertBrief> $alerts
     * @param list<TaskBrief> $openTasks
     * @param list<CallBrief> $briefs
     */
    public function __construct(
        public readonly string $team,
        public readonly \DateTimeImmutable $since,
        public readonly \DateTimeImmutable $until,
        public readonly array $counts = [],
        public readonly array $alerts = [],
        public readonly array $openTasks = [],
        public readonly array $briefs = [],
    ) {
    }
}
