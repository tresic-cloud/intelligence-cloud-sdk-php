<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** @internal A team while a helper builds it; frozen into a Team for the caller. */
final class TeamDraft
{
    /** @var array<string,?string> group field => id */
    public array $groups = [];
    /** @var array<string,?string> rule key => id */
    public array $rules = [];
    /** The helper call that last read this team's groups and rules (not read again in the same call). */
    public ?object $readInCall = null;
    public ?string $connectorId = null;
    public ?string $connectorStatus = null;
    public ?string $connectorStateReason = null;

    public function __construct(public string $locationId, public string $name, public string $kind = 'team')
    {
    }

    public function group(string $field): ?string
    {
        return $this->groups[$field] ?? null;
    }

    public function rule(string $key): ?string
    {
        return $this->rules[$key] ?? null;
    }

    /** @param array<string,mixed> $conn */
    public function setConnector(array $conn): void
    {
        $this->connectorId = isset($conn['id']) ? (string) $conn['id'] : null;
        $this->connectorStatus = isset($conn['status']) ? (string) $conn['status'] : null;
        $this->connectorStateReason = isset($conn['state_reason']) ? (string) $conn['state_reason'] : null;
    }

    public function freeze(): Team
    {
        return new Team(
            $this->locationId,
            $this->name,
            $this->kind,
            new TeamGroups(
                $this->group('customer_threats'),
                $this->group('upset_customers'),
                $this->group('low_sentiment_calls'),
                $this->group('insights_hub_access'),
                $this->group('weekly_reports'),
            ),
            new TeamRules($this->rule('customer_threat'), $this->rule('upset_customer'), $this->rule('low_sentiment')),
            $this->connectorId,
            $this->connectorStatus,
            $this->connectorStateReason,
        );
    }
}
