<?php

namespace Tests;

use App\Support\Testing\DatabaseSafetyGuard;
use Illuminate\Contracts\Console\Kernel;

trait CreatesApplication
{

    /**
     * Creates the application.
     *
     * Phase A Task 6 (docs/erp/phase-a/test-environment.md): every test
     * that extends Tests\TestCase runs through this method before any
     * test-level setUp() logic (including RefreshDatabase/
     * DatabaseTransactions, both of which hook in after the application
     * exists) - so this is the earliest point at which the resolved
     * database configuration is both available AND guaranteed to run
     * before anything destructive. DatabaseSafetyGuard::ensureSafeToDestroy()
     * throws immediately if the resolved connection does not look like a
     * safe, disposable test database - no migration, truncation, schema
     * load, or RefreshDatabase call is reachable from any test in this
     * suite without first passing this gate.
     *
     * @return \Illuminate\Foundation\Application
     */
    public function createApplication()
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        DatabaseSafetyGuard::ensureSafeToDestroy();

        return $app;
    }

}
