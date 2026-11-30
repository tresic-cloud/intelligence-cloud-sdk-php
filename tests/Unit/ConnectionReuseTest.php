<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Auth\Tokens;
use IntelligenceCloud\Client;
use PHPUnit\Framework\TestCase;

/**
 * A real keep-alive server on 127.0.0.1 that reads a POST arriving on a reused connection and then drops the
 * connection without an answer. libcurl would silently send that POST again on a new connection; the SDK must
 * not give it the chance for the refresh token, sign-in, or a create.
 */
final class ConnectionReuseTest extends TestCase
{
    /** @var resource|null */
    private $proc;
    private string $log = '';
    private int $port = 0;

    protected function setUp(): void
    {
        if (!function_exists('proc_open') || !extension_loaded('curl')) {
            self::markTestSkipped('proc_open and ext-curl are needed');
        }
        $this->log = tempnam(sys_get_temp_dir(), 'ic-reuse-');
        $this->proc = proc_open([PHP_BINARY, __DIR__ . '/Support/keepalive_server.php', $this->log], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($this->proc);
        $this->port = (int) trim((string) fgets($pipes[1]));
        self::assertGreaterThan(0, $this->port);
    }

    protected function tearDown(): void
    {
        if (is_resource($this->proc)) {
            proc_terminate($this->proc);
            proc_close($this->proc);
        }
        @unlink($this->log);
    }

    private function client(string $access): Client
    {
        $store = new InMemoryTokenStore();
        $store->set(new Tokens($access, 'R0', time() + 3600));
        return new Client('a@example.com', 'x', 'http://127.0.0.1:' . $this->port . '/api/v1', $store, 5.0, null, null, static function (float $s): void {
        }, 0);
    }

    /** @return list<array<string,mixed>> */
    private function requests(string $method, string $pathPart): array
    {
        $out = [];
        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $r = json_decode($line, true);
            if ($r['method'] === $method && str_contains($r['path'], $pathPart)) {
                $out[] = $r;
            }
        }
        return $out;
    }

    public function testTheRefreshTokenArrivesExactlyOnce(): void
    {
        $c = $this->client('old');
        $c->account->getMe(); // 401 on a connection that stays open, then the renewal
        $refreshes = $this->requests('POST', '/auth/refresh');
        self::assertCount(1, $refreshes);
        self::assertSame(0, $refreshes[0]['nth'], 'the refresh used a connection of its own');
    }

    public function testACreateArrivesExactlyOnce(): void
    {
        $c = $this->client('good');
        $c->account->getMe(); // leaves a connection open
        $loc = '00000000-0000-4000-8000-000000000001';
        $c->groups->createUserGroup($loc, ['group_name' => 'A']);
        $creates = $this->requests('POST', '/user-groups');
        self::assertCount(1, $creates);
        self::assertSame(0, $creates[0]['nth']);
    }

    public function testAReadMayStillReuseTheConnection(): void
    {
        $c = $this->client('good');
        $c->account->getMe();
        $c->account->getMe();
        $gets = $this->requests('GET', '/me');
        self::assertSame([0, 1], array_column($gets, 'nth'));
    }
}
