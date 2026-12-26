<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Agents\Caller;
use NeuroMomentum\Plexus\Agents\FakeCaller;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\Support\ReadsStoredJson;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Triggers\Firings;

/** A start is refused while an evaluation plays a run or a check is called, and is not while neither happens. */
class EvaluationStartsNothingTest extends TestCase
{
    use ClosureFlow;
    use ListeningFlow;
    use ReadsStoredJson;
    use RefreshDatabase;

    private const REFUSAL = 'An evaluation starts no run: this call was made while an evaluation played a run or a check was called.';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    private function evaluated(Flow $flow): Run
    {
        return $this->app->make(Interpreter::class)->run($flow->activeVersion, ['text' => 'Hi'], null, StartedBy::EVALUATION);
    }

    private function assertRefusedForEvaluation(Run $run): void
    {
        $this->assertFalse($run->exists);
        $this->assertSame(RunStatus::REFUSED, $run->status);
        $this->assertSame(RunFailure::EVALUATING, $run->failure);
        $this->assertSame(['text' => self::REFUSAL], $run->output);
    }

    // Fails without: Plexus::run() refusing a start while an evaluation plays a run
    public function test_a_tool_that_runs_a_flow_inside_an_evaluation_gets_a_refused_run_and_nothing_is_stored()
    {
        $this->flowThat('second');
        $answered = null;
        $first = $this->flowThat('first', function () use (&$answered) {
            $answered = $this->plexus()->run('second', ['text' => 'Hi'], caller: 'a', tag: 't');
        });
        Event::fake([RunEnded::class]);

        $this->evaluated($first);

        $this->assertRefusedForEvaluation($answered);
        $this->assertSame('a', $answered->caller);
        $this->assertSame('t', $answered->tag);
        $this->assertSame(['text' => 'Hi'], $answered->input);
        $this->assertSame(1, Run::query()->count());
        Event::assertDispatchedTimes(RunEnded::class, 0);
    }

    // Fails without: Plexus::queue() refusing a start while an evaluation plays a run
    public function test_a_tool_that_queues_a_flow_inside_an_evaluation_gets_a_refused_run_and_nothing_is_stored()
    {
        $this->flowThat('second');
        $answered = null;
        $first = $this->flowThat('first', function () use (&$answered) {
            $answered = $this->plexus()->queue('second', ['text' => 'Hi'], 'a', 't', 'the-key');
        });
        Event::fake([RunEnded::class]);

        $this->evaluated($first);

        $this->assertRefusedForEvaluation($answered);
        $this->assertSame(1, Run::query()->count());
        Queue::assertNotPushed(RunQueued::class);
        Event::assertDispatchedTimes(RunEnded::class, 0);
    }

    // Fails without: received() asking, after its two checks, whether an evaluation plays a run
    public function test_a_mail_handed_over_during_an_evaluation_starts_nothing()
    {
        $this->listeningToMail();
        $this->listeningToMail(mode: 'trial', slug: 'watching');
        $answered = $refused = null;
        $first = $this->flowThat('first', function () use (&$answered, &$refused) {
            $answered = $this->handOver();
            foreach ([fn () => $this->handOver(mailbox: 'sales'), fn () => $this->handOver('')] as $faulty) {
                try {
                    $faulty();
                } catch (\InvalidArgumentException $error) {
                    $refused[] = $error->getMessage();
                }
            }
        });

        $this->evaluated($first);

        $this->assertSame([[], ['No mailbox sales is registered.', 'A mail needs a key.']], [$answered, $refused]);
        $this->assertSame([1, 0], [Run::query()->count(), Firing::query()->count()]);
        Queue::assertNotPushed(RunQueued::class);
    }

    // Fails without: queue() refusing inside an evaluation before it looks for the run that holds the key
    public function test_a_held_key_is_refused_too_inside_an_evaluation_and_its_run_stays_as_it_was()
    {
        $this->flowThat('second');
        $holder = $this->plexus()->queue('second', ['text' => 'First'], key: 'the-key')->fresh();
        $answered = null;
        $first = $this->flowThat('first', function () use (&$answered) {
            $answered = $this->plexus()->queue('second', ['text' => 'Hi'], key: 'the-key');
        });

        $this->evaluated($first);

        $this->assertRefusedForEvaluation($answered);
        $this->assertSame($holder->getAttributes(), $holder->fresh()->getAttributes());
        $this->assertSame(2, Run::query()->count(), 'The holder and the evaluation\'s own run are all there is.');
        Queue::assertPushed(RunQueued::class, 1);
    }

    // Fails without: the refusal asked before the fences, which would answer `limit` and write an entry on the thread
    public function test_the_refusal_is_given_before_the_fences_and_writes_nothing_on_a_thread()
    {
        $limit = ['limits' => [['name' => 'each', 'by' => 'caller', 'max' => 1, 'per_hours' => 1]]];
        $this->flowThat('second', null, $limit);
        $thread = $this->plexus()->thread('second', 'a');
        $this->plexus()->run('second', ['text' => 'Hi'], $thread, caller: 'a');
        $answered = null;
        $first = $this->flowThat('first', function () use (&$answered, $thread) {
            $answered = $this->plexus()->run('second', ['text' => 'Hi'], $thread, caller: 'a');
        });

        $this->evaluated($first);

        $this->assertRefusedForEvaluation($answered);
        $this->assertSame(0, ThreadEntry::query()->where('thread_id', $thread->getKey())->count());
        $this->assertSame(2, Run::query()->count());
    }

    // Fails without: Plexus::run() and queue() refusing while the Evaluator plays a case, as the interpreter alone does
    public function test_a_case_played_by_the_evaluator_gets_refused_runs_from_a_tool_that_starts_flows()
    {
        $this->flowThat('second');
        $answered = [];
        $inside = [];
        $this->app->make(Registry::class)->node(new ClosureNode('test.starts', function () use (&$answered, &$inside) {
            $inside[] = $this->plexus()->evaluating();
            $answered = [
                $this->plexus()->run('second', ['text' => 'Hi']),
                $this->plexus()->queue('second', ['text' => 'Hi']),
            ];

            return new Outcome('out', []);
        }));
        $this->plexus()->import([
            'plexus' => 1,
            'flow' => ['slug' => 'evaluated', 'name' => 'Evaluated'],
            'version' => ['graph' => ['schema' => 1, 'nodes' => [
                ['id' => 'start', 'type' => 'trigger.chat'],
                ['id' => 'starts', 'type' => 'test.starts'],
                ['id' => 'said', 'type' => 'output', 'config' => ['text' => 'Noted.']],
            ], 'edges' => [
                ['from' => 'start', 'port' => 'out', 'to' => 'starts'],
                ['from' => 'starts', 'port' => 'out', 'to' => 'said'],
            ]]],
        ]);
        $version = Flow::bySlug('evaluated')->versions()->sole();
        $this->plexus()->cases('evaluated', [
            'runs' => 1,
            'groups' => ['noting' => ['kind' => 'quality']],
            'cases' => [[
                'id' => 'noting-1', 'group' => 'noting', 'turns' => ['Hello.'],
                'checks' => [['use' => 'ends_at', 'node' => 'said']],
                'good' => [['text' => 'Noted.', 'fixed' => true, 'ended_at' => 'said']],
                'bad' => [['text' => 'Noted.', 'fixed' => true, 'ended_at' => 'starts']],
            ]],
        ]);
        $this->app->instance(Caller::class, new FakeCaller);

        $this->app->make(Evaluator::class)->play($version, 1);

        $this->assertSame([true], $inside);
        $this->assertCount(2, $answered);
        foreach ($answered as $run) {
            $this->assertRefusedForEvaluation($run);
        }
        $this->assertSame(0, Run::query()->where('flow_id', Flow::bySlug('second')->getKey())->count());
        Queue::assertNotPushed(RunQueued::class);
        $this->assertFalse($this->plexus()->evaluating());
    }

    // Fails without: an unknown flow, a flow with no active version and an invalid key thrown inside an evaluation
    public function test_a_call_that_is_wrong_is_still_an_exception_inside_an_evaluation()
    {
        Flow::create(['slug' => 'bare', 'name' => 'Bare']);
        $thrown = [];
        $first = $this->flowThat('first', function () use (&$thrown) {
            foreach ([
                fn () => $this->plexus()->run('nowhere', []),
                fn () => $this->plexus()->queue('nowhere', []),
                fn () => $this->plexus()->queue('first', [], key: str_repeat('k', 192)),
                fn () => $this->plexus()->run('bare', []),
                fn () => $this->plexus()->queue('bare', []),
            ] as $call) {
                try {
                    $call();
                } catch (\Throwable $error) {
                    $thrown[] = $error::class;
                }
            }
        });

        $this->evaluated($first);

        $this->assertSame([
            UnknownFlow::class,
            UnknownFlow::class,
            \InvalidArgumentException::class,
            NoActiveVersion::class,
            NoActiveVersion::class,
        ], $thrown);
        $this->assertSame(1, Run::query()->count());
    }

    // Fails without: evaluating() reading what the process is playing, and not the flow or the call
    public function test_evaluating_is_true_only_while_an_evaluations_run_is_played()
    {
        $inside = [];
        $first = $this->flowThat('first', function () use (&$inside) {
            $inside[] = $this->plexus()->evaluating();
        });
        $this->assertFalse($this->plexus()->evaluating());

        $this->evaluated($first);
        $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame([true, false], $inside);
        $this->assertFalse($this->plexus()->evaluating());
    }

    // Fails without: evaluating() answering false for a run played by hand, which refuses every start inside it
    public function test_the_same_tool_in_a_run_by_hand_starts_its_run_as_before()
    {
        $this->flowThat('second');
        $this->flowThat('first', fn () => $this->plexus()->run('second', ['text' => 'Hi']));

        $this->plexus()->run('first', ['text' => 'Hi']);

        $this->assertSame('done', Run::query()->whereKey(Run::query()->where('flow_id', Flow::bySlug('second')->getKey())->value('id'))->value('status'));
    }

    // Fails without: the check's closure called inside Playing::checking() in CaseSet::judged(), for a case played
    public function test_a_check_of_an_evaluation_gets_refused_runs_and_nothing_is_stored()
    {
        $this->flowThat('second');
        $first = $this->flowThat('first', trigger: 'trigger.chat');
        $inside = [];
        $answered = [];
        $this->plexus()->check('asks', function (array $output) use (&$inside, &$answered) {
            // The set's own examples are asked about too, as it is saved and read.
            if ($output['text'] === 'Done.') {
                $inside[] = $this->plexus()->evaluating();
                $answered[] = $this->plexus()->run('second', ['text' => 'Hi']);
                $answered[] = $this->plexus()->queue('second', ['text' => 'Hi']);
            }

            return null;
        });
        $this->plexus()->cases('first', $this->casesAsking('asks'));
        $this->app->instance(Caller::class, new FakeCaller);

        $this->app->make(Evaluator::class)->play($first->activeVersion, 1);

        $this->assertSame([true], $inside);
        $this->assertCount(2, $answered);
        foreach ($answered as $run) {
            $this->assertRefusedForEvaluation($run);
        }
        $this->assertSame(0, Run::query()->where('flow_id', Flow::bySlug('second')->getKey())->count());
        Queue::assertNotPushed(RunQueued::class);
        $this->assertFalse($this->plexus()->evaluating());
    }

    // Fails without: the check's closure called inside Playing::checking() in CaseSet::judged(), where no run is played
    public function test_a_check_called_as_a_case_set_is_read_starts_nothing()
    {
        $this->flowThat('second');
        $first = $this->flowThat('first', trigger: 'trigger.chat');
        $inside = [];
        $answered = [];
        $this->plexus()->check('asks', function () use (&$inside, &$answered) {
            $inside[] = $this->plexus()->evaluating();
            $answered[] = $this->plexus()->run('second', ['text' => 'Hi']);
            $answered[] = $this->plexus()->queue('second', ['text' => 'Hi']);

            return null;
        });
        $set = $this->casesAsking('asks');
        $registry = $this->app->make(Registry::class);

        // Each reading asks the check about the set's two examples: a save, a page's reading, a case that is tried.
        $this->plexus()->cases('first', $set);
        $this->assertNull($first->fresh()->caseSetOrProblems($registry)[1]);
        CaseSet::tryCase($set['cases'][0], $set, $registry, 'doing-1');

        $this->assertGreaterThanOrEqual(6, count($inside));
        $this->assertNotContains(false, $inside);
        foreach ($answered as $run) {
            $this->assertRefusedForEvaluation($run);
        }
        $this->assertSame(0, Run::query()->count());
        Queue::assertNotPushed(RunQueued::class);
        $this->assertFalse($this->plexus()->evaluating());
    }

    // Fails without: the finally of Playing::checking()
    public function test_a_check_that_throws_leaves_evaluating_false()
    {
        $this->flowThat('second');
        $this->flowThat('first', trigger: 'trigger.chat');
        $inside = null;
        $this->plexus()->check('breaks', function () use (&$inside) {
            $inside = $this->plexus()->evaluating();
            throw new \RuntimeException('The check is broken.');
        });

        try {
            $this->plexus()->cases('first', $this->casesAsking('breaks'));
            $this->fail('What the check threw did not come out.');
        } catch (\RuntimeException $error) {
            $this->assertSame('The check is broken.', $error->getMessage());
        }

        $this->assertTrue($inside);
        $this->assertFalse($this->plexus()->evaluating());
        $this->assertSame(RunStatus::DONE, $this->plexus()->run('second', ['text' => 'Hi'])->status);
    }

    // Fails without: ofRun() leaving out a run that an evaluation played, and no call of it where one ends
    public function test_an_evaluations_run_fires_nothing_and_asks_nothing(): void
    {
        $first = $this->flowThat('first');
        $after = $this->listeningToFlow();
        $run = null;

        $statements = $this->statementsOf(function () use ($first, &$run) {
            $run = $this->evaluated($first);
            $this->app->make(Firings::class)->ofRun($run);
        });

        $this->assertSame('done', $run->status);
        $this->assertNotEmpty($statements);
        $this->assertSame([], preg_grep('/plexus_listeners/', $statements));
        $this->assertSame(0, Run::query()->where('flow_id', $after->getKey())->count());
    }
}
