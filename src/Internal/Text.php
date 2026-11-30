<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

/** @internal UTF-8 helpers that need no mbstring: the SDK has no hard requirement on that extension. */
final class Text
{
    /** Length in characters (code points); a string that is not valid UTF-8 counts its bytes. */
    public static function length(string $s): int
    {
        $n = preg_match_all('/./su', $s);
        return $n === false ? strlen($s) : $n;
    }

    /** The last $n characters. */
    public static function tail(string $s, int $n): string
    {
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY);
        return $chars === false ? substr($s, -$n) : implode('', array_slice($chars, -$n));
    }

    /** The 16-bit big-endian code-unit form of a valid UTF-8 string, for ordering as RFC 8785 requires. */
    public static function utf16be(string $s): string
    {
        $out = '';
        foreach (preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $cp = self::codePoint($ch);
            if ($cp >= 0x10000) {
                $cp -= 0x10000;
                $out .= pack('nn', 0xD800 | ($cp >> 10), 0xDC00 | ($cp & 0x3FF));
            } else {
                $out .= pack('n', $cp);
            }
        }
        return $out;
    }

    private static function codePoint(string $ch): int
    {
        $b = array_values(unpack('C*', $ch));
        return match (count($b)) {
            1 => $b[0],
            2 => (($b[0] & 0x1F) << 6) | ($b[1] & 0x3F),
            3 => (($b[0] & 0x0F) << 12) | (($b[1] & 0x3F) << 6) | ($b[2] & 0x3F),
            default => (($b[0] & 0x07) << 18) | (($b[1] & 0x3F) << 12) | (($b[2] & 0x3F) << 6) | ($b[3] & 0x3F),
        };
    }
}
