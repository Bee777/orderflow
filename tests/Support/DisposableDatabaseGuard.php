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
 *
 * tests/bootstrap.php runs the whole check first. HttpClient and Scenario
 * require it again, Cluster verifies every connection it opens, and AppTestCase
 * verifies Laravel's own. Another PHPUnit configuration cannot skip that.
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
    public function __construct(
        private array $env,
        private Closure $inspect,
        private string $configCache = __DIR__.'/../../bootstrap/cache/config.php',
    ) {}

    /** Check everything once per process. */
    public static function approve(): void
    {
        static $approved = false;

        if (! $approved) {
            self::fromEnvironment()->assertSafe();
            $approved = true;
        }
    }

    /** Check one open connection before anything is done with it. */
    public static function approveConnection(string $host, PDO $connection): void
    {
        self::fromEnvironment()->assertServer($host, self::identify($connection));
    }

    /**
     * The settings Laravel really resolved, from whatever source.
     *
     * @param  array<string, mixed>  $database  its "database" configuration
     */
    public static function approveLaravel(array $database): void
    {
        $hosts = ['primary' => 'db-primary', 'replica-1' => 'db-replica-1', 'replica-2' => 'db-replica-2'];

        if ($database['default'] !== 'primary' || $database['replicas'] !== ['replica-1', 'replica-2']) {
            throw new UnsafeDatabase('Laravel uses unexpected database connections.');
        }

        foreach ($hosts as $name => $host) {
            $connection = $database['connections'][$name] ?? [];
            $actual = [$connection['host'] ?? null, $connection['port'] ?? null, $connection['database'] ?? null, $connection['url'] ?? null];

            if ($actual !== [$host, 3306, self::EXPECTED['DB_DATABASE'], null]) {
                throw new UnsafeDatabase("Laravel's '{$name}' connection points to ".json_encode($actual).'.');
            }
        }
    }

    public function assertSafe(): void
    {
        foreach (self::EXPECTED as $name => $expected) {
            $actual = $this->env[$name] ?? '(not set)';

            if ($actual !== $expected) {
                throw new UnsafeDatabase("{$name} is '{$actual}', expected '{$expected}'.");
            }
        }

        if (strlen($this->token()) < 32) {
            throw new UnsafeDatabase('ORDERFLOW_DISPOSABLE_TOKEN is missing or too short.');
        }

        // Laravel would use cached settings instead of the ones checked above.
        if (file_exists($this->configCache)) {
            throw new UnsafeDatabase('Laravel has a cached configuration, which may point elsewhere.');
        }

        // Only bin/test sets this, only while it has stopped or frozen replicas.
        $replicasMayBeDown = ($this->env['ORDERFLOW_REPLICAS_MAY_BE_DOWN'] ?? '') === 'yes';

        foreach (['db-primary', 'db-replica-1', 'db-replica-2'] as $host) {
            $server = ($this->inspect)($host);

            if ($server !== null) {
                $this->assertServer($host, $server);
            } elseif ($host === 'db-primary' || ! $replicasMayBeDown) {
                throw new UnsafeDatabase("{$host} cannot be reached, so it cannot be verified.");
            }
        }
    }

    /** @param array{database: string, marker: string|null} $server */
    private function assertServer(string $host, array $server): void
    {
        if ($server['database'] !== self::EXPECTED['DB_DATABASE']) {
            throw new UnsafeDatabase("{$host} serves database '{$server['database']}'.");
        }

        if ($server['marker'] === null || ! hash_equals(hash('sha256', $this->token()), $server['marker'])) {
            throw new UnsafeDatabase("{$host} has no valid disposable-database marker.");
        }
    }

    private function token(): string
    {
        return $this->env['ORDERFLOW_DISPOSABLE_TOKEN'] ?? '';
    }

    private static function fromEnvironment(): self
    {
        $env = getenv();

        return new self($env, function (string $host) use ($env): ?array {
            ini_set('mysqlnd.net_read_timeout', '2');

            try {
                return self::identify(new PDO(
                    "mysql:host={$host};dbname={$env['DB_DATABASE']}",
                    $env['DB_APP_USER'],
                    $env['DB_APP_PASSWORD'] ?? '',
                    [PDO::ATTR_TIMEOUT => 2],
                ));
            } catch (PDOException $e) {
                // Only "cannot connect" (2002) and "never answered" (2006) count
                // as unreachable. Denied access, for example, is a reason to stop.
                return in_array($e->getCode(), [2002, 2006], true) ? null : throw new UnsafeDatabase("{$host}: {$e->getMessage()}");
            }
        });
    }

    /** @return array{database: string, marker: string|null} */
    private static function identify(PDO $connection): array
    {
        try {
            $marker = self::value($connection, 'SELECT token_hash FROM orderflow_disposable_marker');
        } catch (PDOException) {
            $marker = null;
        }

        return ['database' => (string) self::value($connection, 'SELECT DATABASE()'), 'marker' => $marker];
    }

    private static function value(PDO $connection, string $sql): ?string
    {
        $statement = $connection->prepare($sql);
        $statement->execute();
        $value = $statement->fetchColumn();

        return is_string($value) ? $value : null;
    }
}
