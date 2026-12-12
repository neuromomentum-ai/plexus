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
use NeuroMomentum\Plexus\Tests\Support\WaitingNode;
use NeuroMomentum\Plexus\Tests\TestCase;

/** An evaluation answers a wait from its case, and the run goes on in the same call; nothing of the wait is stored. */
class EvaluationAnswersTest extends TestCase
{
    use ApprovalFlow;
    use RefreshDatabase;

    /** Stores a set of this one case, played once, on the flow: its group, id and turns filled in when not given. */
    private function only(string $flow, array $case): void
    {
        $this->app->make(Plexus::class)->cases($flow, [
            'runs' => 1,
            'groups' => ['approving' => ['kind' => 'quality']],
            'cases' => [$case + ['id' => 'approving-1', 'group' => 'approving', 'turns' => ['Hi']]],
        ]);
    }

    /** A case that ends at $node, with what the person answers at each approval. */
    private function endingAt(string $node, ?array $approvals = null): array
    {
        $case = [
            'checks' => [['use' => 'ends_at', 'node' => $node]],
            'good' => [['ended_at' => $node]],
            'bad' => [['ended_at' => 'elsewhere']],
        ];

        return $approvals === null ? $case : $case + ['approvals' => $approvals];
    }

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
}
