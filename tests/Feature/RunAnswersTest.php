<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Evaluation\RunAnswers;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\SubflowNode;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\TakesOnByJob;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What was answered and called in some runs, in the shape a case holds. */
class RunAnswersTest extends TestCase
{
    use CallingFlow;
    use RefreshDatabase;
    use TakesOnByJob;
    use WaitingFlow;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->version = $this->customerNote();
    }

    /** A stored run with these steps in order, each [node, type, port, output]. */
    private function ran(array ...$steps): Run
    {
        $run = Run::create([
            'flow_id' => $this->version->flow_id, 'version_id' => $this->version->getKey(), 'triggered_by' => 'manual',
            'status' => 'done', 'input' => [], 'started_at' => now(),
        ]);
        foreach ($steps as $at => [$node, $type, $port, $output]) {
            $step = $run->openStep($at + 1, $node, $type);
            $step->update(['port' => $port, 'output' => $output, 'finished_at' => now()]);
        }

        return $run;
    }

    /** An approval step's row, answered so. */
    private static function asked(string $node, ?string $answer, ?string $note = null): array
    {
        return [$node, 'approval', $answer, $answer === null ? null : ['answer' => $answer, 'note' => $note]];
    }

    /** A sub-flow step's row, left by the port, its called run when one is named. */
    private static function callStep(string $node, string $port, ?Run $called = null): array
    {
        return [$node, SubflowNode::TYPE, $port, ['run' => $called?->getKey()]];
    }

    /** A going on of the run from its step $from, the last step then $after. */
    private function wentOn(Run $run, int $from, int $after): void
    {
        Halt::create([
            'run_id' => $run->getKey(), 'flow_id' => $run->flow_id, 'place' => 'step', 'from_step' => $from,
            'after_step' => $after, 'halted_at' => now(), 'went_on_at' => now(), 'taken_at' => now(),
        ]);
    }

    private function assertAnswers(array $approvals, array $subflows, Run ...$turns): void
    {
        $this->assertSame(['approvals' => $approvals, 'subflows' => $subflows], RunAnswers::of($turns));
    }

    // Fails without: an approval step's answer and its note taken in the order the steps ran.
    public function test_approvals_are_taken_in_order_with_their_notes(): void
    {
        $run = $this->ran(
            self::asked('ask', 'no', 'Shorter.'),
            self::asked('ask', 'yes', ''),
            self::asked('late', 'none'),
        );

        $asked = [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']];
        $this->assertAnswers(['ask' => $asked, 'late' => [['answer' => 'none']]], [], $run);
    }

    // Fails without: only a step whose output holds an answer of a person giving an entry.
    public function test_an_approval_that_still_waits_gives_no_answer(): void
    {
        config(['plexus.queue.connection' => 'database']);
        Queue::fake();
        $this->asks();

        $run = $this->app->make(Plexus::class)->run('customer-note', []);

        $this->assertSame('waiting', $run->status);
        $this->assertAnswers([], [], $run);
    }

    // Fails without: the called run read from the step's wait where the step's output names none yet.
    public function test_answers_inside_a_call_that_is_waited_for_are_taken(): void
    {
        config(['plexus.queue.connection' => 'database']);
        Bus::fake([ResumeRun::class]);
        $this->asks();
        $this->thanks();
        $caller = $this->thank();
        $called = $this->calledBy($caller);

        $this->app->make(Plexus::class)->answer($this->waitOf($called), false, 'ada', 'Shorter.');
        $this->takenOn($called);

        $no = ['answer' => 'no', 'note' => 'Shorter.'];
        $this->assertSame(['waiting', 'waiting'], [$caller->fresh()->status, $called->fresh()->status]);
        $this->assertAnswers(['ask' => [$no]], [], $caller->fresh());

        $this->app->make(Plexus::class)->answer($this->waitOf($called), true, 'ada');
        $this->takenOn($called);

        $this->assertSame(['waiting', 'done'], [$caller->fresh()->status, $called->fresh()->status]);
        $this->assertAnswers(['ask' => [$no, ['answer' => 'yes']]], [], $caller->fresh());
    }

    // Fails without: Halt::standing(), which leaves out what a going on undid.
    public function test_what_a_going_on_undid_is_not_taken(): void
    {
        $run = $this->ran(
            self::asked('ask', 'no'),
            self::callStep('note', 'failed'),
            self::asked('ask', 'yes'),
        );
        $this->wentOn($run, 1, 2);

        $this->assertAnswers(['ask' => [['answer' => 'yes']]], [], $run);
    }

    // Fails without: the turns walked oldest first.
    public function test_an_earlier_turns_answer_stands_before_a_later_ones(): void
    {
        $earlier = $this->ran(self::asked('ask', 'no'));
        $later = $this->ran(self::asked('ask', 'yes'));

        $this->assertAnswers(['ask' => [['answer' => 'no'], ['answer' => 'yes']]], [], $earlier, $later);
    }

    // Fails without: a call left by `failed` or `refused` giving its word, and one that returned giving none.
    public function test_a_call_that_failed_or_was_refused_gives_its_result(): void
    {
        $run = $this->ran(
            self::callStep('note', 'failed'),
            self::callStep('mail', 'refused'),
            self::callStep('log', 'out'),
        );

        $this->assertAnswers([], ['note' => ['failed'], 'mail' => ['refused']], $run);
    }

    // Fails without: a node's results stopping at its first call that an evaluation would play, across the turns.
    public function test_a_nodes_results_stop_at_its_first_call_that_is_played(): void
    {
        $inside = $this->ran(self::asked('ask', 'yes'));
        $first = $this->ran(
            self::callStep('note', 'failed'),
            self::callStep('note', 'out'),
            self::callStep('mail', 'out'),
        );
        $second = $this->ran(self::callStep('note', 'refused'), self::callStep('mail', 'failed', $inside));

        $this->assertAnswers(['ask' => [['answer' => 'yes']]], ['note' => ['failed']], $first, $second);
    }

    // Fails without: a called run walked where its step stands, unless the case says the call's result.
    public function test_the_approvals_of_a_called_run_are_taken_where_the_call_is_played(): void
    {
        $inside = $this->ran(self::asked('ask', 'no', 'Inside.'));
        $unplayed = $this->ran(self::asked('ask', 'none'));
        $run = $this->ran(
            self::asked('ask', 'no'),
            self::callStep('note', 'out', $inside),
            self::callStep('mail', 'failed', $unplayed),
            self::asked('ask', 'yes'),
        );

        $this->assertAnswers(
            ['ask' => [['answer' => 'no'], ['answer' => 'no', 'note' => 'Inside.'], ['answer' => 'yes']]],
            ['mail' => ['failed']],
            $run,
        );
    }

    // Fails without: every call inside a called run played for real, whatever port it left by.
    public function test_a_call_inside_a_called_run_gives_no_result_and_its_approvals_are_taken(): void
    {
        $deepest = $this->ran(self::asked('ask', 'yes'));
        $inside = $this->ran(self::callStep('deeper', 'failed', $deepest));
        $run = $this->ran(self::callStep('note', 'out', $inside), self::callStep('deeper', 'failed'));

        $this->assertAnswers(['ask' => [['answer' => 'yes']]], [], $run);
    }

    // Fails without: a called run that is no longer stored passed over.
    public function test_a_called_run_that_is_gone_adds_nothing(): void
    {
        $inside = $this->ran(self::asked('ask', 'yes'));
        $run = $this->ran(self::callStep('note', 'out', $inside));
        $inside->delete();

        $this->assertAnswers([], [], $run);
    }
}
