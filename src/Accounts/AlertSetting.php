<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** One alert's settings. null keeps what the rule has (or the default level on a new rule). */
final class AlertSetting
{
    /**
     * @param iterable<string>|null $phrases a generator is read once
     * @param int|null $sentimentBelow a whole number from -100 to -1
     */
    public function __construct(
        public readonly ?iterable $phrases = null,
        public readonly ?int $sentimentBelow = null,
    ) {
    }
}
