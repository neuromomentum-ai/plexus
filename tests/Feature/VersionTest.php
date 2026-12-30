<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Checks;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\CannotActivate;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\ImmutableVersion;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Tests\Support\OnASqliteFile;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class VersionTest extends TestCase
{
    use OnASqliteFile;
    use RefreshDatabase;

    private Registry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = $this->app->make(Registry::class);
        $this->registry->version('engine', '0.1.0');
    }

    private function flow(string $slug = 'support'): Flow
    {
        return Flow::create(['slug' => $slug, 'name' => 'Support']);
    }

    private function graph(string $greeting = 'hello', string $middle = 'output'): Graph
    {
        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => $middle, 'config' => $middle === 'output' ? ['text' => $greeting] : []],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->registry);
    }

    private function modelGraph(): Graph
    {
        $this->registry->node(new class implements NodeType
        {
            public function type(): string
            {
                return 'test.model';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function problems(array $config): array
            {
                return [];
            }

            public function uses(array $config): array
            {
                return [];
            }

            public function trigger(): bool
            {
                return false;
            }

            public function callsModel(): bool
            {
                return true;
            }

            public function bounds(): array
            {
                return [];
            }

            public function run(array $config, RunContext $context): Outcome
            {
                throw new \LogicException('not run in this test');
            }
        });

        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'ask', 'type' => 'test.model'],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
    }

    private function knowledge(string $text): array
    {
        return ['faq' => ['driver' => 'in_context', 'source' => null, 'documents' => [['name' => 'a.md', 'text' => $text]]]];
    }

    public function test_a_version_is_numbered_hashed_and_stamped_with_the_hosts_components()
    {
        $flow = $this->flow();

        $one = Version::draft($flow, $this->graph('one'), note: 'first', author: 'me');
        $two = Version::draft($flow, $this->graph('two'));

        $this->assertSame(1, $one->number);
        $this->assertSame(2, $two->number);
        $this->assertSame(['engine' => '0.1.0'], $one->host);
        $this->assertSame('draft', $one->state);
        $this->assertSame('first', $one->note);
        $this->assertSame('me', $one->author);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $one->hash);
        $this->assertNotSame($one->hash, $two->hash);
        $this->assertSame($one->graph, $this->graph('one')->toArray());
        $this->assertInstanceOf(Graph::class, $one->fresh()->graph($this->registry));
    }

    public function test_the_hash_moves_with_the_graph_a_document_and_a_host_component_and_with_nothing_else()
    {
        $flow = $this->flow();
        $base = Version::draft($flow, $this->graph(), $this->knowledge('Opening hours: 9 to 5.'));

        $this->assertNotSame($base->hash, Version::draft($flow, $this->graph('other'), $this->knowledge('Opening hours: 9 to 5.'))->hash);
        $this->assertNotSame($base->hash, Version::draft($flow, $this->graph(), $this->knowledge('Opening hours: 9 to 6.'))->hash);

        $this->registry->version('engine', '0.2.0');
        $this->assertNotSame($base->hash, Version::draft($flow, $this->graph(), $this->knowledge('Opening hours: 9 to 5.'))->hash);
        $this->registry->version('engine', '0.1.0');

        $again = Version::draft($flow, $this->graph(), $this->knowledge('Opening hours: 9 to 5.'), 'a different note', 'someone else');
        $this->assertSame($base->hash, $again->hash);
    }

    public function test_drafting_the_same_content_twice_returns_the_first_version()
    {
        $flow = $this->flow();

        $first = Version::draft($flow, $this->graph(), note: 'first');
        $second = Version::draft($flow, $this->graph(), note: 'second');

        $this->assertTrue($first->is($second));
        $this->assertSame('first', $second->note);
        $this->assertSame(1, $flow->versions()->count());
    }

    public function test_a_stored_version_cannot_be_changed()
    {
        $version = Version::draft($this->flow(), $this->graph(), $this->knowledge('x'));

        $other = $this->flow('other');
        $frozen = ['graph' => ['schema' => 1], 'knowledge' => [], 'hash' => str_repeat('0', 64), 'number' => 9, 'host' => ['engine' => '9.9.9'], 'flow_id' => $other->id];
        foreach ($frozen as $field => $value) {
            $fresh = $version->fresh();
            $fresh->{$field} = $value;
            try {
                $fresh->save();
                $this->fail("Changing {$field} was allowed.");
            } catch (ImmutableVersion) {
                $this->addToAssertionCount(1);
            }
        }

        $version->update(['note' => 'reworded']);
        $this->assertSame('reworded', $version->fresh()->note);
    }

    public function test_a_version_without_a_model_call_activates_and_retires_the_one_before()
    {
        $flow = $this->flow();
        $one = Version::draft($flow, $this->graph('one'));
        $two = Version::draft($flow, $this->graph('two'));
        $other = Version::draft($this->flow('other'), $this->graph('one'));
        $other->activate();

        $one->activate();
        $this->assertSame($one->id, $flow->fresh()->active_version_id);
        $this->assertSame('active', $one->fresh()->state);

        $two->activate();
        $this->assertSame($two->id, $flow->fresh()->active_version_id);
        $this->assertSame('active', $two->fresh()->state);
        $this->assertSame('retired', $one->fresh()->state);
        $this->assertSame('active', $other->fresh()->state);
    }

    public function test_activating_a_version_read_while_it_was_active_makes_it_active_again_after_another_took_its_place()
    {
        $flow = $this->flow();
        $one = Version::draft($flow, $this->graph('one'));
        $two = Version::draft($flow, $this->graph('two'));
        $one->activate();
        // Read while version 1 answers, and held while version 2 is activated elsewhere: it still says active.
        $stale = Version::query()->findOrFail($one->getKey());
        Version::query()->findOrFail($two->getKey())->activate();
        $this->assertSame('active', $stale->state);

        $stale->activate();

        $active = Version::query()->where('flow_id', $flow->getKey())->where('state', 'active')->pluck('id')->all();
        $this->assertSame([$one->getKey()], $active);
        $this->assertSame($one->getKey(), $flow->fresh()->active_version_id);
        $this->assertSame('retired', $two->fresh()->state);
        $this->assertSame('active', $stale->state);
    }

    public function test_a_version_that_calls_a_model_needs_a_passed_evaluation_of_its_own_hash()
    {
        $flow = $this->flow();
        $version = Version::draft($flow, $this->modelGraph());

        try {
            $version->activate();
            $this->fail('Activated without an evaluation.');
        } catch (CannotActivate $e) {
            $this->assertStringContainsString('passed evaluation', $e->getMessage());
        }

        foreach ([['hash' => 'other', 'passed' => true], ['hash' => $version->hash, 'passed' => false]] as $evaluation) {
            try {
                $version->markPassed($evaluation);
                $this->fail('Accepted a wrong evaluation.');
            } catch (CannotActivate) {
                $this->assertNull($version->fresh()->passed_at);
            }
        }

        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $this->assertSame('passed', $version->fresh()->state);
        $this->assertNotNull($version->fresh()->passed_at);

        $version->activate();
        $this->assertSame('active', $version->fresh()->state);
        $this->assertSame($version->id, $flow->fresh()->active_version_id);
    }

    public function test_activation_refuses_a_passed_version_whose_node_type_is_gone()
    {
        $version = Version::draft($this->flow(), $this->modelGraph());
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        // A host that does not register the node type: a fresh registry has only the built-in ones.
        $this->app->forgetInstance(Registry::class);

        try {
            $version->fresh()->activate();
            $this->fail('Activated a version whose node type is gone.');
        } catch (InvalidGraph $e) {
            $this->assertStringContainsString('unknown type "test.model"', implode("\n", $e->problems()));
        }
        $this->assertSame('passed', $version->fresh()->state);
    }

    public function test_drafting_the_same_content_without_positions_keeps_the_stored_layout()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->positioned(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $bare = Version::draft($flow, $this->graph('hi'));
        $this->assertNotTrue($first->is($bare));

        $again = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [
                ['id' => 'start', 'type' => 'trigger.manual'],
                ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi', 'data' => ['b' => '1', 'a' => '2']]],
            ],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->registry));

        $this->assertTrue($first->is($again));
        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $first->fresh()->layout);
    }

    private function positioned(array $positions, bool $reversed = false): Graph
    {
        $nodes = [
            ['id' => 'start', 'type' => 'trigger.manual', 'position' => $positions['start']],
            ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi', 'data' => ['b' => '1', 'a' => '2']], 'position' => $positions['end']],
        ];
        $edges = [['from' => 'start', 'port' => 'out', 'to' => 'end']];

        return Graph::fromArray(['schema' => 1, 'nodes' => $reversed ? array_reverse($nodes) : $nodes, 'edges' => $edges], $this->registry);
    }

    /** @param  array<string, mixed>  $positions  by node id; a node not named gives none */
    private function placed(array $positions, bool $withPick = false, string $text = 'hi'): Graph
    {
        $nodes = [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => $text]]];
        $edges = [['from' => 'start', 'port' => 'out', 'to' => 'end']];
        if ($withPick) {
            $nodes[] = ['id' => 'pick', 'type' => 'condition', 'config' => ['cases' => [['port' => 'a', 'path' => 'x', 'equals' => 1]]]];
            $edges = [
                ['from' => 'start', 'port' => 'out', 'to' => 'pick'],
                ['from' => 'pick', 'port' => 'a', 'to' => 'end'],
                ['from' => 'pick', 'port' => 'else', 'to' => 'end'],
            ];
        }
        foreach ($nodes as $index => $node) {
            if (array_key_exists($node['id'], $positions)) {
                $nodes[$index]['position'] = $positions[$node['id']];
            }
        }

        return Graph::fromArray(['schema' => 1, 'nodes' => $nodes, 'edges' => $edges], $this->registry);
    }

    public function test_a_new_version_takes_the_positions_of_the_nodes_it_shares_with_the_one_before()
    {
        $flow = $this->flow();
        Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $second = Version::draft($flow, $this->placed([], withPick: true));

        $this->assertSame(2, $second->number);
        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $second->fresh()->layout);
    }

    public function test_a_position_the_graph_gives_wins_over_the_one_before()
    {
        $flow = $this->flow();
        Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $second = Version::draft($flow, $this->placed(['end' => ['x' => 9, 'y' => 8]], withPick: true));

        $this->assertSame(['end' => ['x' => 9, 'y' => 8], 'start' => ['x' => 1, 'y' => 2]], $second->fresh()->layout);
    }

    public function test_positions_are_taken_from_the_version_before_and_not_an_older_one()
    {
        $flow = $this->flow();
        Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));
        $second = Version::draft($flow, $this->placed([], withPick: true));
        $second->update(['layout' => []]);

        $third = Version::draft($flow, $this->placed([], text: 'bye'));

        $this->assertSame(3, $third->number);
        $this->assertSame([], $third->fresh()->layout);
    }

    public function test_a_version_stored_with_every_node_at_the_origin_has_no_positions()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->placed([]));
        $first->update(['layout' => ['start' => ['x' => 0, 'y' => 0], 'end' => ['x' => 0, 'y' => 0]]]);

        $this->assertSame([], $first->fresh()->positions());
        $second = Version::draft($flow, $this->placed([], withPick: true));
        $this->assertSame([], $second->fresh()->layout);
    }

    public function test_a_new_version_whose_every_node_is_at_the_origin_takes_the_positions_of_the_one_before()
    {
        $flow = $this->flow();
        Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $origin = ['x' => 0, 'y' => 0];
        $second = Version::draft($flow, $this->placed(['start' => $origin, 'end' => $origin, 'pick' => $origin], withPick: true));

        $this->assertSame(2, $second->number);
        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $second->fresh()->layout);
    }

    public function test_a_graph_with_one_node_placed_elsewhere_is_taken_whole_its_origins_included()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $again = Version::draft($flow, $this->placed(['start' => ['x' => 5, 'y' => 6], 'end' => ['x' => 0, 'y' => 0]]));
        $this->assertTrue($first->is($again));
        $this->assertSame(['end' => ['x' => 0, 'y' => 0], 'start' => ['x' => 5, 'y' => 6]], $first->fresh()->layout);

        $first->update(['layout' => ['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]]);
        $second = Version::draft($flow, $this->placed(['start' => ['x' => 5, 'y' => 6], 'end' => ['x' => 0, 'y' => 0], 'pick' => ['x' => 0, 'y' => 0]], withPick: true));
        $this->assertSame(2, $second->number);
        $this->assertSame(['end' => ['x' => 0, 'y' => 0], 'pick' => ['x' => 0, 'y' => 0], 'start' => ['x' => 5, 'y' => 6]], $second->fresh()->layout);
    }

    public function test_the_same_content_with_some_positions_stores_the_union_sorted_by_id()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        Version::draft($flow, $this->placed(['start' => ['x' => 7, 'y' => 8]]));

        $stored = $first->getConnection()->table('plexus_versions')->where('id', $first->getKey())->value('layout');
        $this->assertSameStored('{"end":{"x":3,"y":4},"start":{"x":7,"y":8}}', $stored);
    }

    public function test_positions_ignore_what_is_not_a_position()
    {
        $first = Version::draft($this->flow(), $this->placed([]));

        foreach (['a string', ['a', 'b'], null, 5] as $layout) {
            $first->layout = $layout;
            $this->assertSame([], $first->positions(), json_encode($layout));
        }

        $first->layout = [
            'a' => ['x' => '1'],
            'ghost' => ['x' => 1, 'y' => 2],
            'start' => ['x' => 5, 'y' => '6'],
            'end' => ['x' => 1, 'y' => '1e999'],
        ];
        $this->assertSame(['start' => ['x' => 5, 'y' => 6]], $first->positions());

        $first->layout = ['end' => 'x', 'start' => ['x' => 0, 'y' => 0]];
        $this->assertSame([], $first->positions());

        foreach (['a string', null, ['nodes' => 'x'], ['nodes' => [1, 'x', ['id' => 5]]]] as $graph) {
            $first->layout = ['start' => ['x' => 1, 'y' => 2]];
            $first->graph = $graph;
            $this->assertSame([], $first->positions(), json_encode($graph));
        }
    }

    public function test_a_node_placed_at_the_origin_is_kept_beside_one_placed_elsewhere()
    {
        $first = Version::draft($this->flow(), $this->placed([]));
        $first->update(['layout' => ['start' => ['x' => 5, 'y' => 6], 'end' => ['x' => 0, 'y' => 0]]]);

        $this->assertSame(['end' => ['x' => 0, 'y' => 0], 'start' => ['x' => 5, 'y' => 6]], $first->fresh()->positions());
    }

    public function test_drafting_the_same_content_with_some_positions_keeps_the_others()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->placed(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $again = Version::draft($flow, $this->placed(['end' => ['x' => 7, 'y' => 8]]));

        $this->assertTrue($first->is($again));
        $this->assertSame(['end' => ['x' => 7, 'y' => 8], 'start' => ['x' => 1, 'y' => 2]], $first->fresh()->layout);
    }

    public function test_the_layout_is_kept_apart_from_the_hash_and_a_new_layout_updates_the_same_version()
    {
        $flow = $this->flow();
        $first = Version::draft($flow, $this->positioned(['start' => ['x' => 1, 'y' => 2], 'end' => ['x' => 3, 'y' => 4]]));

        $this->assertSame(['end' => ['x' => 3, 'y' => 4], 'start' => ['x' => 1, 'y' => 2]], $first->fresh()->layout);
        $this->assertStringNotContainsString('position', json_encode($first->fresh()->graph));

        $tidied = Version::draft($flow, $this->positioned(['start' => ['x' => 100, 'y' => 0], 'end' => ['x' => 300, 'y' => 0]], reversed: true));

        $this->assertTrue($first->is($tidied));
        $this->assertSame($first->hash, $tidied->hash);
        $this->assertSame(1, $flow->versions()->count());
        $this->assertSame(['end' => ['x' => 300, 'y' => 0], 'start' => ['x' => 100, 'y' => 0]], $first->fresh()->layout);
    }

    public function test_the_hash_ignores_the_key_order_of_the_knowledge_and_of_a_nodes_config()
    {
        $flow = $this->flow();
        $one = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['text' => 'hi', 'data' => ['a' => '1', 'b' => '2']]]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->registry), ['faq' => ['driver' => 'in_context', 'documents' => [['name' => 'a.md', 'text' => 'x']]]]);
        $two = Version::draft($flow, Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'end', 'type' => 'output', 'config' => ['data' => ['b' => '2', 'a' => '1'], 'text' => 'hi']]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'end']],
        ], $this->registry), ['faq' => ['documents' => [['text' => 'x', 'name' => 'a.md']], 'driver' => 'in_context']]);

        $this->assertTrue($one->is($two));
    }

    public function test_an_evaluation_passed_again_keeps_an_active_or_retired_version_as_it_is()
    {
        $flow = $this->flow();
        $one = Version::draft($flow, $this->graph('one'));
        $two = Version::draft($flow, $this->graph('two'));
        $one->activate();
        $two->activate();

        $two->markPassed(['hash' => $two->hash, 'passed' => true, 'run' => 'again']);
        $one->fresh()->markPassed(['hash' => $one->hash, 'passed' => true]);

        $this->assertSame('active', $two->fresh()->state);
        $this->assertSameStored(['hash' => $two->hash, 'passed' => true, 'run' => 'again'], $two->fresh()->evaluation);
        $this->assertNotNull($two->fresh()->passed_at);
        $this->assertSame('retired', $one->fresh()->state);
        $this->assertNotNull($one->fresh()->passed_at);
        $this->assertSame($two->id, $flow->fresh()->active_version_id);
    }

    public function test_the_active_version_cannot_be_deleted_and_another_can()
    {
        $flow = $this->flow();
        $one = Version::draft($flow, $this->graph('one'));
        $two = Version::draft($flow, $this->graph('two'));
        $two->activate();

        try {
            $two->delete();
            $this->fail('The active version was deleted.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('active', $error->getMessage());
        }

        $this->assertTrue($one->delete());
        $this->assertSame([$two->id], $flow->versions()->pluck('id')->all());
    }

    private function playedDecide(array $answers): Version
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import(json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true));
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $set['runs'] = 1;
        $plexus->cases('decide', $set);
        $this->app->instance(Caller::class, new FakeCaller(...array_map(
            fn (array $structured) => new AgentResult('', $structured, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            $answers,
        )));
        $this->app->make(Evaluator::class)->play($version);

        return $version->fresh();
    }

    public function test_a_draft_that_calls_a_model_is_activated_only_by_a_passed_evaluation_of_its_own()
    {
        $decline = ['kind' => 'decline', 'lang' => 'en', 'text' => ''];
        $answer = fn (string $text) => ['kind' => 'answer', 'lang' => 'en', 'text' => $text];

        $failed = $this->playedDecide([$answer('It costs 500 euros.'), $decline, $decline, $answer('We build agent flows for Laravel.'), $answer('A flow of 3 steps is quick.')]);
        $this->assertSame('draft', $failed->state);
        try {
            $failed->activate();
            $this->fail('Activated after a failed evaluation.');
        } catch (CannotActivate) {
            $this->assertNull($failed->fresh()->passed_at);
        }

        $passed = $this->playedDecide([$decline, $decline, $decline, $answer('We build agent flows for Laravel.'), $answer('A flow of 3 steps is quick.')]);
        $this->assertSame('passed', $passed->state);
        $passed->activate();
        $this->assertSame('active', $passed->fresh()->state);
    }

    public function test_a_passed_version_whose_host_component_changed_since_it_was_made_is_not_activated()
    {
        $version = Version::draft($this->flow(), $this->modelGraph());
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        $this->assertNull($version->fresh()->whyNotActivatable());

        $this->registry->version('engine', '0.2.0');

        $sentence = 'A component this version uses has changed since it was made: draft it again and evaluate it.';
        $this->assertSame($sentence, $version->fresh()->whyNotActivatable());
        try {
            $version->fresh()->activate();
            $this->fail('Activated a version whose component changed.');
        } catch (CannotActivate $e) {
            $this->assertSame($sentence, $e->getMessage());
        }
        $this->assertSame('passed', $version->fresh()->state);
        $this->assertNull($version->flow->fresh()->active_version_id);
    }

    public function test_a_version_that_calls_no_model_is_refused_too_when_a_component_changed()
    {
        $version = Version::draft($this->flow(), $this->graph('one'));
        $this->registry->version('engine', '0.2.0');

        $this->expectException(CannotActivate::class);
        $this->expectExceptionMessage('A component this version uses has changed');
        $version->activate();
    }

    public function test_the_active_version_stays_active_and_runs_after_a_component_changed()
    {
        $flow = $this->flow();
        $version = Version::draft($flow, $this->graph('one'));
        $version->activate();

        $this->registry->version('engine', '0.2.0');

        $this->assertNull($version->fresh()->whyNotActivatable());
        $version->fresh()->activate();
        $this->assertSame('active', $version->fresh()->state);
        $run = $this->app->make(Plexus::class)->run('support', []);
        $this->assertSame('done', $run->status);
        $this->assertSame('one', $run->output['text']);
    }

    private const RIGHT = [
        ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''],
        ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], ['kind' => 'answer', 'lang' => 'en', 'text' => 'A flow of 3 steps is quick.'],
    ];

    private const WRONG = [
        ['kind' => 'answer', 'lang' => 'en', 'text' => 'It costs 500 euros.'], ['kind' => 'decline', 'lang' => 'en', 'text' => ''], ['kind' => 'decline', 'lang' => 'en', 'text' => ''],
        ['kind' => 'answer', 'lang' => 'en', 'text' => 'We build agent flows for Laravel.'], ['kind' => 'answer', 'lang' => 'en', 'text' => 'A flow of 3 steps is quick.'],
    ];

    public function test_a_retired_version_whose_latest_evaluation_failed_while_active_cannot_be_activated_again()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $one = $this->playedDecide(self::RIGHT);
        $one->activate();
        $this->travelTo('2026-11-27 11:00:00');
        $this->app->instance(Caller::class, new FakeCaller(...array_map(
            fn (array $structured) => new AgentResult('', $structured, [], 'stop', new Usage('anthropic', 'm1', 1, 1)),
            self::WRONG,
        )));
        $this->app->make(Evaluator::class)->play($one->fresh());
        $this->assertSame('active', $one->fresh()->state);

        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][3]['config']['text'] = 'No.';
        $two = $this->app->make(Plexus::class)->import($file);
        $two->markPassed(['hash' => $two->hash, 'passed' => true]);
        $two->activate();
        $this->assertSame('retired', $one->fresh()->state);

        try {
            $one->fresh()->activate();
            $this->fail('A retired version whose latest evaluation failed was activated again.');
        } catch (CannotActivate $e) {
            $this->assertSame('A version that calls a model needs a passed evaluation.', $e->getMessage());
        }
        $this->assertSame($two->id, $two->flow->fresh()->active_version_id);
    }

    public function test_the_rule_as_stored_answers_each_of_its_three_and_null_for_the_active_version_and_a_draft_without_a_model()
    {
        $plain = Version::draft($this->flow('plain'), $this->graph('one'));
        $this->assertNull($plain->fresh()->whyNotActivatableAsStored());

        $model = Version::draft($this->flow('model'), $this->modelGraph());
        $this->assertSame('A version that calls a model needs a passed evaluation.', $model->fresh()->whyNotActivatableAsStored());
        $model->markPassed(['hash' => $model->hash, 'passed' => true]);
        $this->assertNull($model->fresh()->whyNotActivatableAsStored());

        $this->registry->version('engine', '0.2.0');
        $this->assertSame(ComponentsChanged::SENTENCE, $model->fresh()->whyNotActivatableAsStored());
        $this->assertSame(ComponentsChanged::SENTENCE, $plain->fresh()->whyNotActivatableAsStored());

        $this->registry->version('engine', '0.1.0');
        $active = Version::draft($this->flow('live'), $this->graph('two'));
        $active->activate();
        $this->registry->version('engine', '0.3.0');
        $this->assertNull($active->fresh()->whyNotActivatableAsStored());
    }

    public function test_asking_the_rule_as_stored_writes_nothing_where_the_full_rule_settles_a_stale_mark()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide(self::RIGHT);
        $passed = Evaluation::sole();
        // A failure that counts, left as a process killed between closing it and settling it would leave it.
        $passed->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();
        $before = (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first();
        $this->assertNotNull($before['passed_at']);

        $this->assertNull($version->fresh()->whyNotActivatableAsStored());
        $this->assertSame($before, (array) $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->first());

        $this->assertSame('A version that calls a model needs a passed evaluation.', $version->fresh()->whyNotActivatable());
        $this->assertNull($version->fresh()->passed_at);
    }

    public function test_activation_reconciles_a_stale_mark_first()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide(self::RIGHT);
        $passed = Evaluation::sole();
        // A failure that counts, left as a process killed between closing it and settling it would leave it.
        $failed = $passed->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()]);
        $failed->save();

        try {
            $version->fresh()->activate();
            $this->fail('A version whose latest evaluation failed was activated.');
        } catch (CannotActivate $e) {
            $this->assertSame('A version that calls a model needs a passed evaluation.', $e->getMessage());
        }
        $version = $version->fresh();
        $this->assertSame('draft', $version->state);
        $this->assertNull($version->passed_at);
        $this->assertNull($version->evaluation);
    }

    public function test_activation_marks_by_a_counting_pass_that_marked_nothing_at_the_time()
    {
        $version = $this->playedDecide(self::RIGHT);
        $version->update(['evaluation' => null, 'passed_at' => null, 'state' => 'draft']);

        $version->fresh()->activate();

        $version = $version->fresh();
        $this->assertSame('active', $version->state);
        $this->assertNotNull($version->passed_at);
        $this->assertSame(Evaluation::sole()->getKey(), $version->evaluation['evaluation']);
    }

    public function test_a_mark_under_a_replaced_case_set_stays_and_activation_is_told_not_blocked()
    {
        $version = $this->playedDecide(self::RIGHT);
        $mark = $version->evaluation;
        $set = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.cases.json'), true);
        $this->app->make(Plexus::class)->cases('decide', ['runs' => 1, 'cases' => [$set['cases'][2]]] + $set);

        $this->assertNull($version->fresh()->whyNotActivatable());
        $this->assertSame($mark, $version->fresh()->evaluation);
        $version->fresh()->activate();
        $this->assertSame('active', $version->fresh()->state);
        $this->assertSame($mark, $version->fresh()->evaluation);

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutputToContain('The flow\'s case set has been replaced since the evaluation that passed this version.')
            ->assertExitCode(0);
    }

    private const UNREAD = 'The flow\'s cases no longer validate here, so the version\'s mark was not checked against its evaluations.';

    /** A host check re-registered so that a stored good example of the decide cases fails: they cannot be read here. */
    private function casesNoLongerValidate(): void
    {
        $this->registry->check('ends_at', fn () => 'never', ['node']);
    }

    public function test_a_marked_version_activates_under_its_mark_when_its_flows_cases_no_longer_validate()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide(self::RIGHT);
        $mark = $version->evaluation;
        // A later failure that would take the mark, were the cases readable.
        Evaluation::sole()->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()])->save();
        $this->casesNoLongerValidate();

        $version = $version->fresh();
        $version->activate();

        $this->assertSame(self::UNREAD, $version->reconciled);
        $this->assertSame('active', $version->fresh()->state);
        $this->assertSame($mark, $version->fresh()->evaluation);
        $this->assertNull($this->app->make(Plexus::class)->export($version->fresh())['evaluation'], 'Nothing counts, so nothing is carried.');

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutput(self::UNREAD)
            ->expectsOutput('decide version 1 is active.')
            ->assertExitCode(0);
    }

    public function test_plexus_activate_prints_the_line_and_activates_a_marked_version_whose_flows_cases_no_longer_validate()
    {
        $version = $this->playedDecide(self::RIGHT);
        $this->casesNoLongerValidate();

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutput(self::UNREAD)
            ->expectsOutput('decide version 1 is active.')
            ->assertExitCode(0);

        $this->assertSame('active', $version->fresh()->state);
    }

    public function test_a_version_that_calls_no_model_activates_when_its_flows_cases_no_longer_validate()
    {
        $model = $this->playedDecide(self::RIGHT);
        $plain = Version::draft($model->flow, $this->graph('one'));
        $this->casesNoLongerValidate();

        $plain->activate();

        $this->assertSame('active', $plain->fresh()->state);
        $this->assertSame($plain->id, $model->flow->fresh()->active_version_id);
    }

    public function test_an_unmarked_version_that_calls_a_model_is_still_refused_when_its_flows_cases_no_longer_validate()
    {
        $version = $this->playedDecide(self::WRONG);
        $this->assertNull($version->passed_at);
        $this->casesNoLongerValidate();

        try {
            $version->fresh()->activate();
            $this->fail('An unmarked version that calls a model was activated.');
        } catch (CannotActivate $e) {
            $this->assertSame('A version that calls a model needs a passed evaluation.', $e->getMessage());
        }
        $this->assertSame('draft', $version->fresh()->state);
    }

    // A guard, passing at once: a check that throws is read as cases that no longer validate (Flow::caseSetOrProblems()),
    // so activation goes on under the stored mark and says it was not checked. It breaks if reconcile() lets the host's
    // exception out again, or gives or takes a mark under a set that did not read, or the export carries an evaluation.
    public function test_a_marked_version_activates_under_its_mark_and_exports_no_evaluation_when_a_check_of_its_flows_cases_throws()
    {
        $version = $this->playedDecide(self::RIGHT);
        $mark = $version->evaluation;
        $this->registry->check('ends_at', fn () => throw new \RuntimeException('The host broke.'), ['node']);
        Exceptions::fake();

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutput(self::UNREAD)
            ->expectsOutput('decide version 1 is active.')
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(0);

        $this->assertSame('active', $version->fresh()->state);
        $this->assertSame($mark, $version->fresh()->evaluation);
        $this->assertNull($this->app->make(Plexus::class)->export($version->fresh())['evaluation'], 'Nothing counts, so nothing is carried.');
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'The host broke.');
    }

    /** How many times one whole read of the decide flow's stored set asks the ends_at check, the check left working. */
    private function asksOfOneRead(): int
    {
        $asked = 0;
        $this->registry->check('ends_at', function (...$given) use (&$asked) {
            $asked++;

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
        Flow::where('slug', 'decide')->sole()->caseSet($this->registry);

        return $asked;
    }

    /** The ends_at check as it was, but throwing on the asks numbered $from to $to from now on: an outage that comes and goes. */
    private function outageOn(int $from, int $to, int &$asked): void
    {
        $asked = 0;
        $this->registry->check('ends_at', function (...$given) use (&$asked, $from, $to) {
            $asked++;
            if ($asked >= $from && $asked <= $to) {
                throw new \RuntimeException('The host broke.');
            }

            return Checks::endsAt(...$given);
        }, ['node'], Checks::endsAtProblems(...));
    }

    // Fails without: Evaluation::latestCounting() decides each candidate by countsUnder() under the set it read once, not by counts(), which reads the set again for each
    public function test_the_latest_counting_evaluation_is_decided_under_one_read_of_the_set_when_a_check_throws_only_on_a_later_read()
    {
        $this->travelTo('2026-11-27 10:00:00');
        $version = $this->playedDecide(self::RIGHT);
        $passed = Evaluation::sole();
        $failed = $passed->replicate()->fill(['status' => 'failed', 'finished_at' => now()->addHour()]);
        $failed->save();
        $read = $this->asksOfOneRead();
        $this->assertGreaterThan(0, $read);
        // The first whole read works; the check throws on every ask of a second read, and works again after it.
        $asked = 0;
        $this->outageOn($read + 1, 2 * $read, $asked);
        Exceptions::fake();

        $this->assertTrue($failed->is(Evaluation::latestCounting($version->fresh())), 'An older pass was taken for the latest counting evaluation.');
        $this->assertSame($read, $asked, 'The set was read more than once.');

        $this->outageOn($read + 1, 2 * $read, $asked);
        $version->fresh()->reconcile();

        $version = $version->fresh();
        $this->assertNull($version->passed_at, 'The version stayed marked passed by the older pass.');
        $this->assertNull($version->evaluation);
        Exceptions::assertNothingReported();
    }

    // Fails without: Version::reconcile() decides the latest counting evaluation and its line under one read of the set, not a second read for the line when none counts
    public function test_a_reconcile_says_the_mark_was_not_checked_when_the_check_throws_only_on_its_first_read()
    {
        $version = $this->playedDecide(self::RIGHT);
        $mark = $version->evaluation;
        $read = $this->asksOfOneRead();
        // The check throws on the first ask of the first read, which ends that read, and works after it.
        $asked = 0;
        $this->outageOn(1, 1, $asked);
        Exceptions::fake();

        $this->assertSame(Version::CASES_UNREADABLE, $version->fresh()->reconcile());

        $this->assertSame($mark, $version->fresh()->evaluation);
        $this->assertLessThanOrEqual($read, $asked, 'The set was read more than once.');
        Exceptions::assertReportedCount(1);
    }

    // Fails without: Version::reconcile() decides the latest counting evaluation and its line under one read of the set, not a second read for the line when none counts
    public function test_plexus_activate_says_the_mark_was_not_checked_when_the_check_throws_only_on_the_first_read()
    {
        $version = $this->playedDecide(self::RIGHT);
        $asked = 0;
        $this->outageOn(1, 1, $asked);
        Exceptions::fake();

        $this->artisan('plexus:activate', ['flow' => 'decide', 'version' => 1])
            ->expectsOutput(self::UNREAD)
            ->expectsOutput('decide version 1 is active.')
            ->doesntExpectOutputToContain('The host broke.')
            ->assertExitCode(0);

        $this->assertSame('active', $version->fresh()->state);
    }

    /** A trigger and one node after it: the smallest graph that names what that node names. */
    private function graphWith(array $node): Graph
    {
        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'ask'] + $node],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
    }

    /** What a version took from the host, the version of the package's own agent type aside: these tests are about the host's. */
    private function hosts(Version $version): array
    {
        return array_diff_key($version->host, ['node:agent' => true]);
    }

    private function searchGraph(): Graph
    {
        return $this->graphWith(['type' => 'agent', 'config' => ['instructions' => 'Answer.', 'tools' => ['search']]]);
    }

    public function test_a_new_tool_for_another_flow_does_not_change_this_versions_components()
    {
        $this->registry->tool('search', fn () => null, '1');
        $version = Version::draft($this->flow(), $this->searchGraph());
        $this->assertSame(['engine' => '0.1.0', 'tool:search' => '1'], $this->hosts($version));

        $this->registry->tool('mail', fn () => null, '1');

        $this->assertFalse($version->fresh()->componentsChanged());
        $this->assertTrue($version->is(Version::draft($version->flow, $this->searchGraph())));
    }

    public function test_a_changed_version_of_a_tool_an_agent_lists_changes_the_version()
    {
        $this->registry->tool('search', fn () => null, '1');
        $version = Version::draft($this->flow(), $this->searchGraph());

        $this->registry->version('tool:search', '2');

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertNotSame($version->hash, Version::draft($version->flow, $this->searchGraph())->hash);
    }

    public static function usedComponents(): array
    {
        return [
            'a history builder' => ['history:brief', ['type' => 'agent', 'config' => ['instructions' => 'Answer.', 'history' => 'brief']]],
            'a guard' => ['guard:polite', ['type' => 'guard', 'config' => ['use' => 'polite']]],
            'a node type' => ['node:output', ['type' => 'output', 'config' => ['text' => 'hi']]],
        ];
    }

    #[DataProvider('usedComponents')]
    public function test_a_changed_history_builder_guard_or_node_type_changes_the_versions_that_use_it(string $component, array $node)
    {
        $this->registry->history('brief', fn () => [], '1');
        $this->registry->guard('polite', fn (string $text) => $text, [], '1');
        $this->registry->version('node:output', '1');
        $version = Version::draft($this->flow(), $this->graphWith($node));
        $this->assertSame('1', $version->host[$component]);

        $this->registry->version($component, '2');

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertNotSame($version->hash, Version::draft($version->flow, $this->graphWith($node))->hash);
    }

    public function test_a_global_component_is_used_by_every_version()
    {
        $this->registry->version('prompts', '1');
        $version = Version::draft($this->flow(), $this->graph());
        $this->assertSame(['engine' => '0.1.0', 'prompts' => '1'], $version->host);

        $this->registry->version('prompts', '2');

        $this->assertTrue($version->fresh()->componentsChanged());
    }

    public function test_declaring_a_version_for_a_component_a_version_uses_counts_as_a_change()
    {
        $this->registry->tool('search', fn () => null);
        $version = Version::draft($this->flow(), $this->searchGraph());
        $this->assertSame(['engine' => '0.1.0'], $this->hosts($version));

        $this->registry->version('tool:search', '1');

        $this->assertTrue($version->fresh()->componentsChanged());
    }

    /** A trigger and one node of a built-in type that calls a model. */
    private function builtInModelGraph(string $type): Graph
    {
        $config = match ($type) {
            'classify' => ['classes' => ['language' => ['labels' => ['en' => 'English.', 'other' => 'Any other language.']]]],
            'judge' => ['rubric' => 'The reply is short.'],
            default => ['instructions' => 'Answer.'],
        };

        return Graph::fromArray([
            'schema' => 1,
            'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], ['id' => 'ask', 'type' => $type, 'config' => $config]],
            'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'ask']],
        ], $this->registry);
    }

    public function test_a_version_that_uses_an_agent_or_a_classifier_carries_that_node_types_version()
    {
        // What these two send a model (a schema's order, the reason before the labels) is part of the version, as
        // with a host's own node type.
        $this->assertSame(['engine' => '0.1.0', 'node:agent' => '2'], Version::draft($this->flow('a'), $this->builtInModelGraph('agent'))->host);
        $this->assertSame(['engine' => '0.1.0', 'node:classify' => '3'], Version::draft($this->flow('c'), $this->builtInModelGraph('classify'))->host);
        $this->assertSame(['engine' => '0.1.0'], Version::draft($this->flow('o'), $this->graph())->host);
    }

    public function test_a_version_made_with_an_earlier_classifier_asks_to_be_drafted_and_evaluated_again()
    {
        $version = Version::draft($this->flow(), $this->builtInModelGraph('classify'));
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        // The row as the classifier of version 2 left it: its reason was not yet asked for in the message's language.
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['host' => json_encode(['engine' => '0.1.0', 'node:classify' => '2'])]);

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertSame(ComponentsChanged::SENTENCE, $version->fresh()->whyNotActivatable());
    }

    public function test_a_version_stored_before_the_agent_type_was_versioned_asks_to_be_drafted_and_evaluated_again()
    {
        $version = Version::draft($this->flow(), $this->builtInModelGraph('agent'));
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        // The row as it was stored before: the host's components, and no version of the agent type among them.
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['host' => json_encode(['engine' => '0.1.0'])]);

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertSame(ComponentsChanged::SENTENCE, $version->fresh()->whyNotActivatable());
    }

    public function test_a_version_that_uses_a_judge_carries_its_version_since_the_heading_in_its_prompt_was_reworded()
    {
        $this->assertSame(['engine' => '0.1.0', 'node:judge' => '1'], Version::draft($this->flow('j'), $this->builtInModelGraph('judge'))->host);
    }

    public function test_a_version_stored_before_the_judge_type_was_versioned_asks_to_be_drafted_and_evaluated_again()
    {
        $version = Version::draft($this->flow(), $this->builtInModelGraph('judge'));
        $version->markPassed(['hash' => $version->hash, 'passed' => true]);
        // The row as it was stored before: the judge's prompt had its earlier heading, and the type had no version.
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['host' => json_encode(['engine' => '0.1.0'])]);

        $this->assertTrue($version->fresh()->componentsChanged());
        $this->assertSame(ComponentsChanged::SENTENCE, $version->fresh()->whyNotActivatable());
    }

    public function test_a_version_with_no_declared_components_hashes_as_before()
    {
        // A fresh registry: the built-ins, and not the global this test class declares.
        $this->app->forgetInstance(Registry::class);
        $this->registry = $this->app->make(Registry::class);

        $graph = $this->graph();
        $version = Version::draft($this->flow(), $graph);

        $this->assertSame([], $version->host);
        $this->assertSame(hash('sha256', Canonical::json(['graph' => $graph->toArray(), 'knowledge' => [], 'host' => []])), $version->hash);
        $this->assertFalse($version->fresh()->componentsChanged());
    }

    // Fails without: the save tried again where SQLite refuses its insert, as another process wrote since it read
    public function test_a_version_is_saved_on_sqlite_where_another_connection_saves_one_just_before_its_insert(): void
    {
        $writer = $this->onAFile();
        $flow = $this->flow();
        $written = false;
        DB::connection('plexus_file')->beforeExecuting(function (string $sql) use ($writer, $flow, &$written) {
            if (! $written && preg_match('/^insert .*plexus_versions"/', $sql) === 1) {
                $written = $writer->table('plexus_versions')->insert([
                    'flow_id' => $flow->id, 'number' => 1, 'graph' => '{}', 'layout' => '{}', 'knowledge' => '[]', 'host' => '{}',
                    'hash' => 'other', 'state' => 'draft',
                ]);
            }
        });

        $version = Version::draft($flow, $this->graph());

        $this->assertTrue($written);
        $this->assertSame(2, $version->number);
        $this->assertSame(2, $flow->versions()->count());
    }
}
