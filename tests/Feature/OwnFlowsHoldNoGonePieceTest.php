<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Graph\Pieces;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\ToolDescriptions;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use Workbench\App\Providers\DemoServiceProvider;
use Workbench\Database\Seeders\DemoSeeder;

/** The package's own flows: the examples, the flow files and the graph the pages quote, and the demo's flows. */
class OwnFlowsHoldNoGonePieceTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function pieces(): Pieces
    {
        $registry = $this->app->make(Registry::class);
        $descriptions = new ToolDescriptions($registry, $this->app);

        return new Pieces($registry, $descriptions->arguments(...));
    }

    // Fails without: every example, every flow file a page quotes and the waiting guide's graph holding no gone piece.
    public function test_the_examples_and_the_flows_the_pages_quote_hold_no_gone_piece()
    {
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');
        $this->assertIsArray((new ToolDescriptions($this->app->make(Registry::class), $this->app))->arguments('read_feed'));

        $root = __DIR__.'/../../';
        $graphs = [];
        foreach ([...glob($root.'examples/*.json'), $root.'tests/fixtures/decide.json', $root.'tests/fixtures/classify.json'] as $file) {
            $graphs[basename(dirname($file)).'/'.basename($file)] = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR)['version']['graph'];
        }
        preg_match('/<!-- graph: news -->\n```json\n(.*?)\n```/s', file_get_contents($root.'docs/guides/waiting.md'), $found);
        $graphs['waiting.md'] = json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);

        $this->assertCount(6, $graphs);
        foreach ($graphs as $name => $graph) {
            $pieces = $this->pieces()->of($graph);
            $this->assertCount(count($graph['nodes']), $pieces['states'], $name);
            $this->assertSame([], $pieces['gone'], $name);
        }
    }

    // Fails without: each seeded version holding no gone piece but `rated`'s argument `extra`, which rows.spec removes.
    public function test_the_demos_flows_hold_no_gone_piece()
    {
        $this->app->register(DemoServiceProvider::class);
        $this->freezeSecond();
        $this->seed(DemoSeeder::class);
        $this->assertIsArray((new ToolDescriptions($this->app->make(Registry::class), $this->app))->arguments('send_message'));

        $versions = Version::query()->with('flow')->orderBy('id')->get();

        $this->assertGreaterThan(20, $versions->count());
        foreach ($versions as $version) {
            $pieces = $this->pieces()->of($version->graph);
            $kept = $version->flow->slug === 'rated' ? ['look' => ['look_up takes no argument named extra']] : [];
            $this->assertCount(count($version->graph['nodes']), $pieces['states'], "{$version->flow->slug} {$version->number}");
            $this->assertSame($kept, $pieces['gone'], "{$version->flow->slug} {$version->number}");
        }
    }
}
