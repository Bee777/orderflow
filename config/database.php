<?php

$mariadb = [
    'driver' => 'mariadb',
    'port' => 3306,
    'database' => env('DB_DATABASE'),
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_uca1400_ai_ci',
    'prefix' => '',
    'strict' => true,
    'engine' => 'InnoDB',
    'timezone' => '+00:00',
    // Correctness comes from explicit row locks, not from a snapshot.
    // See docs/DESIGN.md, D3.
    'isolation_level' => 'READ COMMITTED',
    'options' => [PDO::ATTR_TIMEOUT => 2],
];

$replicas = [];

foreach (explode(',', (string) env('DB_REPLICA_HOSTS')) as $i => $host) {
    $replicas['replica-'.($i + 1)] = ['host' => $host];
}

$app = ['username' => env('DB_APP_USER'), 'password' => env('DB_APP_PASSWORD')];

return [
    /*
     * The primary is the default on purpose. Code that forgets to choose a
     * connection gets correct data, not stale data.
     */
    'default' => 'primary',

    'connections' => [
        'primary' => [...$mariadb, ...$app, 'host' => env('DB_PRIMARY_HOST')],

        // Eventually consistent reads only, through App\Reads\ReadRouter.
        ...array_map(fn (array $replica) => [...$mariadb, ...$app, ...$replica], $replicas),

        // Used only by the "migrate" Compose service.
        'migrator' => [
            ...$mariadb,
            'host' => env('DB_PRIMARY_HOST'),
            'username' => env('DB_MIGRATOR_USER'),
            'password' => env('DB_MIGRATOR_PASSWORD'),
        ],

        // Used only by orderflow:replication-status, which sets the host.
        'monitor' => [
            ...$mariadb,
            'database' => null,
            'username' => env('DB_MONITOR_USER'),
            'password' => env('DB_MONITOR_PASSWORD'),
        ],
    ],

    'replicas' => array_keys($replicas),

    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => false],
];
