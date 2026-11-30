<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

use IntelligenceCloud\Client;

/** @internal The step a helper has reached and how to show its result so far. */
final class Run
{
    public string $step = 'start';
    public readonly int $start;

    /** @param \Closure():mixed $snapshot the result so far, as the helper returns it */
    public function __construct(Client $client, public readonly \Closure $snapshot)
    {
        $this->start = $client->writeCount();
    }
}
