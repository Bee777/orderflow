<?php

namespace Tests\Support;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase;

/**
 * For tests that boot Laravel inside the test process. Laravel resolves its own
 * settings, so approve what it really uses, each time an application is created.
 */
abstract class AppTestCase extends TestCase
{
    public function createApplication(): Application
    {
        $app = parent::createApplication();

        DisposableDatabaseGuard::approveLaravel($app->make('config')->get('database'));
        DisposableDatabaseGuard::approveConnection('Laravel', $app->make('db')->connection('primary')->getPdo());

        return $app;
    }
}
