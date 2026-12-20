<?php

declare(strict_types=1);

namespace MonkeysLegion\Session\Drivers;

use MonkeysLegion\Database\Contracts\ConnectionInterface;
use MonkeysLegion\Database\Contracts\ConnectionManagerInterface;
use MonkeysLegion\Database\Types\DatabaseDriver as DriverType;
use MonkeysLegion\Query\Query\QueryBuilder;
use MonkeysLegion\Session\Contracts\SessionDriverInterface;

/**
 * Database session driver.
 */
class DatabaseDriver implements SessionDriverInterface
{
    private QueryBuilder $queryBuilder;
    private string $table;

    private const string LOCK_KEY = 'ml_session_';
    private const int INITIAL_LOCK_WAIT_MICROSECONDS = 10_000;
    private const int MAX_LOCK_WAIT_MICROSECONDS = 100_000;

    /**
     * @param ConnectionManagerInterface $connectionManager
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly ConnectionManagerInterface $connectionManager,
        private readonly array $config
    ) {
        $this->queryBuilder = new QueryBuilder($this->connectionManager);
        /** @var mixed $table */
        $table = $config['table'] ?? 'sessions';
        $this->table = is_string($table) ? $table : 'sessions';
    }

    /**
     * {@inheritdoc}
     */
    public function open(string $path, string $name): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function close(): bool
    {
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function read(string $id): ?array
    {
        /** @var array<string, mixed>|null $session */
        $session = $this->queryBuilder
            ->from($this->table)
            ->where('session_id', '=', $id)
            ->first();

        if ($session === null) {
            return null;
        }

        /** @var mixed $expiration */
        $expiration = $session['expiration'] ?? null;
        if ($expiration !== null && is_numeric($expiration) && time() > (int)$expiration) {
            $this->destroy($id);
            return null;
        }

        return $session;
    }

    /**
     * {@inheritdoc}
     */
    public function write(string $id, string $payload, array $metadata): bool
    {
        /** @var mixed $lifetimeVal */
        $lifetimeVal = $this->config['lifetime'] ?? 7200;
        $lifetime = is_numeric($lifetimeVal) ? (int)$lifetimeVal : 7200;
        $now = time();

        $data = [
            'payload' => $payload,
            'last_activity' => $now,
            'expiration' => $now + $lifetime,
        ];

        $allowedColumns = ['flash_data', 'user_id', 'ip_address', 'user_agent'];
        foreach ($allowedColumns as $col) {
            if (array_key_exists($col, $metadata)) {
                $data[$col] = $metadata[$col];
            }
        }

        $exists = $this->queryBuilder
            ->from($this->table)
            ->where('session_id', '=', $id)
            ->count() > 0;

        if ($exists) {
            return $this->queryBuilder
                ->table($this->table)
                ->where('session_id', '=', $id)
                ->update($data) > 0;
        }

        $data['session_id'] = $id;
        $data['created_at'] = $now;

        /** @var array<string, mixed> $data */
        return (bool)$this->queryBuilder
            ->table($this->table)
            ->insert($data);
    }

    /**
     * {@inheritdoc}
     */
    public function destroy(string $id): bool
    {
        return $this->queryBuilder
            ->table($this->table)
            ->where('session_id', '=', $id)
            ->delete() > 0;
    }

    /**
     * {@inheritdoc}
     */
    public function gc(int $maxLifetime): int|false
    {
        // read() expires sessions by their absolute expiration timestamp, while
        // callers still supply a relative maxLifetime. Honour both so rows the
        // driver considers dead are removed and the documented GC contract holds.
        $count = $this->expiredSessionQuery($maxLifetime)->count();
        if ($count === 0) {
            return 0;
        }

        $deleted = $this->expiredSessionQuery($maxLifetime)->delete();

        return $deleted > 0 ? $count : false;
    }

    private function expiredSessionQuery(int $maxLifetime): QueryBuilder
    {
        $threshold = time() - $maxLifetime;
        $now = time();

        return (new QueryBuilder($this->connectionManager))
            ->table($this->table)
            ->whereGroup(static function (QueryBuilder $query) use ($threshold, $now): void {
                $query->where('expiration', '<', $now)
                    ->orWhere('last_activity', '<', $threshold);
            });
    }

    /**
     * {@inheritdoc}
     */
    public function lock(string $id, int $timeout = 30): bool
    {
        $lockName = self::LOCK_KEY . $id;
        $conn = $this->connectionManager->connection();
        $driver = $conn->getDriver();

        // GET_LOCK blocks natively and already honours the timeout. PostgreSQL's
        // pg_try_advisory_lock is non-blocking, so it needs a retry loop like the
        // file and Redis drivers to provide the same bounded wait.
        if ($driver === DriverType::PostgreSQL) {
            return $this->acquirePostgresAdvisoryLock($conn, $lockName, $timeout);
        }

        $sql = match ($driver) {
            DriverType::MySQL => 'SELECT GET_LOCK(:name, :timeout)',
            default => 'SELECT 1 as lock_status',
        };

        $params = match ($driver) {
            DriverType::MySQL => [':name' => $lockName, ':timeout' => $timeout],
            default => [],
        };

        /** @var mixed $result */
        $result = $conn->query($sql, $params)->fetchColumn();

        return (bool)$result;
    }

    /**
     * Retry pg_try_advisory_lock until it succeeds or the timeout elapses.
     *
     * Advisory locks are bound to the connection, and this uses the same default
     * connection as unlock() so the two calls always target the same lock.
     */
    private function acquirePostgresAdvisoryLock(
        ConnectionInterface $conn,
        string $lockName,
        int $timeout,
    ): bool {
        $deadline = microtime(true) + $timeout;
        $waitMicroseconds = self::INITIAL_LOCK_WAIT_MICROSECONDS;

        do {
            /** @var mixed $result */
            $result = $conn->query(
                'SELECT pg_try_advisory_lock(hashtext(:name))',
                [':name' => $lockName],
            )->fetchColumn();

            if ((bool)$result) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep($waitMicroseconds);
            $waitMicroseconds = min($waitMicroseconds * 2, self::MAX_LOCK_WAIT_MICROSECONDS);
        } while (true);
    }

    /**
     * {@inheritdoc}
     */
    public function unlock(string $id): bool
    {
        $lockName = self::LOCK_KEY . $id;
        $conn = $this->connectionManager->connection();
        $driver = $conn->getDriver();

        $sql = match ($driver) {
            DriverType::MySQL => 'SELECT RELEASE_LOCK(:name)',
            DriverType::PostgreSQL => 'SELECT pg_advisory_unlock(hashtext(:name))',
            default => 'SELECT 1 as lock_status',
        };

        $params = match ($driver) {
            DriverType::MySQL, DriverType::PostgreSQL => [':name' => $lockName],
            default => [],
        };

        /** @var mixed $result */
        $result = $conn->query($sql, $params)->fetchColumn();

        return (bool)$result;
    }
}

