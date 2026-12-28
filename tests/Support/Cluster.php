<?php

namespace Tests\Support;

use PDO;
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
     * Transactions on the primary that are blocked on a row lock right now.
     *
     * InnoDB caches this view and refreshes it only after 100 ms without a
     * read. Polling faster returns the same old answer forever, so pause first.
     */
    public static function waitingTransactions(): int
    {
        usleep(150_000);

        return (int) self::value(self::PRIMARY, "SELECT COUNT(*) FROM information_schema.INNODB_TRX WHERE trx_state = 'LOCK WAIT'");
    }

    public static function deadlocks(): int
    {
        return (int) self::query(self::PRIMARY, "SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'")[0]['Value'];
    }

    /** Real lag: replicas keep receiving changes but stop applying them. */
    public static function pauseReplication(): void
    {
        foreach (self::REPLICAS as $replica) {
            self::query($replica, 'STOP REPLICA SQL_THREAD');
        }
    }

    public static function resumeReplication(): void
    {
        foreach (self::REPLICAS as $replica) {
            self::query($replica, 'START REPLICA SQL_THREAD');
        }
    }

    /** Block until both replicas have applied everything now on the primary. */
    public static function waitForReplicas(int $timeoutSeconds = 10): string
    {
        $position = (string) self::value(self::PRIMARY, 'SELECT @@gtid_binlog_pos');

        foreach (self::REPLICAS as $replica) {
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
        return new PDO(
            "mysql:host={$host};dbname=".getenv('DB_DATABASE').';charset=utf8mb4',
            (string) getenv($user),
            (string) getenv($password),
            [PDO::ATTR_TIMEOUT => 2, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
