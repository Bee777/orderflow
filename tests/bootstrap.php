<?php

use Tests\Support\DisposableDatabaseGuard;
use Tests\Support\UnsafeDatabase;

require __DIR__.'/../vendor/autoload.php';

// Runs before any test is loaded. Without approval, nothing executes.
try {
    DisposableDatabaseGuard::fromEnvironment()->assertSafe();
} catch (UnsafeDatabase $e) {
    fwrite(STDERR, "REFUSING TO RUN TESTS: {$e->getMessage()}\n");
    exit(70);
}
