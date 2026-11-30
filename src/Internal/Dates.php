<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

use IntelligenceCloud\Exception\InvalidRequestError;

/** @internal */
final class Dates
{
    private const RFC3339 = '/^\d{4}-\d{2}-\d{2}[Tt]\d{2}:\d{2}:\d{2}(\.\d+)?([Zz]|[+-]\d{2}:\d{2})$/';

    /**
     * A full RFC 3339 timestamp. DateTimeInterface values and strings are converted to UTC
     * (`2026-11-01T06:00:00Z`) unless $keepOffset is true. Date-only strings are refused.
     */
    public static function timestamp(mixed $value, string $name, bool $keepOffset = false): string
    {
        if ($value instanceof \DateTimeInterface) {
            if ($keepOffset) {
                return $value->format('Y-m-d\TH:i:sP');
            }
            return \DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        $dt = is_string($value) ? self::parseTimestamp($value) : null;
        if ($dt === null) {
            throw new InvalidRequestError(sprintf(
                '%s needs a full RFC 3339 timestamp, e.g. 2026-11-01T00:00:00Z (a date alone is refused by the API).',
                $name,
            ));
        }
        if ($keepOffset) {
            return $value;
        }
        return $dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Parse an RFC 3339 date-time strictly: seconds, "T" (or "t"), "Z" or +-HH:MM, and a real calendar date and
     * time (2026-02-30 is refused, not moved to March). Returns null when it is not one.
     */
    public static function parseTimestamp(string $value): ?\DateTimeImmutable
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})[Tt](\d{2}):(\d{2}):(\d{2})(\.\d+)?([Zz]|[+-](\d{2}):(\d{2}))$/', $value, $m)) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            return null;
        }
        if (isset($m[9]) && ((int) $m[9] > 23 || (int) $m[10] > 59)) {
            return null;
        }
        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /** A calendar date "YYYY-MM-DD" that exists, as a midnight in $tz, or null. */
    public static function parseDate(string $value, ?\DateTimeZone $tz = null): ?\DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz);
        return $d !== false && $d->format('Y-m-d') === $value ? $d : null;
    }

    /** A calendar date `YYYY-MM-DD`. */
    public static function date(mixed $value, string $name): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if (!is_string($value) || self::parseDate($value) === null) {
            throw new InvalidRequestError(sprintf('%s needs a date in the form YYYY-MM-DD.', $name));
        }
        return $value;
    }
}
