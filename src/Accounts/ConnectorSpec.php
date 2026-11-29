<?php

declare(strict_types=1);

namespace IntelligenceCloud\Accounts;

use IntelligenceCloud\Exception\InvalidRequestError;

/**
 * A connection to a phone system. `$type` is the platform as the API names it
 * (`$ic->connectors->listConnectorTypes()`); the config is that platform's own settings, sent to
 * the API as given. The connection key is sent when the connector is created or repaired and is
 * never kept, logged or shown: give it in full each time.
 *
 * Values whose names contain key, secret, token, password, passwd, pwd, credential or auth, at any
 * depth, are held outside the object's properties and shown as "***" by var_dump, print_r,
 * var_export, json_encode, a string cast, serialize() and exception messages and traces.
 * `config()` returns the real values, for the SDK to send.
 */
final class ConnectorSpec implements \JsonSerializable, \Stringable
{
    /** @var \WeakMap<object, array<string,mixed>>|null */
    private static ?\WeakMap $vault = null;

    public readonly string $type;
    /** Default "<team name> phone system". */
    public readonly ?string $name;
    /** Seconds to wait for a new connector to settle. */
    public readonly float $timeout;
    private readonly object $handle;

    /** @param array<string,mixed> $config */
    public function __construct(string $type, #[\SensitiveParameter] array $config, ?string $name = null, float $timeout = 600.0)
    {
        if (trim($type) === '') {
            throw new InvalidRequestError('ConnectorSpec.type is required');
        }
        if ($config !== [] && array_is_list($config)) {
            throw new InvalidRequestError('ConnectorSpec.config must be a map of setting names to values');
        }
        try {
            json_encode($config, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            // No previous and no value: the config can hold a connection key.
            throw new InvalidRequestError('ConnectorSpec.config cannot be encoded as JSON (invalid UTF-8 in a value?)');
        }
        $this->type = $type;
        $this->name = $name;
        $this->timeout = $timeout;
        $this->handle = new \stdClass();
        self::$vault ??= new \WeakMap();
        self::$vault[$this->handle] = $config;
    }

    /** The documented phone system: its API root (ending in /ns-api/v2), domain and a read/write key. */
    public static function netsapiens(string $apiUrl, string $domain, #[\SensitiveParameter] string $apiKey, ?string $name = null, float $timeout = 600.0): self
    {
        return new self('netsapiens', ['api_url' => $apiUrl, 'domain' => $domain, 'api_key' => $apiKey], $name, $timeout);
    }

    /**
     * The settings as given, secrets included. For sending to the API: do not print or log it.
     *
     * @return array<string,mixed>
     */
    public function config(): array
    {
        return self::$vault[$this->handle] ?? [];
    }

    /**
     * The settings with secret values shown as "***".
     *
     * @return array<array-key,mixed>
     */
    public function redactedConfig(): array
    {
        return Secrets::mask($this->config());
    }

    /** @return array<string,mixed> */
    public function __debugInfo(): array
    {
        return $this->describe();
    }

    /** @return array<string,mixed> */
    public function jsonSerialize(): array
    {
        return $this->describe();
    }

    /** @return array<string,mixed> */
    public function __serialize(): array
    {
        return $this->describe();
    }

    /** @param array<string,mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('A ConnectorSpec cannot be restored from serialized form: it never keeps the connection key outside memory.');
    }

    public function __toString(): string
    {
        return sprintf('ConnectorSpec(type=%s, config=%s, name=%s, timeout=%s)', $this->type, json_encode($this->redactedConfig(), JSON_UNESCAPED_SLASHES), json_encode($this->name), $this->timeout);
    }

    /** @return array<string,mixed> */
    private function describe(): array
    {
        return ['type' => $this->type, 'config' => $this->redactedConfig(), 'name' => $this->name, 'timeout' => $this->timeout];
    }
}
