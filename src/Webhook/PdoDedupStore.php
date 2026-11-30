<?php

declare(strict_types=1);

namespace IntelligenceCloud\Webhook;

use IntelligenceCloud\Exception\IntelligenceCloudError;

/**
 * A DedupStore in a database table, shared by every worker and kept across restarts.
 *
 *     $pdo = new PDO('sqlite:/var/lib/ic/deliveries.sqlite');   // or your own database connection
 *     $store = new PdoDedupStore($pdo, 'ic_webhook_deliveries');
 *     $store->createTable();                                    // once, at deploy time
 *     $dedup = new Deduplicator($store);
 *
 * The table (createTable() runs exactly this, with IF NOT EXISTS):
 *
 *     CREATE TABLE ic_webhook_deliveries (
 *         id          VARCHAR(512) PRIMARY KEY,   -- the delivery key (a key over 400 characters is stored as "sha256:<hex>")
 *         received_at VARCHAR(32)  NOT NULL       -- UTC, ISO 8601
 *     );
 *
 * `has` reads, `add` inserts (a key that is already there is ignored). Without the table, both throw
 * an error that names createTable().
 */
final class PdoDedupStore implements DedupStore
{
    public function __construct(private readonly \PDO $pdo, private readonly string $table = 'ic_webhook_deliveries')
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $table) !== 1) {
            throw new \InvalidArgumentException('table must be a plain identifier');
        }
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    }

    /** Create the table if it does not exist. Run it once, at deploy time. */
    public function createTable(): void
    {
        $this->pdo->exec(sprintf(
            'CREATE TABLE IF NOT EXISTS %s (id VARCHAR(512) PRIMARY KEY, received_at VARCHAR(32) NOT NULL)',
            $this->table,
        ));
    }

    public function has(string $key): bool
    {
        try {
            $st = $this->pdo->prepare(sprintf('SELECT 1 FROM %s WHERE id = ?', $this->table));
            $st->execute([self::id($key)]);
            return $st->fetchColumn() !== false;
        } catch (\PDOException $e) {
            throw $this->translate($e);
        }
    }

    public function add(string $key): void
    {
        // An insert that ignores a conflict, so a repeat is not an error and, on some databases, does not abort a
        // surrounding transaction. Other drivers: look first, then insert.
        $id = self::id($key);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        try {
            switch ((string) $this->pdo->getAttribute(\PDO::ATTR_DRIVER_NAME)) {
                case 'sqlite':
                    $sql = 'INSERT OR IGNORE INTO %s (id, received_at) VALUES (?, ?)';
                    break;
                case 'mysql':
                    $sql = 'INSERT IGNORE INTO %s (id, received_at) VALUES (?, ?)';
                    break;
                case 'pgsql':
                    $sql = 'INSERT INTO %s (id, received_at) VALUES (?, ?) ON CONFLICT (id) DO NOTHING';
                    break;
                default:
                    if ($this->has($key)) {
                        return;
                    }
                    $sql = 'INSERT INTO %s (id, received_at) VALUES (?, ?)';
            }
            $this->pdo->prepare(sprintf($sql, $this->table))->execute([$id, $now]);
        } catch (\PDOException $e) {
            if (in_array((string) $e->getCode(), ['23000', '23505'], true) && $this->has($key)) {
                return; // a concurrent writer remembered it first (generic fallback only)
            }
            throw $this->translate($e);
        }
    }

    private static function id(string $key): string
    {
        return strlen($key) > 400 ? 'sha256:' . hash('sha256', $key) : $key;
    }

    private function translate(\PDOException $e): \Throwable
    {
        $missing = in_array((string) $e->getCode(), ['42S02', '42P01'], true) || stripos($e->getMessage(), 'no such table') !== false
            || stripos($e->getMessage(), "doesn't exist") !== false || stripos($e->getMessage(), 'does not exist') !== false;
        if (!$missing) {
            return $e;
        }
        // Nothing of the database error is chained: it can carry the connection details.
        return new IntelligenceCloudError(sprintf('The table "%s" does not exist. Create it once with PdoDedupStore::createTable() (the schema is in the README and in the class documentation).', $this->table));
    }
}
