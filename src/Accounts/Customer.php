<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/**
 * A customer as read back: one company with a Management location and its teams.
 *
 * A helper that takes a Customer uses it as it is, with no request: the Customer you got from a helper
 * (createCustomer, getCustomer) is kept up to date inside this process by `addTeam`, `setAlerts` and
 * `setConnector`, as in the other SDKs. A company id makes the helper read the layout first. After
 * another process has changed the customer, read it again with `getCustomer`. The public fields are a
 * snapshot from when the helper returned.
 */
final class Customer
{
    /**
     * @param list<Team> $teams
     * @param list<string> $pending items still to do: "customer_threat" and "upset_customer" until
     *        their phrases arrive (setAlerts) and, for a layout this SDK does not recognise, what is missing
     * @param array{name:?string,value:?string}|null $ssoTxtRecord the customer's DNS record for the SSO domain
     * @param list<string> $created
     * @param list<string> $existing
     */
    public function __construct(
        public readonly string $companyId,
        public readonly ?Team $management = null,
        public readonly array $teams = [],
        public readonly array $pending = [],
        public readonly ?string $ssoDomainId = null,
        public readonly ?array $ssoTxtRecord = null,
        public readonly array $created = [],
        public readonly array $existing = [],
        private readonly ?CustomerDraft $live = null,
    ) {
    }

    /** @internal the layout the helpers keep current */
    public function live(): ?CustomerDraft
    {
        return $this->live;
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return ['companyId' => $this->companyId, 'management' => $this->management, 'teams' => $this->teams, 'pending' => $this->pending,
            'ssoDomainId' => $this->ssoDomainId, 'ssoTxtRecord' => $this->ssoTxtRecord, 'created' => $this->created, 'existing' => $this->existing];
    }
}
