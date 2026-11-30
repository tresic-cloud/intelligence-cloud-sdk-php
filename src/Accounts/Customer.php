<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/**
 * A customer as read back: one company with a Management location and its teams.
 *
 * The public fields read through to the live state. A Customer you got from a helper (createCustomer,
 * getCustomer) is kept current inside this process: after `addTeam`, `$customer->teams` has the new team;
 * after `setAlerts` or `setConnector`, `pending` and each team's rules and connector are the new ones, as
 * in the other SDKs. Each access returns fresh read-only value objects, so keep the result of
 * `$customer->teams` in a variable if you read it twice. A Customer you build yourself, or restore from
 * serialized form, holds the values it was given.
 *
 * A helper that takes a Customer first makes one cheap live read (the company's location list) and
 * reads the layout again if teams or Management differ from what the Customer holds; it takes group and
 * rule ids from a live listing of each team it touches, never from the object. A Customer whose teams
 * do not belong to its company is refused. A company id makes the helper read the whole layout.
 *
 * @property-read Team|null $management
 * @property-read list<Team> $teams
 * @property-read list<string> $pending items still to do: "customer_threat" and "upset_customer" until
 *        their phrases arrive (setAlerts) and, for a layout this SDK does not recognise, what is missing
 * @property-read string|null $ssoDomainId
 * @property-read array{name:?string,value:?string}|null $ssoTxtRecord the customer's DNS record for the SSO domain
 * @property-read list<string> $created
 * @property-read list<string> $existing
 * @property-read \DateTimeImmutable|null $refreshedAt when the layout was last read or checked against the live location list
 */
final class Customer implements \JsonSerializable
{
    /** @var array<string,mixed> */
    private array $values;

    /**
     * @param list<Team> $teams
     * @param list<string> $pending
     * @param array{name:?string,value:?string}|null $ssoTxtRecord
     * @param list<string> $created
     * @param list<string> $existing
     */
    public function __construct(
        public readonly string $companyId,
        ?Team $management = null,
        array $teams = [],
        array $pending = [],
        ?string $ssoDomainId = null,
        ?array $ssoTxtRecord = null,
        array $created = [],
        array $existing = [],
        private readonly ?CustomerDraft $live = null,
        ?\DateTimeImmutable $refreshedAt = null,
    ) {
        $this->values = ['management' => $management, 'teams' => $teams, 'pending' => $pending, 'ssoDomainId' => $ssoDomainId,
            'ssoTxtRecord' => $ssoTxtRecord, 'created' => $created, 'existing' => $existing, 'refreshedAt' => $refreshedAt];
    }

    /** @internal the layout the helpers keep current */
    public function live(): ?CustomerDraft
    {
        return $this->live;
    }

    public function __get(string $name): mixed
    {
        if (!array_key_exists($name, $this->values)) {
            trigger_error(sprintf('Undefined property: %s::$%s', self::class, $name), E_USER_WARNING);
            return null;
        }
        return $this->live !== null ? $this->live->fields()[$name] : $this->values[$name];
    }

    public function __isset(string $name): bool
    {
        return array_key_exists($name, $this->values) && $this->__get($name) !== null;
    }

    public function __set(string $name, mixed $value): void
    {
        throw new \LogicException('A Customer is read-only: read the layout again with getCustomer().');
    }

    /** @return array<string,mixed> the fields as they are now */
    private function fields(): array
    {
        return $this->live !== null ? $this->live->fields() : $this->values;
    }

    /** @return array<string,mixed> */
    public function jsonSerialize(): array
    {
        return ['companyId' => $this->companyId] + $this->fields();
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array<string,mixed> */
    public function __serialize(): array
    {
        return ['companyId' => $this->companyId] + $this->fields();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        $this->live = null;
        (function () use ($data): void {
            $this->companyId = (string) $data['companyId'];
        })->call($this);
        $this->values = array_intersect_key($data, array_flip(['management', 'teams', 'pending', 'ssoDomainId', 'ssoTxtRecord', 'created', 'existing', 'refreshedAt']));
    }
}
