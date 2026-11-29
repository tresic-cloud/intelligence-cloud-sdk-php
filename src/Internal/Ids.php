<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

/** @internal */
final class Ids
{
    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value);
    }
}
