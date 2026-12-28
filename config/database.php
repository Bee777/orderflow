<?php

$mariadb = [
    'driver' => 'mariadb',
    'port' => env('DB_PORT', '3306'),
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

$app = ['username' => env('DB_APP_USER'), 'password' => env('DB_APP_PASSWORD')];

return [
    /*
     * The primary is the default on purpose. Code that forgets to choose a
     * connection gets correct data, not stale data.
     */
    'default' => 'primary',

    'connections' => [
        'primary' => [...$mariadb, ...$app, 'host' => env('DB_PRIMARY_HOST')],

        /*
         * Eventually consistent reads only, through App\Reads\ReadRouter.
         * Laravel tries the hosts in random order, moving to the next one when
         * a connection fails.
         */
        'replica' => [...$mariadb, ...$app, 'host' => explode(',', (string) env('DB_REPLICA_HOSTS'))],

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

    'migrations' => ['table' => 'migrations', 'update_date_on_publish' => false],
];
