<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\LoopSteps;
use NeuroMomentum\Plexus\Nodes\AgentNode;
use NeuroMomentum\Plexus\Nodes\ApprovalNode;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\ForEachNode;
use NeuroMomentum\Plexus\Nodes\JudgeNode;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoopStepsTest extends TestCase
{
    private const array TYPES = [
        'start' => 'trigger.manual',
        'each_item' => 'foreach',
        'inner' => 'foreach',
        'give_up' => 'fail',
        'say' => 'output',
        'fork' => 'loop',
        'guarded' => 'own_error',
        'draft' => 'agent',
        'reply' => 'agent',
        'review' => 'approval',
        'check' => 'judge',
        '7' => 'foreach',
        '8' => 'agent',
        '9' => 'judge',
    ];

    /** A loop with two steps in it and two after it. */
    private const array SAMPLE = [
        'start.out pick_news', 'pick_news.out each_item', 'each_item.each summarize', 'summarize.out translate',
        'translate.out each_item', 'each_item.done reshape', 'reshape.out say',
    ];

    private static function registry(): Registry
    {
        $registry = GraphTest::registry();
        $registry->node(new ForEachNode);
        $registry->node(new FailNode);
        $registry->node(new AgentNode($registry, fn () => null));
        $registry->node(new JudgeNode(fn () => null));
        $registry->node(new ApprovalNode);
        $registry->node(new ClosureNode('own_error', fn () => new Outcome('out'), ['out', 'error']));

        return $registry;
    }

    /**
     * A graph of these edges, its nodes in the order they are first named, each `plain` where TYPES names no type.
     *
     * @param  list<string>  $edges  each as `from.port to`
     * @param  array<string, array<string, mixed>>  $configs  by id
     * @return array{schema: int, nodes: list<array<string, mixed>>, edges: list<array<string, string>>}
     */
    private static function graph(array $edges, array $configs = []): array
    {
        $nodes = [];
        $read = [];
        foreach ($edges as $edge) {
            [$from, $port, $to] = explode(' ', str_replace('.', ' ', $edge));
            $read[] = GraphTest::edge($from, $port, $to);
            foreach ([$from, $to] as $id) {
                $type = self::TYPES[$id] ?? 'plain';
                $config = $configs[$id] ?? ($type === 'foreach' ? ['list' => 'input.rows'] : []);
                $nodes[$id] = GraphTest::node($id, $type, $config);
            }
        }

        return ['schema' => 1, 'nodes' => array_values($nodes), 'edges' => $read];
    }

    /** @return list<string> what the check says of a graph's nodes, each as `id: sentence` */
    private static function said(array $graph): array
    {
        $said = [];
        foreach (Graph::check($graph, self::registry())['nodes'] as $id => $problems) {
            foreach ($problems as $problem) {
                $said[] = "{$id}: {$problem}";
            }
        }

        return $said;
    }

    // Fails without: the steps of a loop read from its port each, itself and what follows done left out
    public function test_the_steps_of_a_loop_are_those_a_run_comes_to_by_each(): void
    {
        $graph = self::graph(self::SAMPLE);

        $this->assertSame(['each_item' => ['summarize', 'translate']], LoopSteps::of($graph));
        $this->assertSame(['summarize' => 'each_item', 'translate' => 'each_item'], LoopSteps::loopOf($graph));
        $this->assertSame([], self::said($graph));
    }

    // Fails without: ids of digits, which an array keeps as numbers, answered as texts
    public function test_ids_of_digits_are_answered_as_texts(): void
    {
        $graph = ['nodes' => [GraphTest::node('7', 'foreach'), GraphTest::node('8', 'plain')], 'edges' => [
            GraphTest::edge('7', 'each', '8'), GraphTest::edge('8', 'out', '7'),
        ]];

        $this->assertSame([7 => ['8']], LoopSteps::of($graph));
        $this->assertSame([8 => '7'], LoopSteps::loopOf($graph));
    }

    // Fails without: a step of two loops given to the first of them in the graph's order
    public function test_a_step_of_two_loops_is_of_the_first(): void
    {
        $graph = self::graph([
            'start.out each_item', 'each_item.each inner', 'inner.each write', 'write.out inner',
            'inner.done each_item',
        ]);

        $this->assertSame(['each_item' => ['inner', 'write'], 'inner' => ['write']], LoopSteps::of($graph));
        $this->assertSame('each_item', LoopSteps::loopOf($graph)['write']);
    }

    // Fails without: a way that leaves a step by the port error followed as any other
    public function test_a_step_reached_by_the_port_error_is_a_step(): void
    {
        $graph = self::graph(
            [...self::SAMPLE, 'summarize.error mend', 'mend.out each_item'],
            ['summarize' => ['on_failure' => 'error']],
        );

        $this->assertSame(['summarize', 'translate', 'mend'], LoopSteps::of($graph)['each_item']);
        $this->assertSame([], self::said($graph));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: list<string>}> a graph, and what is said of it */
    public static function faults(): array
    {
        $open = ': the port %s leads nowhere. A step of the loop each_item leads on to a step or back to each_item.';
        $output = 'say: an Output step ends the run, so it cannot stand in the loop each_item. Put it after the loop.';
        $inner = 'inner: a loop cannot stand inside the loop each_item. '
            .'Put it into a flow of its own and call that flow with a Sub-flow step.';
        $return = 'each_item: the steps of the loop do not come back to it';
        $body = ['start.out each_item', 'each_item.each write'];
        $error = ['write' => ['on_failure' => 'error']];
        // The last step of the loop leads to the step after it.
        $wrong = ['start.out each_item', 'each_item.each write', 'write.out reshape', 'each_item.done reshape'];
        $both = 'reshape: is reached both from inside the loop each_item and from outside it';

        return [
            'the port each leads nowhere, and nothing more is said' => [
                self::graph(['start.out each_item', 'each_item.done say']),
                ['each_item: the port each leads nowhere'],
            ],
            'a port of a step leads nowhere' => [
                self::graph(['start.out each_item', 'each_item.each fork', 'fork.again each_item']),
                ['fork'.sprintf($open, 'out')],
            ],
            'a port error that is the type\'s own leads nowhere' => [
                self::graph(['start.out each_item', 'each_item.each guarded', 'guarded.out each_item']),
                ['guarded'.sprintf($open, 'error')],
            ],
            'a port error that is on leads nowhere, said once' => [
                self::graph([...$body, 'write.out each_item'], $error),
                ['write: the port error is on and leads nowhere'],
            ],
            'every way in the loop ends the run' => [
                self::graph([...$body, 'write.out give_up']),
                [$return],
            ],
            'a step that ends the run as failed beside a way back' => [
                self::graph([...$body, 'write.out each_item', 'write.error give_up'], $error),
                [],
            ],
            'a loop in a loop' => [
                self::graph([
                    ...$body, 'write.out inner', 'inner.each shorten', 'shorten.out inner', 'inner.done each_item',
                ]),
                [$inner],
            ],
            'an Output in a loop' => [
                self::graph([...$body, 'write.out each_item', 'write.error say'], $error),
                [$output],
            ],
            'a step leads to the step after the loop, which has no open port to say' => [
                self::graph([
                    ...$body, 'write.out each_item', 'write.error reshape', 'each_item.done reshape',
                ], $error),
                [$both],
            ],
            'a wrong edge out of the loop, with an Output after it' => [
                self::graph([...$wrong, 'reshape.out say']),
                [$return, $both],
            ],
            'a wrong edge out of the loop, with a second loop after it' => [
                self::graph([...$wrong, 'reshape.out inner', 'inner.each shorten', 'shorten.out inner']),
                [$return, $both],
            ],
            'ids of digits' => [
                ['nodes' => [
                    GraphTest::node('1', 'trigger.manual'), GraphTest::node('7', 'foreach', ['list' => 'input.rows']),
                    GraphTest::node('8', 'foreach', ['list' => 'input.rows']),
                ], 'edges' => [
                    GraphTest::edge('1', 'out', '7'), GraphTest::edge('7', 'each', '8'),
                    GraphTest::edge('8', 'done', '7'),
                ]],
                [
                    '8: a loop cannot stand inside the loop 7. '
                        .'Put it into a flow of its own and call that flow with a Sub-flow step.',
                    '8: the port each leads nowhere',
                ],
            ],
            'five faults of one graph' => [
                self::graph([
                    'start.out pick_news', 'pick_news.out each_item', 'each_item.each summarize',
                    'summarize.out translate', 'summarize.error inner', 'translate.out say', 'each_item.done reshape',
                    'reshape.out publish',
                ], ['summarize' => ['on_failure' => 'error']]),
                [
                    $return,
                    'inner'.sprintf($open, 'done'),
                    $inner,
                    'inner: the port each leads nowhere',
                    $output,
                ],
            ],
        ];
    }

    // Fails without: the six things checked of a loop, each said where it is so and nowhere else, in one order
    #[DataProvider('faults')]
    public function test_what_makes_a_loop_that_cannot_be_played_is_said(array $graph, array $said): void
    {
        $this->assertSame($said, self::said($graph));
    }

    /** @return array<string, array{0: list<string>, 1: array, 2: list<string>}> edges, configs, and what is said */
    public static function notes(): array
    {
        $loop = ['start.out each_item', 'each_item.each draft', 'each_item.done reshape'];
        $for = fn (string $id): array => [
            'review' => ['question' => 'Send it?', 'show' => 'It.', 'feedback_for' => $id],
            'check' => ['rubric' => 'It is short.', 'feedback_for' => $id],
            '9' => ['rubric' => 'It is short.', 'feedback_for' => $id],
            '8' => ['instructions' => 'Write.', 'history' => 'none'],
            'draft' => ['instructions' => 'Write.', 'history' => 'none'],
            'reply' => ['instructions' => 'Write.', 'history' => 'none'],
        ];
        $lost = ': feedback_for names draft, a step of the loop each_item. No note passes into a loop.';

        return [
            'an approval after the loop' => [
                [...$loop, 'draft.out each_item', 'reshape.out review', 'review.no each_item'],
                $for('draft'),
                ["review{$lost}"],
            ],
            'a judge after the loop' => [
                [...$loop, 'draft.out each_item', 'reshape.out check', 'check.fail each_item'],
                $for('draft'),
                ["check{$lost}"],
            ],
            'a judge of another loop' => [
                [
                    ...$loop, 'draft.out each_item', 'reshape.out inner', 'inner.each check', 'check.pass inner',
                    'check.fail inner', 'check.exhausted inner',
                ],
                $for('draft'),
                ["check{$lost}"],
            ],
            'a judge of the same loop' => [
                [
                    ...$loop, 'draft.out check', 'check.pass each_item', 'check.fail draft',
                    'check.exhausted each_item',
                ],
                $for('draft'),
                [],
            ],
            'an agent before the loop, named from inside it' => [
                [
                    'start.out reply', 'reply.out each_item', 'each_item.each check', 'check.pass each_item',
                    'check.fail each_item', 'check.exhausted each_item',
                ],
                $for('reply'),
                [],
            ],
            'a judge after the loop, ids of digits' => [
                ['start.out 7', '7.each 8', '8.out 7', '7.done 9', '9.fail 7'],
                $for('8'),
                ['9: feedback_for names 8, a step of the loop 7. No note passes into a loop.'],
            ],
            'a judge of the same loop, ids of digits' => [
                ['start.out 7', '7.each 8', '8.out 9', '9.pass 7', '9.fail 8', '9.exhausted 7'],
                $for('8'),
                [],
            ],
            'a step of the loop that is no agent' => [
                [...$loop, 'draft.out translate', 'translate.out each_item', 'reshape.out review'],
                $for('translate'),
                ['review: feedback_for must be the id of an agent node'],
            ],
        ];
    }

    // Fails without: a note for an agent inside a loop refused where it is given outside that loop, and nowhere else
    #[DataProvider('notes')]
    public function test_a_note_that_would_pass_into_a_loop_is_refused(array $edges, array $configs, array $said): void
    {
        $this->assertSame($said, self::said(self::graph($edges, $configs)));
    }

    // Fails without: a type of the application under the same name, with no port each, passed by
    public function test_an_applications_own_type_of_that_name_is_no_loop(): void
    {
        $registry = self::registry();
        $registry->node(new ClosureNode('foreach', fn () => new Outcome('out')));

        $this->assertSame(
            ['nodes' => [], 'graph' => []],
            Graph::check(self::graph(['start.out each_item', 'each_item.out say']), $registry),
        );
    }

    /** @return array<string, array{0: mixed}> */
    public static function strange(): array
    {
        $loop = GraphTest::node('a', 'foreach');

        return [
            'no graph' => ['x'],
            'nodes that are none' => [['nodes' => [null, 3, ['id' => 4], ['id' => 'a', 'type' => ['foreach']]]]],
            'edges that are none' => [['nodes' => [$loop], 'edges' => [null, ['from' => 'a', 'port' => 'each']]]],
            'a step that is not there' => [['nodes' => [$loop], 'edges' => [GraphTest::edge('a', 'each', 'b')]]],
        ];
    }

    // Fails without: a graph written by hand read without an exception, and only the nodes it has named as steps
    #[DataProvider('strange')]
    public function test_a_graph_of_any_shape_has_no_steps_it_does_not_hold(mixed $graph): void
    {
        $this->assertSame([], LoopSteps::loopOf($graph));
    }
}
