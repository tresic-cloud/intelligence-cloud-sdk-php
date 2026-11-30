<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

/** @internal Which setting names hold a secret, and how to show a settings tree without them. */
final class Secrets
{
    public const MASK = '***';
    private const WORDS = ['key', 'secret', 'token', 'password', 'passwd', 'pwd', 'credential', 'auth'];

    public static function isSecretName(int|string $name): bool
    {
        $low = strtolower((string) $name);
        foreach (self::WORDS as $w) {
            if (str_contains($low, $w)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The tree with every value whose name contains key, secret, token, password, passwd, pwd,
     * credential or auth replaced by "***", and the path of every value named url, webhook_url or *_url hidden, at any depth (lists are walked item by item).
     *
     * @param array<array-key,mixed> $tree
     * @return array<array-key,mixed>
     */
    public static function mask(#[\SensitiveParameter] array $tree): array
    {
        $out = [];
        foreach ($tree as $k => $v) {
            if (is_string($k) && self::isSecretName($k)) {
                $out[$k] = self::MASK;
            } elseif (is_string($k) && is_string($v) && preg_match('/(?:\A|_)url\z/i', $k) === 1) {
                $out[$k] = self::maskUrl($v);
            } else {
                $out[$k] = is_array($v) ? self::mask($v) : $v;
            }
        }
        return $out;
    }

    /** A web address with its path (where a webhook token sits), query and fragment hidden: https://host/*** */
    public static function maskUrl(#[\SensitiveParameter] string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || !isset($p['scheme'], $p['host'])) {
            return self::MASK;
        }
        $hasMore = (isset($p['path']) && $p['path'] !== '' && $p['path'] !== '/') || isset($p['query']) || isset($p['fragment']);
        return $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . ($hasMore ? '/' . self::MASK : '');
    }
}
