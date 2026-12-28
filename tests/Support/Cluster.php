<?php

namespace Tests\Support;

use PDO;
use PDOException;
use RuntimeException;

/** Direct access to the three test servers, bypassing the application. */
final class Cluster
{
    public const PRIMARY = 'db-primary';

    public const REPLICAS = ['db-replica-1', 'db-replica-2'];

    /** Tables compared when checking that a replica has converged. */
    public const TABLES = ['users', 'products', 'orders', 'order_items', 'stock_movements', 'idempotency_keys'];

    /** @var array<string, PDO> */
    private static array $admin = [];

    /**
     * @param  list<int|string>  $params
     * @return list<array<string, mixed>>
     */
    public static function query(string $host, string $sql, array $params = []): array
    {
        self::$admin[$host] ??= self::connect($host, 'DB_TEST_ADMIN_USER', 'DB_TEST_ADMIN_PASSWORD');

        $statement = self::$admin[$host]->prepare($sql);
        $statement->execute($params);

        return $statement->columnCount() > 0 ? array_values($statement->fetchAll(PDO::FETCH_ASSOC)) : [];
    }

    /** @param list<int|string> $params */
    public static function value(string $host, string $sql, array $params = []): mixed
    {
        $row = self::query($host, $sql, $params)[0] ?? throw new RuntimeException("No row for: {$sql}");

        return reset($row);
    }

    /** A new connection with the application's own privileges. */
    public static function connectAsApp(string $host = self::PRIMARY): PDO
    {
        return self::connect($host, 'DB_APP_USER', 'DB_APP_PASSWORD');
    }

    /**
     * Transactions on the primary that wait for the given connection, directly
     * or behind another waiter. Unrelated lock waits do not count.
     *
     * InnoDB caches these views and refreshes them only after 100 ms without a
     * read. Polling faster returns the same old answer forever, so pause first.
     */
    public static function blockedBehind(int $connectionId): int
    {
        usleep(150_000);

        $waits = self::query(self::PRIMARY, 'SELECT w.requesting_trx_id AS waiter, w.blocking_trx_id AS blocker, t.trx_mysql_thread_id AS blocker_connection
            FROM information_schema.INNODB_LOCK_WAITS w JOIN information_schema.INNODB_TRX t ON t.trx_id = w.blocking_trx_id');
        $blocked = [];

        do {
            $before = count($blocked);

            foreach ($waits as $wait) {
                if ((int) $wait['blocker_connection'] === $connectionId || isset($blocked[$wait['blocker']])) {
                    $blocked[$wait['waiter']] = true;
                }
            }
        } while (count($blocked) > $before);

        return count($blocked);
    }

    public static function connectionId(PDO $connection): int
    {
        $statement = $connection->prepare('SELECT CONNECTION_ID()');
        $statement->execute();

        return (int) $statement->fetchColumn();
    }

    /** The error a server gives the application account for a write, or null. */
    public static function writeError(string $host): ?int
    {
        try {
            // Matches no row, so nothing could change even if this were allowed.
            self::connectAsApp($host)->prepare('UPDATE products SET stock = 0 WHERE id = 0')->execute();
        } catch (PDOException $e) {
            return $e->errorInfo[1] ?? null;
        }

        return null;
    }

    public static function deadlocks(): int
    {
        return (int) self::query(self::PRIMARY, "SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")[0]['Value'];
    }

    /**
     * Real lag: replicas keep receiving changes but stop applying them.
     *
     * @param  list<string>  $replicas
     */
    public static function pauseReplication(array $replicas = self::REPLICAS): void
    {
        foreach ($replicas as $replica) {
            self::query($replica, 'STOP REPLICA SQL_THREAD');
        }
    }

    public static function resumeReplication(): void
    {
        foreach (self::REPLICAS as $replica) {
            self::query($replica, 'START REPLICA SQL_THREAD');
        }
    }

    /**
     * Block until the replicas have applied everything now on the primary.
     *
     * @param  list<string>  $replicas
     */
    public static function waitForReplicas(array $replicas = self::REPLICAS, int $timeoutSeconds = 10): string
    {
        $position = (string) self::value(self::PRIMARY, 'SELECT @@gtid_binlog_pos');

        foreach ($replicas as $replica) {
            if ((int) self::value($replica, 'SELECT MASTER_GTID_WAIT(?, ?)', [$position, $timeoutSeconds]) !== 0) {
                throw new RuntimeException("{$replica} did not reach {$position} within {$timeoutSeconds}s.");
            }
        }

        return $position;
    }

    /** @return array<string, mixed> */
    public static function replicationStatus(string $replica): array
    {
        $status = self::query($replica, 'SHOW REPLICA STATUS')[0];

        return [
            'io_thread' => $status['Slave_IO_Running'],
            'sql_thread' => $status['Slave_SQL_Running'],
            'seconds_behind' => $status['Seconds_Behind_Master'],
            'received_gtid' => $status['Gtid_IO_Pos'],
            'applied_gtid' => self::value($replica, 'SELECT @@gtid_slave_pos'),
        ];
    }

    /** @return array<string, mixed> table name => checksum of its rows */
    public static function checksums(string $host): array
    {
        $checksums = [];

        foreach (self::TABLES as $table) {
            $checksums[$table] = self::query($host, "CHECKSUM TABLE {$table}")[0]['Checksum'];
        }

        return $checksums;
    }

    private static function connect(string $host, string $user, string $password): PDO
    {
        DisposableDatabaseGuard::approve();

        $connection = new PDO(
            "mysql:host={$host};dbname=".getenv('DB_DATABASE').';charset=utf8mb4',
            (string) getenv($user),
            (string) getenv($password),
            [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        DisposableDatabaseGuard::approveConnection($host, $connection);

        return $connection;
    }
}
