<?php

namespace Saccharine\Bpmn\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Orchestra\Testbench\Concerns\WithWorkbench;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class TestCase extends Orchestra
{
    use WithWorkbench;
    // use RefreshDatabase;
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        // This ensures Laravel's core schema migrations (like users) are run if needed
        $this->loadLaravelMigrations();
        
        // Force the URL generator to use port 8000 during tests
        $this->app['url']->forceRootUrl('http://localhost:8000');

        // Disable the failed_jobs log provider completely for testing context
        $this->app['config']->set('queue.failed', [
            'driver' => 'null',
        ]);
    }

    /**
     * Define environment setup.
     *
     * Workbench reads package providers from `testbench.yaml`, so they are no
     * longer registered here. This hook only tunes runtime config for tests.
     */
    protected function getEnvironmentSetUp($app)
    {
        // Provide a standard 32-character base64 string for Laravel's encrypter
        $app['config']->set('app.key', 'base64:Hupx3yAySikrM2/edkZQNQHslgDWYvnkFmTNFjq+95U=');

        // Ensure this uses the database queue
        $app['config']->set('queue.default', 'database');

        // Force all database connections to use memory
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);

        // Disable the failed_jobs log provider completely for testing context
        $app['config']->set('queue.failed', [
            'driver' => 'null',
        ]);
    }

    /**
     * Drain workflow queue.
     *
     * Drain all pending jobs on the database queue without incurring Laravel's
     * default 3-second --sleep penalty between worker iterations.
     * 
     * Originally, tests used a single 'queue:work --stop-when-empty' call, but
     * it's more reliable to specifically drain the queue until it's empty.
     */
    protected function drainWorkflowQueue(int $maxIterations = 50): void
    {
        if (! Schema::hasTable('jobs')) {
            return;
        }

        for ($i = 0; $i < $maxIterations; $i++) {
            $nextAvailableAt = DB::table('jobs')->min('available_at');

            if ($nextAvailableAt === null) {
                break;
            }

            // If the next job is scheduled in the future (e.g., sub-second rounding or a timer),
            // travel forward so the worker processes it immediately without sleeping.
            if ((int) $nextAvailableAt > now()->timestamp) {
                $this->travelTo(\Illuminate\Support\Carbon::createFromTimestamp((int) $nextAvailableAt));
            }

            Artisan::call('queue:work', [
                '--once' => true,
                '--stop-when-empty' => true,
                '--sleep' => 0,
                '--tries' => 1,
            ]);
        }
    }
}