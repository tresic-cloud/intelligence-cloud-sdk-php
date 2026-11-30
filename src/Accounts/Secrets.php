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
     * credential or auth replaced by "***", at any depth (lists are walked item by item).
     *
     * @param array<array-key,mixed> $tree
     * @return array<array-key,mixed>
     */
    public static function mask(#[\SensitiveParameter] array $tree): array
    {
        $out = [];
        foreach ($tree as $k => $v) {
            $out[$k] = is_string($k) && self::isSecretName($k) ? self::MASK : (is_array($v) ? self::mask($v) : $v);
        }
        return $out;
    }
}
