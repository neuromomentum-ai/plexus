<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Facades\Plexus as Facade;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;

/** A guard's options are checked where a graph is checked (import, save, draft), never when a stored version is read. */
class GuardOptionsCheckedTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    private function graph(array $guard): array
    {
        return [
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'g', 'type' => 'guard', 'config' => $guard],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => '{{ nodes.g.text }}']],
            ],
            'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'g'],
                ['from' => 'g', 'port' => 'out', 'to' => 'end'],
            ],
        ];
    }

    private function file(array $guard): array
    {
        return ['plexus' => 1, 'flow' => ['slug' => 'gd', 'name' => 'Gd'], 'version' => ['note' => null, 'graph' => $this->graph($guard), 'knowledge' => []]];
    }

    private function refused(array $guard): array
    {
        try {
            $this->app->make(Plexus::class)->import($this->file($guard));
        } catch (InvalidGraph $e) {
            $this->assertSame(0, Version::count());

            return $e->problems();
        }
        $this->fail('The import was taken.');
    }

    // Fails without: the import is taken, and the run fails later with "The withhold pattern does not compile."
    public function test_a_withhold_pattern_that_does_not_compile_is_a_problem_of_the_graph()
    {
        $this->assertSame(
            ['g: the withhold pattern does not compile'],
            $this->refused(['use' => 'withhold', 'pattern' => '/(/', 'fallback' => 'x']),
        );
    }

    // Fails without: an array fallback is taken and fails every run with "Array to string conversion".
    public function test_a_fallback_that_is_not_a_string_is_a_problem()
    {
        $this->assertSame(['g: the not_empty fallback must be a string'], $this->refused(['use' => 'not_empty', 'fallback' => ['x']]));
        $this->assertSame(['g: the withhold fallback must be a string'], $this->refused(['use' => 'withhold', 'pattern' => '/a/', 'fallback' => ['x']]));
    }

    // Fails without: a pattern that is not a string is taken and fails every run.
    public function test_a_pattern_that_is_not_a_string_is_a_problem()
    {
        $this->assertSame(['g: the withhold pattern must be a string'], $this->refused(['use' => 'withhold', 'pattern' => 5, 'fallback' => 'x']));
    }

    public function test_good_options_are_taken()
    {
        $version = $this->app->make(Plexus::class)->import($this->file(['use' => 'withhold', 'pattern' => '/\d+ EUR/', 'fallback' => 'x']));

        $this->assertSame('draft', $version->state);
    }

    // Fails without: the stored version is refused on read, or the run does not fail as it did.
    public function test_a_stored_version_with_a_bad_guard_still_runs_as_before()
    {
        $flow = Flow::create(['slug' => 'st', 'name' => 'St']);
        $version = Version::draft($flow, Graph::fromArray($this->graph(['use' => 'withhold', 'pattern' => '/a/', 'fallback' => 'x']), $this->app->make(Registry::class)));
        $graph = $this->graph(['use' => 'withhold', 'pattern' => '/(/', 'fallback' => 'x']);
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        $run = $this->app->make(Plexus::class)->run('st', ['text' => 'hello'], null, $version->fresh());

        $this->assertSame('failed', $run->status);
        $this->assertStringContainsString('The withhold pattern does not compile.', (string) $run->fresh()->error);
    }

    // Fails without: nothing; pins a host's way (positional, through the facade, no validator) and that its two guard nodes import.
    public function test_a_hosts_guards_import_registered_positionally_through_the_facade()
    {
        Facade::guard('shop.money', fn (string $text) => $text, ['buyer_may'], '1');
        $graph = $this->graph(['use' => 'shop.money', 'text' => '{{ last.text }}', 'buyer_may' => false]);
        $graph['nodes'][] = ['id' => 'g2', 'type' => 'guard', 'config' => ['use' => 'shop.money', 'text' => '{{ last.text }}', 'buyer_may' => true]];
        $graph['edges'] = [
            ['from' => 'start', 'port' => 'out', 'to' => 'g'],
            ['from' => 'g', 'port' => 'out', 'to' => 'g2'],
            ['from' => 'g2', 'port' => 'out', 'to' => 'end'],
        ];
        $file = ['plexus' => 1, 'flow' => ['slug' => 'shop', 'name' => 'Shop'], 'version' => ['note' => null, 'graph' => $graph, 'knowledge' => []]];

        $version = $this->app->make(Plexus::class)->import($file);

        $this->assertSame('draft', $version->state);
    }

    // Fails without: a validator that throws escapes the import as a bare exception, a 500.
    public function test_a_validator_that_throws_is_the_nodes_problem_not_an_exception()
    {
        Facade::guard('shaky', fn (string $text) => $text, [], null, fn (array $config) => throw new \RuntimeException('boom'));

        $this->assertSame(['g: the guard shaky could not check its options (RuntimeException)'], $this->refused(['use' => 'shaky']));
    }

    // Fails without: nothing; pins that a validator of a host guard is asked, and only for its own guard.
    public function test_a_host_guards_validator_is_asked_and_only_for_that_guard()
    {
        $this->app->make(Registry::class)->guard('mine', fn (string $text) => $text, [], null, fn (array $config) => isset($config['n']) && ! is_int($config['n']) ? ['n must be a whole number'] : []);

        $this->assertSame(['g: n must be a whole number'], $this->refused(['use' => 'mine', 'n' => 'x']));
        $this->assertSame('draft', $this->app->make(Plexus::class)->import($this->file(['use' => 'mine', 'n' => 3]))->state);
    }
}
