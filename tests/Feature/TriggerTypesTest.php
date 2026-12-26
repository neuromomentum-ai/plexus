<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\HoldsAToolGone;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The two trigger types a schedule and a webhook start a flow at: each passes the run's input on, as the other two do. */
class TriggerTypesTest extends TestCase
{
    use HoldsAToolGone;
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return ['schedule' => ['trigger.schedule'], 'webhook' => ['trigger.webhook']];
    }

    // Fails without: MailTrigger registered as a node type that is a trigger.
    public function test_trigger_mail_is_a_registered_node_type(): void
    {
        $this->assertTrue($this->registry()->nodeType('trigger.mail')->trigger());
    }

    /** A flow file written here: `start` of the type leads to `reply`, an output that greets the input's text. */
    private function file(string $type, string $slug = 'started'): array
    {
        return [
            'plexus' => 1,
            'flow' => ['slug' => $slug, 'name' => 'Started'],
            'version' => ['graph' => [
                'schema' => 1,
                'nodes' => [
                    ['id' => 'start', 'type' => $type],
                    ['id' => 'reply', 'type' => 'output', 'config' => ['text' => 'Hello, {{ input.text }}.']],
                ],
                'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'reply']],
            ]],
        ];
    }

    /** The decide fixture with its first node, the trigger, of another type. */
    private function decideStartingAt(string $type): array
    {
        $file = json_decode(file_get_contents(__DIR__.'/../fixtures/decide.json'), true);
        $file['version']['graph']['nodes'][0]['type'] = $type;

        return $file;
    }

    private function registry(): Registry
    {
        return $this->app->make(Registry::class);
    }

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    /** Writes the stored graph past the frozen guard, as another writer might leave it. */
    private function stored(Version $version, mixed $graph): Version
    {
        $version->getConnection()->table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);

        return $version->fresh();
    }

    #[DataProvider('types')]
    public function test_the_type_is_a_trigger_with_one_port_and_passes_the_runs_input_on(string $type)
    {
        $node = $this->app->make(Registry::class)->nodeType($type);

        $this->assertSame([$type, ['out'], true, false, [], [], [], ['input']], [
            $node->type(), $node->ports([]), $node->trigger(), $node->callsModel(), $node->problems([]), $node->uses([]), $node->bounds(), array_column($node->form(), 'key'),
        ]);
        $outcome = $node->run([], new RunContext(['text' => 'Hi', 'week' => 49]));
        $this->assertSame(['out', ['text' => 'Hi', 'week' => 49]], [$outcome->port, $outcome->output]);
    }

    #[DataProvider('types')]
    public function test_a_graph_that_starts_at_the_type_is_imported_run_exported_and_imported_again_as_any_other(string $type)
    {
        $plexus = $this->app->make(Plexus::class);
        $version = $plexus->import($this->file($type));

        $this->assertSame($type, $version->graph($this->app->make(Registry::class))->trigger()['type']);
        $this->assertSame($type, $version->startsAt($this->app->make(Registry::class)));
        $this->assertNull($version->whyNotActivatable(), 'It calls no model: it can be activated at once.');

        // By code, whatever the trigger: on no thread it is manual, as today.
        $run = $plexus->run('started', ['text' => 'Ada'], version: $version);
        $this->assertSame(['done', 'manual', 'Hello, Ada.'], [$run->status, $run->triggered_by, $run->output['text']]);
        $first = $run->steps()->first();
        $this->assertSame(['start', $type, 'out', ['text' => 'Ada']], [$first->node_id, $first->type, $first->port, $first->output]);

        $exported = $plexus->export($version);
        $this->assertSame($type, collect($exported['version']['graph']['nodes'])->firstWhere('id', 'start')['type']);
        $this->assertTrue($version->is($plexus->import(json_decode(json_encode($exported), true))));
    }

    public function test_two_triggers_are_refused_whatever_their_types()
    {
        $pairs = [['trigger.schedule', 'trigger.webhook'], ['trigger.schedule', 'trigger.chat'], ['trigger.webhook', 'trigger.chat'], ['trigger.webhook', 'trigger.webhook']];
        foreach ($pairs as $number => [$first, $second]) {
            $file = $this->file($first, "twice-{$number}");
            $file['version']['graph']['nodes'][] = ['id' => 'other', 'type' => $second];
            $file['version']['graph']['edges'][] = ['from' => 'other', 'port' => 'out', 'to' => 'reply'];

            try {
                $this->plexus()->import($file);
                $this->fail("{$first} with {$second} was imported.");
            } catch (InvalidGraph $e) {
                $this->assertContains('a graph needs exactly one trigger, found 2', $e->problems(), "{$first} with {$second}.");
            }
        }
    }

    #[DataProvider('types')]
    public function test_a_queued_run_of_a_flow_that_starts_at_the_type_is_manual_and_a_run_on_a_thread_is_chat(string $type)
    {
        Queue::fake();
        $version = $this->plexus()->import($this->file($type));
        $version->activate();

        $queued = $this->plexus()->queue('started', ['text' => 'Ada']);

        $this->assertSame(['queued', 'manual'], [$queued->status, $queued->triggered_by]);
        Queue::assertPushed(RunQueued::class, 1);

        $threaded = $this->plexus()->run('started', ['text' => 'Ada'], $this->plexus()->thread('started', 'user'));
        $this->assertSame(['done', 'chat'], [$threaded->status, $threaded->triggered_by]);
        $this->assertSame(2, Run::query()->count());
    }

    #[DataProvider('types')]
    public function test_an_evaluation_plays_a_flow_that_starts_at_the_type(string $type)
    {
        $version = $this->plexus()->import($this->file($type));
        $this->plexus()->cases('started', [
            'runs' => 1,
            'groups' => ['greeting' => ['kind' => 'quality']],
            'cases' => [[
                'id' => 'greets',
                'group' => 'greeting',
                'turns' => ['Ada'],
                'checks' => [['use' => 'equals', 'text' => 'Hello, Ada.']],
                'good' => [['text' => 'Hello, Ada.']],
                'bad' => [['text' => 'Hello.']],
            ]],
        ]);

        $evaluation = $this->app->make(Evaluator::class)->play($version, 1);

        $this->assertSame('passed', $evaluation->status);
        $run = Run::query()->where('triggered_by', 'evaluation')->sole();
        $this->assertSame($type, $run->steps()->orderBy('sequence')->first()->type);
    }

    public function test_a_version_says_what_its_stored_graph_starts_at()
    {
        $registry = $this->registry();

        $this->assertSame('trigger.chat', $this->plexus()->import($this->decideStartingAt('trigger.chat'))->startsAt($registry));
        $this->assertSame('trigger.schedule', $this->plexus()->import($this->file('trigger.schedule', 'scheduled'))->startsAt($registry));
        $this->assertSame('trigger.webhook', $this->plexus()->import($this->file('trigger.webhook', 'hooked'))->startsAt($registry));
    }

    public function test_a_version_whose_graph_no_longer_validates_here_still_says_what_it_starts_at()
    {
        $version = $this->holdingAToolGone($this->plexus()->import($this->decideStartingAt('trigger.schedule')));

        try {
            $version->graph($this->registry());
            $this->fail('The graph validated though its tool is gone.');
        } catch (InvalidGraph $e) {
            $this->assertSame([self::TOOL_GONE], $e->problems());
        }
        $this->assertSame('trigger.schedule', $version->startsAt($this->registry()));
    }

    public function test_a_type_that_throws_when_asked_is_no_trigger_and_the_real_one_is_still_found()
    {
        $this->registry()->node(new class extends Node
        {
            public function type(): string
            {
                return 'trigger.broken';
            }

            public function ports(array $config): array
            {
                return ['out'];
            }

            public function trigger(): bool
            {
                throw new \RuntimeException('Asked what it is, it throws.');
            }

            public function run(array $config, RunContext $context): Outcome
            {
                return new Outcome('out', []);
            }
        });
        $version = $this->plexus()->import($this->file('trigger.schedule'));
        $graph = $version->graph;
        array_unshift($graph['nodes'], ['id' => 'odd', 'type' => 'trigger.broken']);

        $this->assertSame('trigger.schedule', $this->stored($version, $graph)->startsAt($this->registry()));
    }

    public function test_a_version_loaded_without_its_graph_starts_at_nothing_and_throws_nothing_on_a_host_with_strict_models()
    {
        $version = $this->plexus()->import($this->file('trigger.schedule'));
        $bare = Version::query()->select(['id', 'flow_id'])->findOrFail($version->getKey());
        Model::shouldBeStrict();

        try {
            $this->assertNull($bare->startsAt($this->registry()));
        } finally {
            Model::shouldBeStrict(false);
        }
    }

    public function test_a_stored_graph_that_holds_none_or_two_triggers_or_is_not_a_graph_starts_at_nothing()
    {
        $version = $this->plexus()->import($this->file('trigger.webhook'));
        $graph = $version->graph;
        $two = $graph;
        $two['nodes'][] = ['id' => 'other', 'type' => 'trigger.schedule'];
        $none = $graph;
        $none['nodes'] = [['id' => 'reply', 'type' => 'output', 'config' => ['text' => 'Hi']]];
        $unknown = $graph;
        foreach ($unknown['nodes'] as &$node) {
            $node['type'] = $node['id'] === 'start' ? 'trigger.gone' : $node['type'];
        }
        unset($node);

        foreach (['two' => $two, 'none' => $none, 'a type nobody registered' => $unknown, 'empty' => [], 'nodes as a string' => ['nodes' => 'start']] as $case => $stored) {
            $this->assertNull($this->stored($version, $stored)->startsAt($this->registry()), $case);
        }
    }
}
