<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;

/** The highest temperature the demo of forms.spec.ts alone names in config, by PLEXUS_DEMO_FORMS (docker-compose.yml). */
class DemoFormsConfigTest extends TestCase
{
    protected function tearDown(): void
    {
        unset($_SERVER['PLEXUS_DEMO_FORMS'], $_ENV['PLEXUS_DEMO_FORMS']);
        putenv('PLEXUS_DEMO_FORMS');
        parent::tearDown();
    }

    // Fails without: DemoServiceProvider naming demo-agent's highest temperature when PLEXUS_DEMO_FORMS is 1.
    public function test_the_forms_demo_names_a_highest_temperature_in_config(): void
    {
        $_SERVER['PLEXUS_DEMO_FORMS'] = $_ENV['PLEXUS_DEMO_FORMS'] = '1';
        putenv('PLEXUS_DEMO_FORMS=1');
        $this->app->register(DemoServiceProvider::class, true);

        $this->assertSame(['demo-agent' => 0.7], config('plexus.temperatures'));
    }

    // Fails without: the temperature named only where PLEXUS_DEMO_FORMS is set, so every other demo keeps config's.
    public function test_every_other_demo_names_none(): void
    {
        $this->app->register(DemoServiceProvider::class, true);

        $this->assertSame([], config('plexus.temperatures'));
    }
}
