<?php

namespace NeuroMomentum\Plexus\Tests\Feature\Dashboard;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Tests\TestCase;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The demo's flow `rated`, whose settings the panel draws as rows: what e2e/rows.spec.ts and shape.spec.ts's rename stand on. */
class DemoRowsTest extends TestCase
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
        $this->freezeSecond();
        $this->app->register(DemoServiceProvider::class);
        $this->seed(DemoSeeder::class);
        Gate::define('viewPlexus', fn (?Authenticatable $user) => true);
    }

    // Fails without: the flow rated, its tool of two arguments with one more stored, its output's data and its keyed cases.
    public function test_rated_holds_a_tool_an_output_with_data_and_a_keyed_map_of_cases(): void
    {
        $config = self::sorted(array_column(Flow::where('slug', 'rated')->firstOrFail()->versions()->sole()->graph['nodes'], 'config', 'id'));

        $this->assertSame(['arguments' => ['extra' => 'Kept.', 'topic' => '{{ input.text }}'], 'tool' => 'look_up'], $config['look']);
        $this->assertSame(['data' => ['stars' => '{{ nodes.rate.structured.stars }}'], 'text' => '{{ nodes.sort.text }}'], $config['reply']);
        $this->assertSame([
            'first' => ['equals' => '5', 'path' => 'nodes.rate.structured.stars', 'port' => 'five'],
            'later' => ['equals' => 1, 'path' => 'nodes.rate.structured.stars', 'port' => 'one'],
        ], $config['route']['cases']);
    }

    // Fails without: the tool look_up the demo registers, which names its two arguments in its schema.
    public function test_the_tool_look_up_names_two_arguments(): void
    {
        $tool = collect($this->getJson('/plexus/api/registry')->assertOk()->json('tool_details'))->firstWhere('name', 'look_up');

        $this->assertSame([
            ['name' => 'topic', 'description' => 'What to look up.', 'type' => 'string', 'required' => true],
            ['name' => 'language', 'description' => 'The language of the notes to read.', 'type' => 'string', 'required' => false],
        ], $tool['arguments']);
    }

    // Fails without: the cases of rated, which name sort and show its judge a path of sort, so that a rename of sort says both.
    public function test_the_cases_of_rated_name_sort_and_show_their_judge_a_path_of_it(): void
    {
        $check = $this->postJson('/plexus/api/graphs/check', [
            'graph' => Flow::where('slug', 'rated')->firstOrFail()->versions()->sole()->graph,
            'from' => Flow::where('slug', 'rated')->firstOrFail()->versions()->sole()->getKey(),
        ])->assertOk()->json();

        $this->assertSame(['sort' => 1], $check['cases_name']);
        $this->assertSame('nodes.sort.text', $check['cases_judge']);
    }

    /** Every map in key order, a list as it is: MySQL's JSON column gives a map's keys in an order of its own. */
    private static function sorted(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $one) => is_array($one) ? self::sorted($one) : $one, $value);
    }
}
