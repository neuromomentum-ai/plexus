<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Versions\Pins;
use NeuroMomentum\Plexus\Versions\Reach;
use NeuroMomentum\Plexus\Versions\Reached;

/** What a version does through the versions it calls. */
class ReachTest extends TestCase
{
    use CallingFlow;
    use ReadsStoredJson;
    use RefreshDatabase;

    private const APPROVAL = ['id' => 'review', 'type' => 'approval', 'config' => ['question' => 'Send it?', 'show' => 'Dear Ann.', 'limit' => '1 day']];

    private const DELAY = ['id' => 'later', 'type' => 'delay', 'config' => ['for' => '2 hours']];

    // Fails without: Reach::of() answering from the raw graph where it names no flow, and the gate asking Reach only of one that names a flow
    public function test_a_version_that_calls_none_reaches_nothing_and_reads_nothing(): void
    {
        $version = $this->calling('alone', [], [self::DELAY]);
        $this->app->forgetScopedInstances();

        $asked = $this->statementsOf(fn () => $this->assertEquals(new Reached(false, false, [], []), $this->reach()->of($version)));

        $this->assertSame([], $asked);
        // The gate of a version neither passed nor active never asks Reach: one statement, the id of the active version.
        $draft = Version::draft(Flow::create(['slug' => 'drafted', 'name' => 'Drafted']), $version->graph($this->app->make(Registry::class)));
        $this->app->bind(Reach::class, fn () => $this->fail('Reach was asked.'));
        $this->assertCount(1, $this->statementsOf(fn () => $this->assertNull($draft->whyNotActivatableAsStored())));
    }

    // Fails without: Reach::of() following what a called version calls, and naming the flow called directly
    public function test_a_model_two_calls_deep_is_reached(): void
    {
        $this->calling('writer', [], [
            ['id' => 'draft', 'type' => 'agent', 'config' => ['instructions' => 'Write.', 'prompt' => 'Go.', 'model' => 'claude-sonnet-4-6']],
            ['id' => 'sign', 'type' => 'agent', 'config' => ['instructions' => 'Sign.', 'prompt' => 'Go.']],
        ]);
        $this->calling('note', ['writer']);

        $reached = $this->reach()->of($this->calling('thanks', ['note']));

        $this->assertTrue($reached->callsModel);
        $this->assertSame([
            ['node' => 'draft', 'flow' => 'writer', 'model' => 'claude-sonnet-4-6'],
            ['node' => 'sign', 'flow' => 'writer', 'model' => null],
        ], $reached->models);
        $this->assertSame(['slug' => 'note', 'name' => 'Note', 'number' => 1], $reached->model);
        $this->assertFalse($reached->waits);
    }

    // Fails without: Reached::$wait naming the flow called directly, `own` where that version itself holds the node
    public function test_a_wait_is_reached_and_says_whether_the_called_version_holds_it(): void
    {
        $holds = $this->calling('note', [], [self::DELAY]);
        $calls = $this->calling('letter', ['note']);

        $this->assertSame(['slug' => 'note', 'number' => 1, 'own' => true], $this->reach()->of($calls)->wait);
        $this->assertSame(['slug' => 'letter', 'number' => 1, 'own' => false], $this->reach()->of($this->calling('thanks', ['letter']))->wait);
        // Of the whole, the version itself stands where the flow called directly does.
        $this->assertSame(['slug' => 'note', 'number' => 1, 'own' => true], $this->reach()->whole($holds, 'note', 'Note')->wait);
        $this->assertSame(['slug' => 'letter', 'number' => 1, 'own' => false], $this->reach()->whole($calls, 'letter', 'Letter')->wait);
    }

    // Fails without: the approvals alone among the nodes that wait, each version walked once though two flows call it
    public function test_the_approvals_of_called_versions_are_listed_with_their_flows(): void
    {
        $this->calling('review', [], [self::APPROVAL, self::DELAY]);
        $this->calling('left', ['review'], [['id' => 'sign'] + self::APPROVAL]);
        $this->calling('right', ['review']);

        $reached = $this->reach()->of($this->calling('thanks', ['right', 'left'], [['id' => 'own'] + self::APPROVAL]));

        $this->assertSame([['node' => 'sign', 'flow' => 'left'], ['node' => 'review', 'flow' => 'review']], $reached->approvals);
        $this->assertTrue($reached->waits);
    }

    // Fails without: the walk ending at PlexusConfig::CHAIN_DEEPEST levels
    public function test_it_follows_no_more_levels_than_a_chain_may_be_deep(): void
    {
        $deepest = PlexusConfig::CHAIN_DEEPEST;
        $hash = fn (int $level) => hash('sha256', "level-{$level}");
        $lines = [];
        foreach (range(0, $deepest + 1) as $level) {
            $next = 'level-'.($level + 1);
            $flow = Flow::create(['slug' => "level-{$level}", 'name' => "Level {$level}"]);
            $lines[$level] = Version::forceCreate([
                'flow_id' => $flow->getKey(),
                'number' => 1,
                'state' => 'draft',
                'hash' => $hash($level),
                'graph' => [
                    'schema' => 1,
                    'nodes' => [['id' => 'start', 'type' => 'trigger.manual'], self::APPROVAL, ['id' => 'call', 'type' => 'subflow', 'config' => ['flow' => $next]]],
                    'edges' => [['from' => 'start', 'port' => 'out', 'to' => 'review'], ['from' => 'review', 'port' => 'yes', 'to' => 'call']],
                ],
                'layout' => [],
                'knowledge' => [],
                'host' => ["flow:{$next}" => $hash($level + 1)],
            ]);
        }

        $flows = array_column($this->reach()->of($lines[0])->approvals, 'flow');

        $this->assertSame(array_map(fn (int $level) => "level-{$level}", range(1, $deepest)), $flows);
    }

    // Fails without: Reached::$unread naming the version that cannot be read, however deep, and what it calls not followed
    public function test_a_called_version_that_cannot_be_read_is_named(): void
    {
        $this->app->make(Registry::class)->node($this->throwing('fades', false));
        $this->calling('writer', [], [self::DELAY]);
        $this->calling('fading', ['writer'], [['id' => 'fade', 'type' => 'fades']]);
        $this->calling('note', ['fading']);
        $caller = $this->calling('thanks', ['note']);
        $both = $this->calling('letter', ['fading', 'writer']);
        $this->app->make(Registry::class)->node($this->throwing('fades', true));
        // Read afresh, as the next request does.
        $this->app->forgetScopedInstances();

        $this->assertEquals(new Reached(false, false, [], [], unread: ['slug' => 'fading', 'name' => 'Fading', 'number' => 1]), $this->reach()->of($caller));
        // Reached by another way too, what it calls counts by that way.
        $this->assertSame(['slug' => 'writer', 'number' => 1, 'own' => true], $this->reach()->of($both)->wait);
    }

    // Fails without: Reach remembering what a version holds, Pins the versions, and a chat draft asking Reach whether the called version can be read
    public function test_a_version_is_read_once_a_request(): void
    {
        $asked = 0;
        $counts = new class('counts', fn () => null, $asked) extends ClosureNode
        {
            public function __construct(string $name, \Closure $run, private int &$asked)
            {
                parent::__construct($name, $run);
            }

            public function uses(array $config): array
            {
                $this->asked++;

                return [];
            }
        };
        $this->app->make(Registry::class)->node($counts);
        $this->calling('note', [], [['id' => 'count', 'type' => 'counts']]);
        $callers = [$this->calling('thanks', ['note']), $this->calling('letter', ['note'])];
        $this->app->forgetScopedInstances();
        $asked = 0;

        $first = $this->statementsOf(fn () => $this->reach()->of($callers[0]));
        $again = $this->statementsOf(fn () => array_map(fn (Version $caller) => $this->reach()->of($caller), $callers));

        $this->assertSame([2, 0, 1], [count($first), count($again), $asked]);
        $this->app->forgetScopedInstances();
        $this->assertSame([], $this->app->make(Pins::class)->problems([['id' => 'call', 'type' => 'subflow', 'config' => ['flow' => 'note']]], null, true));
        $this->assertSame(2, $asked);
    }

    private function reach(): Reach
    {
        return $this->app->make(Reach::class);
    }

    /**
     * A version of the flow $slug, active: `start`, then a node for each flow it calls, then $nodes, one after another.
     *
     * @param  list<string>  $calls  slugs
     * @param  list<array<string, mixed>>  $nodes
     */
    private function calling(string $slug, array $calls, array $nodes = []): Version
    {
        $line = [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ...array_map(fn (string $called) => ['id' => "call-{$called}", 'type' => 'subflow', 'config' => ['flow' => $called]], $calls),
            ...$nodes,
        ];
        $edges = [];
        foreach (array_slice($line, 1) as $before => $node) {
            $edges[] = ['from' => $line[$before]['id'], 'port' => $line[$before]['type'] === 'approval' ? 'yes' : 'out', 'to' => $node['id']];
        }

        return $this->activated($slug, $line, $edges);
    }
}
