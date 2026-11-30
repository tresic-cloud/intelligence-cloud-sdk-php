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
    public ?\DateTimeImmutable $refreshedAt = null;
    /** @var array{name:?string,value:?string}|null */
    public ?array $ssoTxtRecord = null;
    /** @var list<string> */
    public array $created = [];
    /** @var list<string> */
    public array $existing = [];

    public function __construct(public string $companyId)
    {
    }

    /** @return array<string,mixed> the fields a Customer shows, as they are now */
    public function fields(): array
    {
        return [
            'management' => $this->management?->freeze(),
            'teams' => array_map(static fn (TeamDraft $t) => $t->freeze(), $this->teams),
            'pending' => $this->pending,
            'ssoDomainId' => $this->ssoDomainId,
            'ssoTxtRecord' => $this->ssoTxtRecord,
            'created' => $this->created,
            'existing' => $this->existing,
            'refreshedAt' => $this->refreshedAt,
        ];
    }

    public function freeze(): Customer
    {
        $f = $this->fields();
        return new Customer($this->companyId, $f['management'], $f['teams'], $f['pending'], $f['ssoDomainId'], $f['ssoTxtRecord'], $f['created'], $f['existing'], $this, $f['refreshedAt']);
    }

    /** Take the layout of a freshly read draft (management, teams, pending, SSO), keeping this draft's created and existing lists. */
    public function replaceLayoutFrom(self $fresh): void
    {
        $this->management = $fresh->management;
        $this->teams = $fresh->teams;
        $this->pending = $fresh->pending;
        $this->ssoDomainId = $fresh->ssoDomainId;
        $this->ssoTxtRecord = $fresh->ssoTxtRecord;
        $this->refreshedAt = $fresh->refreshedAt;
    }

    /** A draft from a Customer that has none (one built by hand, or restored from storage). */
    public static function fromCustomer(Customer $c): self
    {
        $d = new self($c->companyId);
        $team = static function (Team $t): TeamDraft {
            $x = new TeamDraft($t->locationId, $t->name, $t->kind);
            $x->groups = ['customer_threats' => $t->groups->customerThreats, 'upset_customers' => $t->groups->upsetCustomers,
                'low_sentiment_calls' => $t->groups->lowSentimentCalls, 'insights_hub_access' => $t->groups->insightsHubAccess,
                'weekly_reports' => $t->groups->weeklyReports];
            $x->rules = ['customer_threat' => $t->rules->customerThreat, 'upset_customer' => $t->rules->upsetCustomer, 'low_sentiment' => $t->rules->lowSentiment];
            $x->connectorId = $t->connectorId;
            $x->connectorStatus = $t->connectorStatus;
            $x->connectorStateReason = $t->connectorStateReason;
            return $x;
        };
        $d->management = $c->management !== null ? $team($c->management) : null;
        $d->teams = array_map($team, $c->teams);
        $d->pending = $c->pending;
        $d->ssoDomainId = $c->ssoDomainId;
        $d->ssoTxtRecord = $c->ssoTxtRecord;
        $d->created = $c->created;
        $d->existing = $c->existing;
        $d->refreshedAt = $c->refreshedAt;
        return $d;
    }
}
