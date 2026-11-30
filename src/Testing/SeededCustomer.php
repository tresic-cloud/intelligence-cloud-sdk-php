<?php

declare(strict_types=1);

namespace IntelligenceCloud\Testing;

use IntelligenceCloud\Accounts\Customer;

/** What `FakeApi::seedCustomer()` built: the customer and the people's ids by email. */
final class SeededCustomer
{
    /**
     * @param array<string,string> $baseUsers email => user id
     * @param array<string,string> $managers email => user id
     */
    public function __construct(
        public readonly Customer $customer,
        public readonly array $baseUsers = [],
        public readonly array $managers = [],
    ) {
    }

    public function companyId(): string
    {
        return $this->customer->companyId;
    }
}
