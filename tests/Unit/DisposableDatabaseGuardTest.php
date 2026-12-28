<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DisposableDatabaseGuard;
use Tests\Support\UnsafeDatabase;

final class DisposableDatabaseGuardTest extends TestCase
{
    private const TOKEN = 'synthetic-token-synthetic-token-1234';

    private const SAFE = [
        'APP_ENV' => 'testing',
        'DB_DATABASE' => 'orderflow_test_disposable',
        'DB_PRIMARY_HOST' => 'db-primary',
        'DB_REPLICA_HOSTS' => 'db-replica-1,db-replica-2',
        'DB_APP_USER' => 'orderflow_test_app',
        'ORDERFLOW_BASE_URL' => 'http://web',
        'ORDERFLOW_DISPOSABLE_TOKEN' => self::TOKEN,
    ];

    public function test_the_approved_database_is_accepted(): void
    {
        $this->expectNotToPerformAssertions();
        $this->guard()->assertSafe();
    }

    public function test_stopped_replicas_are_accepted_only_during_outage_tests(): void
    {
        $down = ['db-replica-1' => null, 'db-replica-2' => null];
        $this->guard(['ORDERFLOW_REPLICAS_MAY_BE_DOWN' => 'yes'], $down)->assertSafe();

        $this->expectException(UnsafeDatabase::class);
        $this->guard(servers: $down)->assertSafe();
    }

    public function test_a_cached_laravel_configuration_is_refused(): void
    {
        $this->expectException(UnsafeDatabase::class);
        $this->guard(configCache: __FILE__)->assertSafe();
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('unsafeLaravelSettings')]
    public function test_laravel_settings_that_point_elsewhere_are_refused(array $change): void
    {
        $connection = fn (string $host): array => ['host' => $host, 'port' => 3306, 'database' => 'orderflow_test_disposable'];
        $database = [
            'default' => 'primary', 'replicas' => ['replica-1', 'replica-2'],
            'connections' => ['primary' => $connection('db-primary'), 'replica-1' => $connection('db-replica-1'), 'replica-2' => $connection('db-replica-2')],
        ];
        DisposableDatabaseGuard::approveLaravel($database);

        $this->expectException(UnsafeDatabase::class);
        DisposableDatabaseGuard::approveLaravel(array_replace_recursive($database, $change));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unsafeLaravelSettings(): array
    {
        return [
            'another host' => [['connections' => ['primary' => ['host' => 'elsewhere']]]],
            'another port' => [['connections' => ['primary' => ['port' => 3307]]]],
            'another database' => [['connections' => ['replica-2' => ['database' => 'orderflow_dev']]]],
            'a url override' => [['connections' => ['primary' => ['url' => 'mysql://elsewhere/db']]]],
            'another default connection' => [['default' => 'mysql']],
        ];
    }

    /** @param array<string, string> $env */
    #[DataProvider('unsafeSettings')]
    public function test_unsafe_settings_are_refused(array $env): void
    {
        $this->expectException(UnsafeDatabase::class);
        $this->guard($env)->assertSafe();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function unsafeSettings(): array
    {
        return [
            'local environment' => [['APP_ENV' => 'local']],
            'production environment' => [['APP_ENV' => 'production']],
            'dev database' => [['DB_DATABASE' => 'orderflow_dev']],
            'similar database name' => [['DB_DATABASE' => 'orderflow_test_disposable2']],
            'empty database name' => [['DB_DATABASE' => '']],
            'another primary' => [['DB_PRIMARY_HOST' => 'host.docker.internal']],
            'another replica' => [['DB_REPLICA_HOSTS' => 'db-replica-1,elsewhere']],
            'root account' => [['DB_APP_USER' => 'root']],
            'another web server' => [['ORDERFLOW_BASE_URL' => 'http://example.test']],
            'no token' => [['ORDERFLOW_DISPOSABLE_TOKEN' => '']],
        ];
    }

    /** @param array<string, array{database: string, marker: string|null}|null> $servers */
    #[DataProvider('unsafeServers')]
    public function test_unsafe_servers_are_refused(array $servers): void
    {
        $this->expectException(UnsafeDatabase::class);
        $this->guard(servers: $servers)->assertSafe();
    }

    /** @return array<string, array{array<string, array{database: string, marker: string|null}|null>}> */
    public static function unsafeServers(): array
    {
        $right = ['database' => 'orderflow_test_disposable', 'marker' => hash('sha256', self::TOKEN)];

        return [
            'primary unreachable' => [['db-primary' => null]],
            'primary without marker' => [['db-primary' => ['marker' => null] + $right]],
            'primary with foreign marker' => [['db-primary' => ['marker' => hash('sha256', 'other')] + $right]],
            'primary on another database' => [['db-primary' => ['database' => 'orderflow_dev'] + $right]],
            'replica without marker' => [['db-replica-2' => ['marker' => null] + $right]],
        ];
    }

    /**
     * @param  array<string, string>  $env
     * @param  array<string, array{database: string, marker: string|null}|null>  $servers
     */
    private function guard(array $env = [], array $servers = [], string $configCache = '/nonexistent'): DisposableDatabaseGuard
    {
        $safe = ['database' => 'orderflow_test_disposable', 'marker' => hash('sha256', self::TOKEN)];

        return new DisposableDatabaseGuard(
            [...self::SAFE, ...$env],
            fn (string $host) => array_key_exists($host, $servers) ? $servers[$host] : $safe,
            $configCache,
        );
    }
}
