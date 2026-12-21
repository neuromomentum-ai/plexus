<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;

/** The demo's two node types of an application, on which e2e specs find a JSON box, and its guard that says no fields. */
class DemoNodeTypesTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->register(DemoServiceProvider::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the node types demo.note and demo.plain the demo registers, the first with a field of the kind json.
    public function test_the_demo_registers_a_type_with_a_json_field_and_one_with_no_form(): void
    {
        $nodes = collect($this->getJson('/plexus/api/registry')->assertOk()->json('nodes'))->keyBy('type');

        $this->assertSame([['title', 'text'], ['count', 'number'], ['extra', 'json']], array_map(fn (array $field) => [$field['key'], $field['kind']], $nodes['demo.note']['form']));
        $this->assertSame([], $nodes['demo.plain']['form']);
        $this->assertSame([false, false], [$nodes['demo.plain']['trigger'], $nodes['demo.plain']['calls_model']]);
    }

    // Fails without: the guard house_rule the demo registers with a validator and no fields.
    public function test_the_demo_registers_a_guard_that_says_no_fields(): void
    {
        $guard = collect($this->getJson('/plexus/api/registry')->assertOk()->json('guard_details'))->firstWhere('name', 'house_rule');

        $this->assertSame(['name' => 'house_rule', 'requires' => ['words'], 'fields' => [], 'validates' => true], $guard);
    }
}
