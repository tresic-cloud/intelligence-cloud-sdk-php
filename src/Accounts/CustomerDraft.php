<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** @internal A customer while a helper builds it; frozen into a Customer for the caller. */
final class CustomerDraft
{
    public ?TeamDraft $management = null;
    /** @var list<TeamDraft> */
    public array $teams = [];
    /** @var list<string> */
    public array $pending = [];
    public ?string $ssoDomainId = null;
    /** @var array{name:?string,value:?string}|null */
    public ?array $ssoTxtRecord = null;
    /** @var list<string> */
    public array $created = [];
    /** @var list<string> */
    public array $existing = [];

    public function __construct(public string $companyId)
    {
    }

    public function freeze(): Customer
    {
        return new Customer(
            $this->companyId,
            $this->management?->freeze(),
            array_map(static fn (TeamDraft $t) => $t->freeze(), $this->teams),
            $this->pending,
            $this->ssoDomainId,
            $this->ssoTxtRecord,
            $this->created,
            $this->existing,
        );
    }
}
