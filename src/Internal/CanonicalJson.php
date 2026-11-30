<?php

declare(strict_types=1);

namespace IntelligenceCloud\Internal;

use IntelligenceCloud\Exception\WebhookPayloadError;

/**
 * RFC 8785 (JSON Canonicalization Scheme): the text a delivery key is hashed from, the same in every SDK.
 *
 * - object keys sorted by UTF-16 code units; no whitespace; UTF-8 output;
 * - numbers are IEEE-754 doubles written as ECMAScript writes them (1.0 is 1, 1E2 is 100, -0 is 0,
 *   1e21 is 1e+21, 1e-7 is 1e-7, 1e16 is 10000000000000000);
 * - strings carry only the mandatory escapes (", \, and control characters: \b \f \n \r \t, otherwise
 *   \u00xx in lower case); "/" and non-ASCII characters are written as they are.
 *
 * Refused (WebhookPayloadError): invalid UTF-8 and lone surrogates (json_decode refuses them), duplicate
 * object keys, numbers that are not finite.
 *
 * @internal
 */
final class CanonicalJson
{
    /**
     * Decode a JSON text keeping objects (stdClass) distinct from arrays.
     *
     * @throws WebhookPayloadError
     */
    public static function decode(string $raw): mixed
    {
        self::refuseDuplicateKeys($raw);
        try {
            return json_decode($raw, false, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new WebhookPayloadError('The body is not valid JSON (UTF-8, no lone surrogates, no NaN or Infinity).');
        }
    }

    /**
     * A tree from an already decoded array: a list is an array, any other non-empty array an object. (An empty
     * PHP array is an array: decode the raw text to keep an empty object.)
     */
    public static function fromArray(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if ($v === [] || array_is_list($v)) {
            return array_map(self::fromArray(...), $v);
        }
        $o = new \stdClass();
        foreach ($v as $k => $x) {
            $o->{(string) $k} = self::fromArray($x);
        }
        return $o;
    }

    /**
     * Keep only what the projection tree (see Projector) keeps, on a tree that has objects.
     *
     * @param mixed $tree
     */
    public static function project(mixed $value, mixed $tree): mixed
    {
        if ($tree === 1 || $value === null || !is_array($tree)) {
            return $value;
        }
        if (isset($tree['a'])) {
            if (!is_array($value)) {
                return $value;
            }
            return array_map(static fn ($v) => self::project($v, $tree['a']), $value);
        }
        if (isset($tree['o'])) {
            if (!$value instanceof \stdClass || !empty($tree['x'])) {
                return $value;
            }
            $out = new \stdClass();
            foreach ($tree['o'] as $key => $sub) {
                $k = (string) $key;
                if (property_exists($value, $k)) {
                    $out->$k = self::project($value->$k, $sub);
                }
            }
            return $out;
        }
        return $value;
    }

    /** @throws WebhookPayloadError */
    public static function serialize(mixed $v): string
    {
        if ($v === null) {
            return 'null';
        }
        if ($v === true) {
            return 'true';
        }
        if ($v === false) {
            return 'false';
        }
        if (is_int($v) || is_float($v)) {
            return self::number((float) $v);
        }
        if (is_string($v)) {
            return self::string($v);
        }
        if ($v instanceof \stdClass) {
            $keys = array_map('strval', array_keys(get_object_vars($v)));
            usort($keys, static fn (string $a, string $b): int => strcmp(self::utf16($a), self::utf16($b)));
            $parts = [];
            foreach ($keys as $k) {
                $parts[] = self::string($k) . ':' . self::serialize($v->$k);
            }
            return '{' . implode(',', $parts) . '}';
        }
        if (is_array($v)) {
            return '[' . implode(',', array_map(self::serialize(...), array_values($v))) . ']';
        }
        throw new WebhookPayloadError('A value that is not JSON.');
    }

    /** ECMAScript Number::toString for a finite double. */
    public static function number(float $x): string
    {
        if (is_nan($x) || is_infinite($x)) {
            throw new WebhookPayloadError('A number that is not finite.');
        }
        if ($x === 0.0) {
            return '0'; // also -0
        }
        $sign = $x < 0 ? '-' : '';
        $a = abs($x);
        $str = '';
        for ($p = 1; $p <= 17; $p++) {
            $str = sprintf('%.' . ($p - 1) . 'e', $a);
            if ((float) $str === $a) {
                break;
            }
        }
        [$mant, $exp] = explode('e', $str);
        $digits = rtrim(str_replace('.', '', $mant), '0');
        $digits = $digits === '' ? '0' : $digits;
        $k = strlen($digits);
        $n = (int) $exp + 1; // the value is 0.<digits> x 10^n
        if ($k <= $n && $n <= 21) {
            $out = $digits . str_repeat('0', $n - $k);
        } elseif (0 < $n && $n <= 21) {
            $out = substr($digits, 0, $n) . '.' . substr($digits, $n);
        } elseif (-6 < $n && $n <= 0) {
            $out = '0.' . str_repeat('0', -$n) . $digits;
        } else {
            $e = $n - 1;
            $es = ($e < 0 ? '-' : '+') . abs($e);
            $out = $k === 1 ? $digits . 'e' . $es : $digits[0] . '.' . substr($digits, 1) . 'e' . $es;
        }
        return $sign . $out;
    }

    private static function string(string $s): string
    {
        return '"' . preg_replace_callback('/["\\\\\x00-\x1f]/', static function (array $m): string {
            return match ($m[0]) {
                '"' => '\\"',
                '\\' => '\\\\',
                "\x08" => '\\b',
                "\x0c" => '\\f',
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                default => sprintf('\\u%04x', ord($m[0])),
            };
        }, $s) . '"';
    }

    /** UTF-16BE bytes of a UTF-8 string: byte order is code unit order. */
    private static function utf16(string $s): string
    {
        return (string) mb_convert_encoding($s, 'UTF-16BE', 'UTF-8');
    }

    /** @throws WebhookPayloadError */
    private static function refuseDuplicateKeys(string $raw): void
    {
        $n = strlen($raw);
        $stack = [];
        for ($i = 0; $i < $n; $i++) {
            $c = $raw[$i];
            if ($c === '"') {
                $j = $i + 1;
                while ($j < $n && $raw[$j] !== '"') {
                    $j += $raw[$j] === '\\' ? 2 : 1;
                }
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['o'] && $stack[$top]['expect']) {
                    $key = json_decode(substr($raw, $i, $j - $i + 1));
                    if (is_string($key)) {
                        if (isset($stack[$top]['keys'][$key])) {
                            throw new WebhookPayloadError('The body has a duplicate object key.');
                        }
                        $stack[$top]['keys'][$key] = true;
                    }
                    $stack[$top]['expect'] = false;
                }
                $i = $j;
            } elseif ($c === '{') {
                $stack[] = ['o' => true, 'expect' => true, 'keys' => []];
            } elseif ($c === '[') {
                $stack[] = ['o' => false, 'expect' => false, 'keys' => []];
            } elseif ($c === '}' || $c === ']') {
                array_pop($stack);
            } elseif ($c === ',') {
                $top = count($stack) - 1;
                if ($top >= 0 && $stack[$top]['o']) {
                    $stack[$top]['expect'] = true;
                }
            }
        }
    }
}
