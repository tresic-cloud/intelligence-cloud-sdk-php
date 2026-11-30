<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

use IntelligenceCloud\Api\Mappings;

/** @internal One person across the customer's locations, as read back. */
final class PersonRecord
{
    public ?string $department = null;
    public ?string $invitedAt = null;
    public ?string $inviteExpiresAt = null;
    /** @var array<string,array{products:list<string>,groups:list<string>}> location id => products and group names */
    public array $locs = [];
    /** @var list<array<string,mixed>> */
    public array $mappings = [];
    public string $license = 'other';
    /** @var list<string> */
    public array $teams = [];

    public function __construct(public string $id, public string $email, public ?string $status)
    {
    }

    /** @return list<string> */
    public function numbers(?string $connectorId = null): array
    {
        return Mappings::numbersFor($this->mappings, $connectorId);
    }

    public function active(): bool
    {
        return $this->status !== 'deactivated';
    }
}
