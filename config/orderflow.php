<?php

return [
    // Total tries for a write transaction that hits a deadlock or lock timeout.
    'transaction_attempts' => 5,

    // Local only: log which server answered each query and add X-Db-* headers.
    'db_diagnostics' => (bool) env('ORDERFLOW_DB_DIAGNOSTICS', false),
];
