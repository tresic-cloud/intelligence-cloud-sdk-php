<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

use IntelligenceCloud\Exception\InvalidRequestError;

/** @internal */
final class Ids
{
    /** An id that may go into an app link or a key: letters, digits, "-" and "_", 1 to 128 characters. */
    public static function isPlain(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }

    /**
     * A value that goes into a URL path: non-empty, not "." or "..", at most 128 characters, and none of
     * "/", "\\", "?", "#", "%", whitespace or control characters. Anything else could reach another
     * resource (an HTTP client or proxy normalises "..") or end the path early.
     */
    public static function isPathSafe(mixed $value): bool
    {
        // "1" and a decimal such as "1.5" are what PHP makes of true and 1.5 when a file without
        // declare(strict_types=1) passes them as an id: refused, since no id looks like that.
        return is_string($value) && $value !== '' && $value !== '.' && $value !== '..' && $value !== '1'
            && preg_match('/\A-?[0-9]+\.[0-9]+\z/', $value) !== 1
            && preg_match('/\A[^\/\\\\?#%\s\p{Z}\x{FEFF}\x00-\x1f\x{7f}-\x{9f}]{1,128}\z/u', $value) === 1;
    }

    /** @throws InvalidRequestError */
    public static function requirePath(mixed $value, string $name): string
    {
        if (!self::isPathSafe($value)) {
            throw new InvalidRequestError($name . ': an id of at most 128 characters without "/", "\\", "?", "#", "%", spaces or control characters, and not "." or ".."');
        }
        return $value;
    }

    public static function isUuid(string $value): bool
    {
        return (bool) preg_match('/\A[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $value);
    }
}
