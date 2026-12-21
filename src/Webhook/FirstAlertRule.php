<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

/**
 * One rule that fired, from `alert.rules` of a First Alert event (highest priority first). A value
 * the delivery does not carry, or carries with the wrong JSON type, is null. `$matched` lists the
 * conditions that matched, for example `Sentiment < -40`; it is empty in a restricted body.
 */
final class FirstAlertRule
{
    /** @param list<string> $matched */
    public function __construct(
        public readonly ?string $id,
        public readonly ?string $name,
        /** `critical`, `high`, `medium` or `low`. */
        public readonly ?string $priority,
        public readonly array $matched = [],
    ) {
    }
}
