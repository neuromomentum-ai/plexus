<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;

/** Whether the demo is seeded with the flows that call flows, by PLEXUS_DEMO_SUBFLOW (docker-compose.yml). */
class DemoSubflowConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['PLEXUS_DEMO_SUBFLOW'], $_ENV['PLEXUS_DEMO_SUBFLOW']);
        putenv('PLEXUS_DEMO_SUBFLOW');
        parent::tearDown();
    }

    // Fails without: DemoServiceProvider asking for the flows that call flows when PLEXUS_DEMO_SUBFLOW is 1.
    public function test_the_subflow_demo_asks_for_the_flows_that_call_flows(): void
    {
        $_SERVER['PLEXUS_DEMO_SUBFLOW'] = $_ENV['PLEXUS_DEMO_SUBFLOW'] = '1';
        putenv('PLEXUS_DEMO_SUBFLOW=1');
        $this->app->register(DemoServiceProvider::class, true);

        $this->assertTrue(config('demo.subflow'));
    }

    // Fails without: the flows asked for only where PLEXUS_DEMO_SUBFLOW is set, so every other demo keeps its rows.
    public function test_every_other_demo_asks_for_none(): void
    {
        $this->app->register(DemoServiceProvider::class, true);

        $this->assertNull(config('demo.subflow'));
    }
}
