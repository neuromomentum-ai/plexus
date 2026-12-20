<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flows whose trigger names fields, and its event flow that has started nothing: what e2e/run-now.spec.ts stands on. */
class DemoInputTest extends TestCase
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
        $this->travelTo('2026-12-12 15:50:00');
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the flow order-note, whose manual trigger names three fields, and its time morning.
    public function test_order_note_takes_an_order_a_tone_and_tags_and_has_a_time(): void
    {
        $read = $this->getJson('/plexus/api/flows/order-note')->assertOk()->json();

        $this->assertSame([
            ['name' => 'order', 'type' => 'integer', 'required' => true],
            ['name' => 'tone', 'type' => 'string', 'one_of' => ['warm', 'plain']],
            ['name' => 'tags', 'type' => 'string', 'list' => true],
        ], $read['run_now']['takes']['fields']);
        $this->assertSame('trigger.manual', $read['run_now']['takes']['trigger']);
        $this->assertSame(['morning'], array_column($read['trigger']['schedules'], 'name'));
        $this->assertSame([], $read['trigger']['schedules'][0]['misfit']);
    }

    // Fails without: the flow tenders, whose list holds a group of its own fields.
    public function test_tenders_takes_a_group_of_fields_and_a_list(): void
    {
        $fields = $this->getJson('/plexus/api/flows/tenders')->assertOk()->json('run_now.takes.fields');

        $this->assertSame([
            ['name' => 'notice', 'type' => 'group', 'required' => true, 'fields' => [
                ['name' => 'title', 'type' => 'string', 'required' => true],
                ['name' => 'value', 'type' => 'number'],
                ['name' => 'above_threshold', 'type' => 'boolean'],
            ]],
            ['name' => 'documents', 'type' => 'string', 'list' => true],
        ], $fields);
    }

    // Fails without: an active flow at an event that names no fields, which has caught nothing and started no run.
    public function test_one_flow_at_an_event_that_holds_nothing_named_has_started_nothing(): void
    {
        $flow = Flow::where('slug', 'thanks-note')->sole();
        $takes = $this->getJson('/plexus/api/flows/thanks-note')->assertOk()->json('run_now.takes');

        $this->assertSame(['trigger.event', 'order-paid', []], [$takes['trigger'], $takes['source'], $takes['named']]);
        $this->assertSame(0, Run::where('flow_id', $flow->getKey())->count());
        $this->assertSame(0, Firing::where('flow_id', $flow->getKey())->count());
    }
}
