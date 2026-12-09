<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Laravel\Ai\AiServiceProvider;
use NeuroMomentum\Plexus\Tests\TestCase;

class PackageBootsTest extends TestCase
{
    public function test_the_package_boots_with_its_config_beside_the_ai_sdk()
    {
        $this->assertSame(50, config('plexus.max_steps'));
        $this->assertSame([], config('plexus.prices'));
        $this->assertTrue($this->app->providerIsLoaded(AiServiceProvider::class));
    }

    public function test_the_dashboards_config_has_defaults_a_v01_config_file_lacks()
    {
        $this->assertSame('plexus', config('plexus.path'));
        $this->assertNull(config('plexus.domain'));
        $this->assertSame(['web'], config('plexus.middleware'));
        $this->assertSame(['connection' => null, 'name' => null], config('plexus.queue'));
    }
}
