<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/**
 * The seeder fixes the clock for the bases of the library it writes, and puts back the clock it found: a test that had
 * fixed one before seeding keeps it, and one that had none has none.
 */
class DemoSeederClockTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_clock_fixed_before_seeding_is_the_clock_after_it(): void
    {
        $this->app->register(DemoServiceProvider::class);
        Carbon::setTestNow(Carbon::parse('2031-05-06 07:08:09', 'UTC'));

        $this->seed(DemoSeeder::class);

        $this->assertSame('2031-05-06 07:08:09', Carbon::getTestNow()?->toDateTimeString());
    }

    public function test_no_clock_before_seeding_is_none_after_it(): void
    {
        $this->app->register(DemoServiceProvider::class);
        Carbon::setTestNow();

        $this->seed(DemoSeeder::class);

        $this->assertNull(Carbon::getTestNow());
    }
}
