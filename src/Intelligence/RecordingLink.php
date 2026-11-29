<?php

declare(strict_types=1);

namespace IntelligenceCloud\Intelligence;

/**
 * A signed link to the call's audio (WAV). Fetch it with no Authorization header; Range requests
 * work. It expires 120 minutes after issue. Anyone holding it can download the audio: never log it.
 *
 * `$link->url` reads the link. It is not a property of the object, so var_dump, print_r,
 * var_export, json_encode and serialize never show it.
 *
 * @property-read string $url
 */
final class RecordingLink
{
    /** @var \WeakMap<object, string>|null */
    private static ?\WeakMap $vault = null;
    private readonly object $handle;

    public function __construct(#[\SensitiveParameter] string $url, public readonly ?\DateTimeImmutable $expiresAt)
    {
        $this->handle = new \stdClass();
        self::$vault ??= new \WeakMap();
        self::$vault[$this->handle] = $url;
    }

    public function __get(string $name): string
    {
        if ($name === 'url') {
            return self::$vault[$this->handle];
        }
        throw new \Error(sprintf('Undefined property: %s::$%s', self::class, $name));
    }

    public function __isset(string $name): bool
    {
        return $name === 'url';
    }

    /** @return array<string,string|null> */
    public function __debugInfo(): array
    {
        return ['url' => '<redacted>', 'expiresAt' => $this->expiresAt?->format(DATE_ATOM)];
    }

    /** @return array<string,string|null> */
    public function __serialize(): array
    {
        return $this->__debugInfo();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A RecordingLink cannot be restored from serialized form.');
    }
}
