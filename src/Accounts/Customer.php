<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/**
 * A customer as read back: one company with a Management location and its teams. A Customer is a
 * snapshot. Helpers that take one re-read the layout from its company id, so one you hold from
 * before an `addTeam` or `setConnector` is never stale.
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
    ) {
    }
}
