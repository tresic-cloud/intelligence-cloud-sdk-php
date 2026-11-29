<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

final class LineDiff
{
    /**
     * @param list<string> $add
     * @param list<string> $remove
     */
    public function __construct(public readonly array $add = [], public readonly array $remove = [])
    {
    }

    public function isEmpty(): bool
    {
        return $this->add === [] && $this->remove === [];
    }
}
