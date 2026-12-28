<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOException;

/**
 * Lets the suite run only against the approved disposable database.
 *
 * Settings alone are not trusted: each server must also hold a marker matching
 * a random token. Only docker/mariadb/init-users.sh writes that marker, only
 * while creating the volume of the orderflow-test project.
 */
final readonly class DisposableDatabaseGuard
{
    private const EXPECTED = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => 'orderflow_test_disposable',
        'DB_PRIMARY_HOST' => 'db-primary',
        'DB_REPLICA_HOSTS' => 'db-replica-1,db-replica-2',
        'DB_APP_USER' => 'orderflow_test_app',
        'ORDERFLOW_BASE_URL' => 'http://web',
    ];

    /**
     * @param  array<string, string>  $env
     * @param  Closure(string): (array{database: string, marker: string|null}|null)  $inspect  null: host unreachable
     */
    public function __construct(private array $env, private Closure $inspect) {}

    public static function fromEnvironment(): self
    {
        $env = getenv();

        return new self($env, function (string $host) use ($env): ?array {
            ini_set('mysqlnd.net_read_timeout', '2');

            try {
                $pdo = new PDO(
                    "mysql:host={$host};dbname={$env['DB_DATABASE']}",
                    $env['DB_APP_USER'],
                    $env['DB_APP_PASSWORD'] ?? '',
                    [PDO::ATTR_TIMEOUT => 2],
                );
            } catch (PDOException $e) {
                // Only "cannot connect" (2002) and "never answered" (2006) count
                // as unreachable. Denied access, for example, is a reason to stop.
                return in_array($e->getCode(), [2002, 2006], true) ? null : throw new UnsafeDatabase("{$host}: {$e->getMessage()}");
            }

            try {
                $marker = self::value($pdo, 'SELECT token_hash FROM orderflow_disposable_marker');
            } catch (PDOException) {
                $marker = null;
            }

            return ['database' => (string) self::value($pdo, 'SELECT DATABASE()'), 'marker' => $marker];
        });
    }

    private static function value(PDO $pdo, string $sql): ?string
    {
        $statement = $pdo->prepare($sql);
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }

    public function assertSafe(): void
    {
        foreach (self::EXPECTED as $name => $expected) {
            $actual = $this->env[$name] ?? '(not set)';

            if ($actual !== $expected) {
                throw new UnsafeDatabase("{$name} is '{$actual}', expected '{$expected}'.");
            }
        }

        $token = $this->env['ORDERFLOW_DISPOSABLE_TOKEN'] ?? '';

        if (strlen($token) < 32) {
            throw new UnsafeDatabase('ORDERFLOW_DISPOSABLE_TOKEN is missing or too short.');
        }

        $this->assertDisposable('db-primary', $token, mustBeReachable: true);

        // The outage tests run with replicas stopped, so those may be absent.
        // One that does answer must still be the right one.
        foreach (['db-replica-1', 'db-replica-2'] as $replica) {
            $this->assertDisposable($replica, $token, mustBeReachable: false);
        }
    }

    private function assertDisposable(string $host, string $token, bool $mustBeReachable): void
    {
        $server = ($this->inspect)($host);

        if ($server === null) {
            if ($mustBeReachable) {
                throw new UnsafeDatabase("{$host} cannot be reached, so it cannot be verified.");
            }

            return;
        }

        if ($server['database'] !== self::EXPECTED['DB_DATABASE']) {
            throw new UnsafeDatabase("{$host} serves database '{$server['database']}'.");
        }

        if ($server['marker'] === null || ! hash_equals(hash('sha256', $token), $server['marker'])) {
            throw new UnsafeDatabase("{$host} has no valid disposable-database marker.");
        }
    }
}
