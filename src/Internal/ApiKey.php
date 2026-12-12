<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

/**
 * @internal The client-side check of an Intelligence Cloud API key, and the redaction of keys in text.
 *
 * A key is `icl_<env>_<12 lookup id>_<43 secret>_<6 checksum>`: env is live, stg or dev; every part is
 * base62 (0-9A-Za-z); the checksum is the CRC-32 (IEEE) of everything before the last underscore, in
 * base62 (ASCII order), left-padded with "0" to six characters. The check catches a key that was cut
 * short, mistyped or pasted with extra characters before any request is sent. It cannot tell whether
 * the key is active: only the API knows that.
 */
final class ApiKey
{
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const SHAPE = '/\Aicl_(?:live|stg|dev)_[0-9A-Za-z]{12}_[0-9A-Za-z]{43}_([0-9A-Za-z]{6})\z/';

    /** True when $key has the shape of a key and its checksum matches. */
    public static function isValid(#[\SensitiveParameter] string $key): bool
    {
        if (preg_match(self::SHAPE, $key, $m) !== 1) {
            return false;
        }
        $body = substr($key, 0, strrpos($key, '_'));
        return hash_equals(self::checksum($body), $m[1]);
    }

    /** The six-character checksum of the text before a key's last underscore. */
    public static function checksum(string $body): string
    {
        $n = crc32($body) & 0xFFFFFFFF;
        $out = '';
        do {
            $out = self::ALPHABET[$n % 62] . $out;
            $n = intdiv($n, 62);
        } while ($n > 0);
        return str_pad($out, 6, '0', STR_PAD_LEFT);
    }

    /**
     * $text with every API key replaced: a key-shaped value keeps its environment and lookup id
     * (`icl_live_AbCdEfGhIjKl_[REDACTED]`), anything else starting `icl_` becomes `icl_[REDACTED]`.
     */
    public static function redact(string $text): string
    {
        if (!str_contains($text, 'icl_')) {
            return $text;
        }
        return (string) preg_replace_callback('/icl_[A-Za-z0-9]+_[A-Za-z0-9_]*(?:\[REDACTED\])?/', static function (array $m): string {
            if (preg_match('/\Aicl_[A-Za-z0-9]+_[A-Za-z0-9]{12}_\[REDACTED\]\z/', $m[0]) === 1) {
                return $m[0]; // already redacted
            }
            if (preg_match('/\Aicl_([A-Za-z0-9]+)_([A-Za-z0-9]{12})_/', $m[0], $p) === 1) {
                return sprintf('icl_%s_%s_[REDACTED]', $p[1], $p[2]);
            }
            return 'icl_[REDACTED]';
        }, $text);
    }
}
