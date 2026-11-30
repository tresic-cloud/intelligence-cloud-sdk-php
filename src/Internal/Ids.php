<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

/** @internal */
final class Ids
{
    /** An id that may go into an app link or a key: letters, digits, "-" and "_", 1 to 128 characters. */
    public static function isPlain(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value);
    }
}
