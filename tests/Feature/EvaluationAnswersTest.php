<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Prices;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Models\EvaluationResult;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ApprovalFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\OneCase;
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

/** An evaluation answers a wait from its case, and the run goes on in the same call; nothing of the wait is stored. */
class EvaluationAnswersTest extends TestCase
{
    use ApprovalFlow;
    use OneCase;
    use RefreshDatabase;

    /** Plays the version's set once and answers its one result. */
    private function play(): EvaluationResult
    {
        return $this->app->make(Evaluator::class)->play($this->version, 1)->results()->sole();
    }

    private function steps(Run $run, string $node): array
    {
        return Step::where('run_id', $run->getKey())->where('node_id', $node)->orderBy('sequence')->get()->all();
    }

    // Fails without: the evaluation's answers in place of the thread rule.
    public function test_a_cases_answers_take_the_run_on_in_the_same_call()
    {
        $this->freezeSecond();
        Event::fake([RunWaiting::class]);
        $this->fake($this->drafted('Draft one.'), $this->drafted('Draft two.'));
        $this->news();
        $this->only('news', [
            'approvals' => ['review' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']]],
            'checks' => [['use' => 'ends_at', 'node' => 'published'], ['use' => 'left_by', 'node' => 'review', 'port' => 'no']],
            'good' => [['ended_at' => 'published', 'route' => [['node' => 'review', 'port' => 'no']]]],
            'bad' => [['ended_at' => 'dropped', 'route' => []]],
        ]);

        $result = $this->play();

        $this->assertSame(['pass', null], [$result->result, $result->why]);
        $run = $result->run;
        $this->assertSame('done', $run->status);
        [$first, $second] = $this->steps($run, 'review');
        $this->assertSame(['no', 'yes'], [$first->port, $second->port]);
        $this->assertSameStored(['answer' => 'no', 'note' => 'Shorter.', 'by' => null, 'at' => now()->utc()->toIso8601String(), 'round' => 1], $first->output);
        $this->assertSame(2, $second->output['round']);
        $this->assertNotNull($second->finished_at);
        $this->assertSame(0, Wait::count());
        Event::assertNotDispatched(RunWaiting::class);
    }

    // Fails without: a person's wait the case gives no answer for failing the run with the sentence that names the node.
    public function test_an_approval_the_case_gives_no_answer_for_is_an_error_naming_the_node()
    {
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $this->only('news', $this->endingAt('published'));

        $evaluation = $this->app->make(Evaluator::class)->play($this->version, 1);

        $result = $evaluation->results()->sole();
        $this->assertSame(['error', CaseAnswers::noneLeft('review')], [$result->result, $result->why]);
        $this->assertSame(['failed', 'node'], [$result->run->status, $result->run->failure]);
        $this->assertNotSame('running', $evaluation->fresh()->status);
        $this->assertSame(0, Wait::count());
    }

    // Fails without: the count of noes against rounds ending an evaluation's loop by exhausted.
    public function test_the_bound_of_rounds_holds_in_an_evaluation()
    {
        $this->fake($this->drafted('Draft one.'), $this->drafted('Draft two.'));
        $this->news(['rounds' => 1]);
        $this->only('news', $this->endingAt('dropped', ['review' => [['answer' => 'no', 'note' => 'a'], ['answer' => 'no', 'note' => 'b']]]));

        $this->assertSame('pass', $this->play()->result);
    }

    // Fails without: a time wait answered as passed at once, with no answer asked of the case and no queue asked.
    public function test_a_delay_passes_at_once_in_an_evaluation()
    {
        $this->freezeSecond();
        $this->later();
        // A queue that plays at once, where a run that is stored waiting could never be taken on.
        config(['plexus.queue.connection' => 'sync']);
        $this->only('later', $this->endingAt('done'));

        $result = $this->play();

        $this->assertSame('pass', $result->result);
        $this->assertSame(0, $this->steps($result->run, 'wait')[0]->output['waited_seconds']);
    }

    // Fails without: one CaseAnswers for the whole play, not one for each turn.
    public function test_the_answers_of_a_case_of_several_turns_are_taken_in_order_across_them()
    {
        $this->fake($this->drafted('Draft one.'), $this->drafted('Draft two.'));
        $this->news();
        $this->only('news', ['turns' => ['Hi', 'Again']] + $this->endingAt('unanswered', ['review' => [['answer' => 'yes'], ['answer' => 'none']]]));

        $this->assertSame('pass', $this->play()->result);
    }

    // Fails without: answers taken by the node's id alone, whatever else the case names or leaves over.
    public function test_an_unknown_node_and_answers_left_over_are_no_error()
    {
        $this->fake($this->drafted('Draft one.'));
        $this->news();
        $this->only('news', $this->endingAt('published', ['gone' => [['answer' => 'yes']], 'review' => [['answer' => 'yes'], ['answer' => 'yes']]]));

        $this->assertSame('pass', $this->play()->result);
    }

    // Fails without: the thread rule kept for every run that is not an evaluation's.
    public function test_only_an_evaluation_takes_its_answers_from_a_case()
    {
        $this->fake($this->drafted('Draft one.'));
        $version = $this->news();

        try {
            $this->app->make(Interpreter::class)->run($version, ['text' => 'Hi'], null, StartedBy::MANUAL, answers: new CaseAnswers([]));
            $this->fail('A run that is not an evaluation\'s took its answers from a case.');
        } catch (\InvalidArgumentException $refused) {
            $this->assertSame('Only an evaluation\'s run takes its answers from a case.', $refused->getMessage());
        }
        $this->assertSame(0, Run::count());

        $plexus = $this->app->make(Plexus::class);
        $run = $plexus->run('news', ['text' => 'Hi'], $plexus->thread('news'));

        $this->assertSame(['failed', 'node', Wait::ON_A_THREAD], [$run->status, $run->failure, $run->error]);
        $this->assertSame(0, Wait::count());
    }

    // Fails without: what the node spent before its wait held on the step, and what resume() spent added to it once.
    public function test_what_both_calls_of_a_waiting_node_spend_is_counted_once_on_its_step_and_its_run()
    {
        $this->waits();
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);
        $before = new Usage('anthropic', 'm1', 10, 5);
        $after = new Usage('anthropic', 'm1', 20, 7);
        // The flow's `pause`, which spends as it stops and again as it goes on.
        $this->app->make(Registry::class)->node(new class($before, $after) extends WaitingNode
        {
            public function __construct(private Usage $before, private Usage $after) {}

            public function run(array $config, RunContext $context): Outcome
            {
                $outcome = parent::run($config, $context);

                return new Outcome($outcome->port, $outcome->output, $this->before, $outcome->wait);
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                $outcome = parent::resume($config, $context, $answer);

                return new Outcome($outcome->port, $outcome->output, $this->after);
            }
        });
        $this->only('waits', $this->endingAt('publish', ['pause' => [['answer' => 'yes']]]));

        $result = $this->play();

        $this->assertSame('pass', $result->result);
        $cost = Prices::cost($before) + Prices::cost($after);
        $step = $this->steps($result->run, 'pause')[0];
        $this->assertSame([30, 12], [(int) $step->input_tokens, (int) $step->output_tokens]);
        $this->assertEqualsWithDelta($cost, (float) $step->cost_usd, 1e-9);
        $this->assertEqualsWithDelta($cost, (float) $result->run->cost_usd, 1e-9);
    }

    // Fails without: the branch in answered(), its context taken after the wait's round is set
    public function test_a_failure_after_an_answer_of_a_case_takes_the_branch()
    {
        $this->waits(pause: ['on_failure' => 'error']);
        $registry = $this->app->make(Registry::class);
        $registry->node(new class extends WaitingNode
        {
            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                $context->set('noted', 'by the failed step');

                throw new \RuntimeException('no');
            }
        });
        $registry->node(new ClosureNode('publish', fn ($config, $context) => new Outcome('out', [
            'text' => 'Published.',
            'round' => $context->get('waits.pause'),
            'noted' => $context->get('noted'),
        ])));
        $this->only('waits', $this->endingAt('publish', ['pause' => [['answer' => 'yes']]]));

        $result = $this->play();

        $run = $result->run;
        $this->assertSame('done', $run->status);
        $this->assertSame(['pass', 1, null], [$result->result, $run->output['round'], $run->output['noted']]);
        $step = $this->steps($run, 'pause')[0];
        $this->assertSame(['node', 'error', null], [$step->failure, $step->port, $step->output]);

        $this->only('waits', $this->endingAt('publish'));
        $none = $this->play();
        $this->assertSame(['error', CaseAnswers::noneLeft('pause'), 'failed'], [$none->result, $none->why, $none->run->status]);
    }

    /** `pause` as a node that gives $given and takes 20 ms before its wait, and goes on by $resume. */
    private function pausing(array $given, \Closure $resume): void
    {
        $this->app->make(Registry::class)->node(new class($given, $resume) extends WaitingNode
        {
            public function __construct(private readonly array $given, private readonly \Closure $resume) {}

            public function run(array $config, RunContext $context): Outcome
            {
                $context->given($this->given);
                usleep(20_000);

                return parent::run($config, $context);
            }

            public function resume(array $config, RunContext $context, Answer $answer): Outcome
            {
                return ($this->resume)($context);
            }
        });
    }

    /** One play of the flow `waits` as an evaluation's, with a yes for its `pause`. */
    private function answeredRun(bool $budgeted = false): Run
    {
        return $this->app->make(Interpreter::class)->run($this->version, ['text' => 'Hi'], null, StartedBy::EVALUATION, budgeted: $budgeted, answers: new CaseAnswers(['pause' => [['answer' => 'yes']]]));
    }

    // Fails without: what the node was given before its wait stored as the step ends, and the clock of its first call
    #[TestWith([false, [], 'yes'])]
    #[TestWith([true, ['on_failure' => 'error'], 'error'])]
    #[TestWith([true, [], null])]
    public function test_a_step_ended_after_a_cases_answer_keeps_its_input_and_counts_its_time_before_the_wait(bool $throws, array $pause, ?string $port)
    {
        $this->waits(pause: $pause);
        $this->pausing(['prompt' => 'asked'], function (RunContext $context) use ($throws) {
            $context->given(['prompt' => 'asked again']);

            return $throws ? throw new \RuntimeException('no') : new Outcome('yes');
        });

        $step = $this->steps($this->answeredRun(), 'pause')[0];

        $this->assertSame([$port, ['prompt' => 'asked']], [$step->port, $step->input]);
        $this->assertGreaterThanOrEqual(20, $step->duration_ms);
    }

    // Fails without: null stored for a node that was given nothing, not an empty list
    public function test_a_step_that_was_given_nothing_stores_no_input_after_a_cases_answer()
    {
        $this->waits();
        $this->pausing([], fn () => new Outcome('yes'));

        $step = $this->steps($this->answeredRun(), 'pause')[0];

        $this->assertSame(['yes', null], [$step->port, $step->getRawOriginal('input')]);
    }

    // Fails without: a step left by `error` counted whatever the row says, in a play that writes its ending so
    public function test_a_step_left_by_error_after_a_cases_answer_is_counted_though_the_row_was_closed()
    {
        $this->waits(pause: ['on_failure' => 'error']);
        $this->pausing([], function () {
            Run::query()->update(['status' => 'failed']);

            throw new \RuntimeException('no');
        });

        $run = $this->answeredRun();

        $this->assertSame(['done', 1], [$run->fresh()->status, $run->fresh()->failedSteps()]);
    }

    // Fails without: a case's going on asked nothing about a price
    public function test_an_unpriced_call_after_a_cases_answer_does_not_fail_the_run()
    {
        $this->waits();
        $this->pausing([], fn () => new Outcome('yes', [], new Usage('anthropic', 'unpriced', 10, 5)));

        $run = $this->answeredRun(budgeted: true);

        $this->assertSame(['done', null], [$run->status, $run->error]);
    }
}
