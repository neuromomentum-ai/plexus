<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use NeuroMomentum\Plexus\Agents\AgentResult;
use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\LoopingFlow;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tests\Unit\GraphTest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

/** A run that goes over a list, item by item. */
class LoopRunTest extends TestCase
{
    use CallingFlow;
    use EndedRuns;
    use LoopingFlow;
    use RefreshDatabase;

    private const array SKIPS = ['item_fails' => 'skip'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
    }

    /** Sends the failed run on by `Go on` and plays it as its job does. */
    private function wentOn(Run $run): Run
    {
        $this->work($this->sentOn($run));

        return $run->fresh();
    }

    /** @return list<mixed> one column of the step's rows, in the order they were played */
    private function rowsOf(Run $run, string $node, string $column): array
    {
        return $run->steps()->where('node_id', $node)->get()->pluck($column)->all();
    }

    // Fails without: the loop's steps played once for each item, and what each gave collected in the list's order
    public function test_the_steps_are_played_for_each_item_in_turn(): void
    {
        $run = $this->over(12, $this->looping(['summarize' => null, 'translate' => null], after: ['publish' => null]));

        $item = ['each_item', 'summarize', 'translate'];
        $this->assertSame('done', $run->status);
        $this->assertSame(
            ['start', ...array_merge(...array_fill(0, 12, $item)), 'each_item', 'publish'],
            array_column($run->output['route'], 'node'),
        );
        $this->assertSameStored(['results' => self::titles(12), 'skipped' => 0], $this->gave($run));
    }

    // Fails without: the loop's steps, and the loop after its first visit, left out of the count
    public function test_a_long_loop_plays_under_the_limit_of_steps(): void
    {
        config(['plexus.max_steps' => 50]);

        $run = $this->over(100, $this->looping(['a' => null, 'b' => null, 'c' => null], ['at_most' => 100]));

        $this->assertSame('done', $run->status);
        $this->assertCount(100, $this->gave($run)['results']);
    }

    // Fails without: a step of a loop played when the loop took the last counted step, and the step after it refused
    #[TestWith([[], 'done', null])]
    #[TestWith([['publish' => null], 'failed', 'The run did not end within 2 steps.'])]
    public function test_the_steps_around_a_loop_count_in_the_limit(array $after, string $status, ?string $error): void
    {
        config(['plexus.max_steps' => 2]);

        $run = $this->over(3, $this->looping(['write' => null], after: $after));

        $this->assertSame([$status, $error], [$run->status, $run->error]);
        $this->assertSame(self::titles(3), $this->gave($run)['results']);
    }

    /** @return array<string, array{0: bool, 1: mixed}> whether the flow has a loop, and what a host's type keeps */
    public static function kept(): array
    {
        $place = ['at' => 9, 'of' => 9, 'results' => [], 'steps' => 'write'];
        $cases = [];
        foreach (['with no loop' => false, 'in a loop' => true] as $where => $loops) {
            $cases["an array, {$where}"] = [$loops, ['each_item' => $place, 'write' => $place, 'mine' => 'yes']];
            $cases["a text, {$where}"] = [$loops, 'mine'];
            $cases["a number, {$where}"] = [$loops, 1000];
        }

        return $cases;
    }

    // Fails without: the state of the loops kept under a key that no type of a host's writes
    #[DataProvider('kept')]
    public function test_what_a_type_of_a_host_keeps_is_its_own_through_a_wait_and_a_going_on(
        bool $loops,
        mixed $kept,
    ): void {
        $registry = $this->app->make(Registry::class);
        $registry->node(new WaitingNode);
        $registry->node(new ClosureNode('keeps', function (array $config, RunContext $context) use ($kept): Outcome {
            $context->set('loops', $kept);
            $context->set('counted', $kept);

            return new Outcome;
        }));
        $failed = false;
        $registry->node(new ClosureNode('tells', function (array $config, RunContext $context) use (&$failed): Outcome {
            [$fails, $failed] = [! $failed, true];

            return $fails ? throw new \RuntimeException('no') : new Outcome('out', [
                'loops' => $context->get('loops'),
                'counted' => $context->get('counted'),
            ]);
        }));
        $steps = ['keep' => ['keeps'], 'hold' => ['pause', [], 'yes'], 'write' => ['tells']];
        $ways = ['hold.no each_item', 'hold.none each_item', 'hold.passed each_item'];

        $run = $this->over(1, $loops ? $this->looping($steps, edges: $ways) : $this->inLine($steps));
        $this->assertNull($run->error);
        $this->takenOn($run);
        $this->assertSame('RuntimeException: no', $run->fresh()->error);
        $run = $this->wentOn($run->fresh());

        $this->assertSame('done', $run->status);
        $this->assertSameStored(
            ['loops' => $kept, 'counted' => $kept],
            $run->steps()->where('node_id', 'write')->get()->last()->output,
        );
    }

    /** The steps one after another, with no loop, each as looping() takes it with its type. */
    private function inLine(array $steps): Version
    {
        $nodes = [GraphTest::node('start', 'trigger.manual')];
        $edges = [];
        $way = ['start', 'out'];
        foreach ($steps as $id => $step) {
            $nodes[] = GraphTest::node($id, $step[0]);
            $edges[] = GraphTest::edge(...[...$way, $id]);
            $way = [$id, $step[2] ?? 'out'];
        }
        $graph = ['schema' => 1, 'nodes' => $nodes, 'edges' => $edges];

        return Version::draft(
            Flow::create(['slug' => 'in-line', 'name' => 'In line']),
            Graph::fromArray($graph, $this->app->make(Registry::class)),
        );
    }

    // Fails without: the loop's place in the state a failed run keeps
    public function test_a_run_that_failed_in_an_item_goes_on_in_that_item(): void
    {
        $run = $this->over(12, $this->looping(['write' => self::failsAt(7, 1), 'send' => null]));

        $this->assertSame('failed', $run->status);
        $halt = Halt::sole();
        $place = $halt->context['data'][Loops::KEY]['places']['each_item'];
        $this->assertSame(['write', 7, self::titles(6)], [$halt->node_id, $place['at'], $place['results']]);

        $run = $this->wentOn($run);

        $this->assertSame('done', $run->status);
        $this->assertSame(self::titles(12), $this->gave($run)['results']);
        // The six items before it are not played again.
        $this->assertCount(13, $this->rowsOf($run, 'write', 'id'));
    }

    // Fails without: a failure of a step with no way of its own to go, taken as the end of its item alone
    public function test_a_loop_that_skips_goes_on_with_the_next_item(): void
    {
        $version = $this->looping(['write' => self::failsAt(7), 'send' => null], self::SKIPS);

        $run = $this->over(12, $version, deadline: microtime(true) + 60);

        $this->assertSame(['done', 1], [$run->status, $run->failed_steps]);
        $this->assertSameStored(['results' => self::titles(12, 7), 'skipped' => 1], $this->gave($run));
        $this->assertSame([7 => 'error'], array_filter(
            array_combine(range(1, 12), $this->rowsOf($run, 'write', 'port')),
            fn (string $port) => $port !== 'out',
        ));
    }

    // Fails without: a failure in the run's last second left out of the skipping
    public function test_an_item_cut_by_the_end_of_the_runs_time_is_played_when_the_run_goes_on(): void
    {
        $fails = self::failsAt(2, 1);
        $run = $this->over(3, $this->looping(['write' => function (array $config, RunContext $context) use ($fails) {
            if ($context->get('nodes.each_item.number') === 2) {
                // As after a call that took the whole seconds the run had left.
                $context->deadline = microtime(true) + 0.5;
            }

            return $fails($config, $context);
        }], self::SKIPS));

        $this->assertSame(['failed', 'write'], [$run->status, Halt::sole()->node_id]);
        $this->assertSameStored(['results' => self::titles(3), 'skipped' => 0], $this->gave($this->wentOn($run)));
    }

    /** @return array<string, array{0: string|null, 1: array<string, string>}> the type of the step, and its config */
    public static function ownWays(): array
    {
        return [
            'the port of its failure' => [null, ['on_failure' => 'error']],
            'a port error of its type' => ['guarded', []],
        ];
    }

    // Fails without: a wired port error taken before the skip
    #[DataProvider('ownWays')]
    public function test_a_step_with_a_way_of_its_own_to_go_is_not_skipped(?string $type, array $config): void
    {
        $fails = self::failsAt(2);
        $this->app->make(Registry::class)->node(new ClosureNode('guarded', $fails, ['out', 'error']));

        $run = $this->over(3, $this->looping(
            ['fetch' => [$type ?? $fails, $config], 'write' => null],
            self::SKIPS,
            edges: ['fetch.error write'],
        ));

        $this->assertSameStored(['results' => self::titles(3), 'skipped' => 0], $this->gave($run));
    }

    // Fails without: the tries made before an item is skipped, and left out of the count as the step itself is
    public function test_a_step_is_tried_again_before_its_item_is_skipped(): void
    {
        config(['plexus.max_steps' => 2]);
        $version = $this->looping(['send' => [null, ['try_again' => 2]]], self::SKIPS);
        $this->sendCanTryAgain(self::failsAt(2));

        $run = $this->over(3, $version);

        $this->assertSame(['done', 1], [$run->status, $run->failed_steps]);
        $this->assertSame(['out', null, null, 'error', 'out'], $this->rowsOf($run, 'send', 'port'));
        $this->assertSame(1, $this->gave($run)['skipped']);
    }

    /** @return array<string, array{0: int, 1: bool}> the limit that is reached, and whether the state is a wait's */
    public static function states(): array
    {
        return ['a failure' => [4, false], 'a wait' => [3, true]];
    }

    // Fails without: a state that holds no count of steps counted by the number of its step
    #[DataProvider('states')]
    public function test_a_state_with_no_count_is_counted_by_its_steps_number(int $max, bool $waits): void
    {
        $failed = false;
        $failsOnce = function () use (&$failed): Outcome {
            [$failsNow, $failed] = [! $failed, true];

            return $failsNow ? throw new \RuntimeException('no') : new Outcome;
        };
        $run = $waits ? $this->aWaitingRun() : $this->play($this->flow(['a' => null, 'b' => $failsOnce, 'c' => null]));
        $state = $waits ? $this->waitOf($run) : Halt::sole();
        $context = $state->context;
        unset($context['data'][Loops::KEY]);
        $state->update(['context' => $context]);
        config(['plexus.max_steps' => $max]);

        $waits ? $this->takenOn($run) : $this->wentOn($run);

        $this->assertSame("The run did not end within {$max} steps.", $run->fresh()->error);
    }

    // Fails without: the count of steps that the state of the skipped step held, from which the run counts on
    public function test_a_run_ended_after_a_skip_goes_on_from_the_skipped_step(): void
    {
        $version = $this->looping(
            ['write' => self::failsAt(2, 1), 'translate' => null, 'send' => null],
            self::SKIPS + ['at_most' => 30],
            ['give_up' => ['fail']],
        );
        $run = $this->over(30, $version);
        $this->assertSame(['ended', 1], [$run->failure, $this->gave($run)['skipped']]);

        $run = $this->wentOn($run);

        $this->assertSame('ended', $run->failure);
        $this->assertSameStored(['results' => self::titles(30), 'skipped' => 0], $this->gave($run));
    }

    // Fails without: what the loop's steps gave for an item gone when the next one starts
    public function test_an_item_that_goes_round_the_step_that_gives_gives_nothing(): void
    {
        $case = ['port' => 'pass_by', 'path' => 'nodes.each_item.number', 'in' => [2, 5]];

        $run = $this->over(12, $this->looping(
            ['pick' => ['condition', ['cases' => [$case]], 'else'], 'write' => null],
            edges: ['pick.pass_by each_item'],
        ));

        $this->assertSameStored(['results' => self::titles(12, 2, 5), 'skipped' => 0], $this->gave($run));
    }

    // Fails without: the state each step of the loop keeps for itself gone when the next item starts
    public function test_the_steps_of_a_loop_remember_nothing_of_the_item_before(): void
    {
        $remembers = function (array $config, RunContext $context): Outcome {
            $found = [];
            foreach (['feedback', 'asked', 'loaded'] as $key) {
                $found[] = $context->get("{$key}.write");
                $context->set("{$key}.write", ['of the item before']);
            }

            return new Outcome('out', ['text' => $found]);
        };

        $run = $this->over(2, $this->looping(['write' => $remembers]));

        $this->assertSame([[null, null, null], [null, null, null]], $this->gave($run)['results']);
    }

    // Fails without: the visits a judge counted gone when the next item starts
    public function test_a_judge_counts_its_visits_from_one_in_each_item(): void
    {
        $usage = new Usage('anthropic', 'm1', 1, 1);
        $says = function (string $verdict) use ($usage): AgentResult {
            return new AgentResult('', ['verdict' => $verdict, 'reason' => 'So.'], [], 'stop', $usage);
        };
        $this->fake($says('fail'), $says('pass'), $says('fail'), $says('pass'));

        $run = $this->over(2, $this->looping(
            ['write' => null, 'check' => ['judge', ['rubric' => 'It is short.', 'retries' => 1], 'pass']],
            ['gives' => 'nodes.write.text'],
            edges: ['check.fail write', 'check.exhausted each_item'],
        ));

        $this->assertSame(['fail', 'pass', 'fail', 'pass'], $this->rowsOf($run, 'check', 'port'));
    }

    // Fails without: a run that waits in an item gone on in it, and the noes and the rounds gone at the next item
    public function test_an_approval_in_a_loop_is_asked_anew_in_each_item(): void
    {
        $case = ['port' => 'ask', 'path' => 'nodes.each_item.number', 'in' => [3, 4, 5]];
        $review = ['question' => 'Publish this?', 'show' => '{{ nodes.each_item.item.title }}', 'rounds' => 1];
        $run = $this->over(12, $this->looping(
            [
                'pick' => ['condition', ['cases' => [$case]], 'ask'],
                'review' => ['approval', $review, 'yes'],
                'write' => null,
            ],
            edges: ['pick.else write', 'review.no pick', 'review.none write', 'review.exhausted write'],
        ));

        foreach (['no', 'yes', 'no', 'yes', 'yes'] as $answer) {
            $this->takenOn($run, $answer);
        }

        $this->assertSame(['no', 'yes', 'no', 'yes', 'yes'], $this->rowsOf($run, 'review', 'port'));
        $this->assertSame([1, 2, 1, 2, 1], Wait::query()->orderBy('id')->pluck('round')->all());
        $this->assertSame('done', $run->fresh()->status);
        $this->assertSame(self::titles(12), $this->gave($run)['results']);
    }

    // Fails without: a failure of a step that takes a wait's answer skipped as any other
    public function test_a_step_that_failed_as_it_took_an_answer_is_skipped(): void
    {
        $this->refusesItsAnswer();
        $run = $this->over(2, $this->looping(
            ['hold' => ['pause', [], 'yes']],
            self::SKIPS,
            edges: ['hold.no each_item', 'hold.none each_item', 'hold.passed each_item'],
        ));

        $this->takenOn($run);
        $this->takenOn($run);

        $this->assertSameStored(['results' => [], 'skipped' => 2], $this->gave($run));
    }

    // Fails without: a loop that has ended begun anew when a cycle outside it leads to it again
    public function test_a_loop_entered_again_gives_the_results_of_its_last_pass(): void
    {
        $run = $this->over(2, $this->twice(fn (array $at) => new Outcome('out', ['text' => $at])));

        $this->assertSame([[1, 1], [1, 2]], $this->gave($run)['results']);
    }

    /** A loop entered twice, its step doing $does with the passes ended and the item's number, and $after behind it. */
    private function twice(Closure $does, array $loop = [], array $after = []): Version
    {
        $this->app->make(Registry::class)->node(new ClosureNode('gate', function (array $config, RunContext $context) {
            $passes = $context->get('nodes.gate.pass', 0) + 1;

            return new Outcome($passes === 1 ? 'again' : 'out', ['pass' => $passes]);
        }, ['again', 'out'], ['again']));

        return $this->looping(
            ['write' => fn (array $config, RunContext $context) => $does(
                [$context->get('nodes.gate.pass', 0), $context->get('nodes.each_item.number')],
                $context,
            )],
            $loop,
            ['gate' => ['gate']] + $after,
            ['gate.again each_item'],
        );
    }

    // Fails without: the place of an earlier skip given back as it was, in this pass of the loop and in the one before
    public function test_a_run_goes_back_to_each_skipped_item_with_the_loop_as_it_was(): void
    {
        $skipped = [];
        $run = $this->over(4, $this->twice(function (array $at, RunContext $context) use (&$skipped): Outcome {
            if ($at[1] > 1 && $at[1] < 4 && ! isset($skipped[json_encode($at)])) {
                $skipped[json_encode($at)] = $context->get(Loops::KEY.'.places.each_item');
                throw new \RuntimeException('no');
            }

            return new Outcome('out', ['text' => $at]);
        }, self::SKIPS, ['give_up' => ['fail']]));

        $this->assertCount(4, $skipped);
        foreach (array_reverse($skipped) as $place) {
            $kept = Halt::latestOf($run)->context['data'][Loops::KEY]['places']['each_item'];
            $this->assertSameStored($place, $kept);
            $run = $this->wentOn($run);
        }
    }

    // Fails without: the results a loop had at each skipped item held once
    public function test_what_is_kept_of_the_skipped_items_grows_with_the_items_alone(): void
    {
        $skipsTheEven = function (array $config, RunContext $context): Outcome {
            return $context->get('nodes.each_item.number') % 2 === 0
                ? throw new \RuntimeException('no')
                : new Outcome('out', ['text' => str_repeat('a', 1000)]);
        };
        $loop = self::SKIPS + ['at_most' => 100];
        $version = $this->looping(['write' => $skipsTheEven], $loop, ['give_up' => ['fail']]);
        $kept = function (int $items) use ($version): int {
            $run = $this->over($items, $version);

            return strlen(json_encode(Halt::latestOf($run)->context['handled']));
        };

        $this->assertLessThan(3 * $kept(20), $kept(40));
    }

    // Fails without: an item forgetting what its own loop's steps gave, and no other step's
    public function test_a_loop_goes_over_what_the_loop_before_it_gave(): void
    {
        $second = ['list' => 'nodes.each_item.results', 'gives' => 'nodes.shout.text'];
        $shouts = fn (array $config, RunContext $context) => new Outcome('out', [
            'text' => $context->get('nodes.each_title.item').'!',
        ]);

        $run = $this->over(3, $this->looping(
            ['write' => null],
            after: ['each_title' => ['foreach', $second, 'each'], 'shout' => $shouts],
            edges: ['shout.out each_title'],
        ));

        $this->assertSame('done', $run->status);
        $this->assertSameStored(
            ['results' => ['Story 1!', 'Story 2!', 'Story 3!'], 'skipped' => 0],
            $run->steps()->where('node_id', 'each_title')->get()->last()->output,
        );
    }

    // Fails without: a loop played in the run of a case, and what it gave handed to the case's checks
    public function test_a_case_is_played_through_a_loop(): void
    {
        $version = $this->tellingAll(['write' => self::failsAt(2)], self::SKIPS);
        $case = [
            'id' => 'three',
            'group' => 'telling',
            'turns' => [['text' => 'Go.', 'stories' => self::stories(3)]],
            'checks' => [['use' => 'contains_any', 'phrases' => ['Story 3']]],
            'good' => [['text' => 'Story 3']],
            'bad' => [['text' => 'Nothing.']],
        ];
        $groups = ['telling' => ['kind' => 'quality']];
        $this->app->make(Plexus::class)->cases('looping', ['runs' => 1, 'groups' => $groups, 'cases' => [$case]]);

        $result = $this->app->make(Evaluator::class)->play($version, 1)->results()->sole();

        $this->assertSame(['pass', '["Story 1","Story 3"]'], [$result->result, $result->output['text']]);
    }

    // Fails without: a loop played in a run that another run's step called
    public function test_a_called_flow_plays_its_loop(): void
    {
        $version = $this->tellingAll(['write' => null]);
        $version->update(['state' => 'passed', 'passed_at' => now()]);
        $version->activate();
        $this->thanks(['stories' => ['path' => 'input.stories']], 'looping');

        $run = $this->thank(['stories' => self::stories(3)]);

        $this->assertSame(['done', '["Story 1","Story 2","Story 3"]'], [$run->status, $run->output['text']]);
    }

    /** The loop, and after it an output of all its results. */
    private function tellingAll(array $steps, array $loop = []): Version
    {
        return $this->looping($steps, $loop, ['told' => ['output', ['text' => '{{ nodes.each_item.results }}']]]);
    }

    // Fails without: a call no price is known of ending the run under a budget, though the loop skips
    public function test_an_unpriced_call_is_not_skipped_under_a_budget(): void
    {
        $spends = fn () => throw new AgentFailed('no', new Usage('anthropic', 'unpriced', 1));

        $run = $this->over(2, $this->looping(['write' => $spends], self::SKIPS), budgeted: true);

        $this->assertSame(['failed', 1], [$run->status, count($this->rowsOf($run, 'write', 'id'))]);
    }

    // Fails without: a step that ends the run as failed left out of the skipping
    public function test_a_step_that_ends_the_run_is_not_skipped_when_it_fails(): void
    {
        $this->app->make(Registry::class)->node(new class extends FailNode
        {
            public function run(array $config, RunContext $context): Outcome
            {
                throw new \RuntimeException('no message');
            }
        });

        $run = $this->over(2, $this->looping(
            ['write' => [self::failsAt(1), ['on_failure' => 'error'], 'error'], 'give_up' => ['fail', [], null]],
            self::SKIPS,
            edges: ['write.out each_item'],
        ));

        $this->assertSame('RuntimeException: no message', $run->error);
    }
}
