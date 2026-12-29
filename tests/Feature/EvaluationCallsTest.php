<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Engine\Usage;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\RunAnswers;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Mail\WaitMail;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\Support\CallingFlow;
use NeuroMomentum\Plexus\Tests\Support\ClosureNode;
use NeuroMomentum\Plexus\Tests\Support\OneCase;
use NeuroMomentum\Plexus\Tests\Support\TakesOnByJob;
use NeuroMomentum\Plexus\Tests\Support\WaitingFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** An evaluation of a flow that calls another: the called version is played for real, or its case says how the call ends. */
class EvaluationCallsTest extends TestCase
{
    use CallingFlow;
    use OneCase;
    use RefreshDatabase;
    use TakesOnByJob;
    use WaitingFlow;

    /** How many times a run said that it waits. */
    private int $waits = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        // Listened to and not faked: the mail is a listener's own.
        Event::listen(function (RunWaiting $event) {
            $this->waits++;
        });
        // What a run that waits asks for: a queue that takes it on, and someone to mail.
        config([
            'plexus.queue.connection' => 'database',
            'plexus.waits.to' => 'editor@example.com',
            'plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]],
        ]);
    }

    /** Plays the case once on the version, which must end where the case says, and answers the evaluation. */
    private function passes(Version $version, array $case): Evaluation
    {
        $this->only($version->flow()->value('slug'), $case);
        $evaluation = $this->app->make(Evaluator::class)->play($version, 1);
        $result = $evaluation->results()->sole();
        $this->assertSame(['pass', null], [$result->result, $result->why]);

        return $evaluation;
    }

    /** The run the evaluation played of the evaluated flow. */
    private function played(Evaluation $evaluation): Run
    {
        return $evaluation->results()->sole()->run;
    }

    /** @return list<Step> the run's steps at `note`, in order */
    private function calls(Run $run): array
    {
        return $run->steps()->where('node_id', 'note')->orderBy('sequence')->get()->all();
    }

    private function assertNothingWaits(): void
    {
        $this->assertSame(
            ['runs waiting' => 0, 'waits' => 0, 'events' => 0, 'mails' => 0],
            ['runs waiting' => Run::where('status', 'waiting')->count(), 'waits' => Wait::count(), 'events' => $this->waits, 'mails' => Mail::sent(WaitMail::class)->count() + Mail::queued(WaitMail::class)->count()],
        );
    }

    // Fails without: the called run played as the evaluation's own, past the called flow's fences and out of their counts, and its cost in the evaluation's.
    public function test_a_play_plays_the_called_version_for_real_and_pays_for_it()
    {
        $called = $this->customerNote(does: ClosureNode::spends(), settings: [
            'budget' => ['day' => 0.5, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0],
            'limits' => [['name' => 'notes', 'by' => 'caller', 'max' => 1, 'per_hours' => 24]],
        ]);
        $flow = $called->flow()->firstOrFail();
        // Today's budget and the caller's one run a day are both used up.
        $before = Run::create([
            'flow_id' => $flow->getKey(), 'version_id' => $called->getKey(), 'triggered_by' => 'subflow', 'caller' => 'flow:paid-order-thanks',
            'status' => 'done', 'input' => [], 'cost_usd' => 0.5, 'started_at' => now(), 'finished_at' => now(),
        ]);
        $before->steps()->create(['sequence' => 1, 'node_id' => 'write', 'type' => 'agent', 'model' => 'm1', 'cost_usd' => 0.5, 'started_at' => now(), 'finished_at' => now()]);
        $version = $this->thanks(looks: fn () => new Outcome('out', [], new Usage('anthropic', 'm1', 50_000)));

        $evaluation = $this->passes($version, $this->endingAt('thanked'));

        $run = $this->played($evaluation);
        $note = $this->calledBy($run);
        $this->assertSame(['evaluation', 'done', $called->getKey()], [$note->triggered_by, $note->status, $note->version_id]);
        $this->assertEqualsWithDelta(0.05, (float) $run->cost_usd, 1e-9);
        $this->assertEqualsWithDelta(0.15, (float) $evaluation->cost_usd, 1e-9);
        $this->assertFalse($evaluation->cost_partial);
        $this->assertEqualsWithDelta(0.5, Spend::of($flow, now()->startOfDay()), 1e-9);
        $this->assertSame(1, $this->app->make(Plexus::class)->admission('customer-note', caller: 'flow:paid-order-thanks')->limits[0]['used']);
    }

    // Fails without: the mark of an evaluation's cost asked of the called run's steps too.
    public function test_a_called_run_whose_model_has_no_price_marks_the_evaluation_partial()
    {
        $this->customerNote(does: ClosureNode::spends('unpriced'));

        $evaluation = $this->passes($this->thanks(), $this->endingAt('thanked'));

        $this->assertTrue($evaluation->cost_partial);
    }

    // Fails without: the evaluation's cost and mark read of every run of the chain, however deep it was called.
    public function test_a_call_inside_a_call_is_paid_for_and_marks_the_evaluation_partial()
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('writes', ClosureNode::spends()));
        $registry->node(new ClosureNode('checks', ClosureNode::spends('unpriced')));
        $this->activated('wording', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'write', 'type' => 'writes'],
            ['id' => 'check', 'type' => 'checks'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'write'],
            ['from' => 'write', 'port' => 'out', 'to' => 'check'],
        ]);
        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'write', 'type' => 'writes'],
            ['id' => 'word', 'type' => 'subflow', 'config' => ['flow' => 'wording']],
            ['id' => 'done', 'type' => 'output', 'config' => ['text' => '{{ nodes.word.output.text }}']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'write'],
            ['from' => 'write', 'port' => 'out', 'to' => 'word'],
            ['from' => 'word', 'port' => 'out', 'to' => 'done'],
        ]);

        $evaluation = $this->passes($this->thanks(), $this->endingAt('thanked'));

        $this->assertEqualsWithDelta(0.2, (float) $evaluation->cost_usd, 1e-9);
        $this->assertTrue($evaluation->cost_partial);
    }

    // Fails without: the case asked before the called version is looked for, and its result taken for the call.
    public function test_a_case_can_say_a_call_is_refused_or_failed()
    {
        $called = $this->customerNote();
        $rehash = fn (string $hash) => DB::table('plexus_versions')->where('id', $called->getKey())->update(['hash' => $hash]);
        // By the time the call is reached the version it pins is found no more.
        $version = $this->thanks(['text' => '{{ input.text }}'], looks: function () use ($rehash) {
            $rehash('gone');

            return new Outcome('out', []);
        });

        foreach (['refused' => 'turned-down', 'failed' => 'broke'] as $result => $node) {
            $run = $this->played($this->passes($version, $this->endingAt($node) + ['subflows' => ['note' => [$result]]]));

            $step = $this->calls($run)[0];
            $this->assertSame($result, $step->port);
            $this->assertSameStored(['run' => null, 'failure' => null, 'error' => CaseAnswers::SAID], $step->output);
            $this->assertNull($step->input);
            $this->assertSame(0, Run::where('origin_run_id', $run->getKey())->count());
            $rehash($called->hash);
        }
    }

    // Fails without: a case's results taken in order, and a call past them played.
    public function test_the_results_are_taken_in_order_and_a_call_past_them_is_played()
    {
        $this->customerNote();
        $this->app->make(Registry::class)->node(new ClosureNode('again', fn () => new Outcome('out', []), ['out'], ['out']));
        $version = $this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            ['id' => 'again', 'type' => 'again'],
            ['id' => 'thanked', 'type' => 'output', 'config' => ['text' => '{{ nodes.note.output.text }}']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'note'],
            ['from' => 'note', 'port' => 'out', 'to' => 'thanked'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'again'],
            ['from' => 'note', 'port' => 'refused', 'to' => 'again'],
            ['from' => 'again', 'port' => 'out', 'to' => 'note'],
        ]);

        $run = $this->played($this->passes($version, $this->endingAt('thanked') + ['subflows' => ['note' => ['refused', 'failed']]]));

        $this->assertSame(['refused', 'failed', 'out'], array_column($this->calls($run), 'port'));
        $this->assertSame('Dear Ann.', $this->calledBy($run)->output['text']);
    }

    // Fails without: the case's answers handed to the called run, taken there by the node's id.
    public function test_an_approval_of_the_called_version_takes_the_cases_answer()
    {
        $this->asks();

        $evaluation = $this->passes($this->thanks(), $this->endingAt('thanked', ['ask' => [['answer' => 'no', 'note' => 'Shorter.'], ['answer' => 'yes']]]));

        $note = $this->calledBy($this->played($evaluation));
        $this->assertSame(['no', 'yes'], $note->steps()->where('node_id', 'ask')->orderBy('sequence')->pluck('port')->all());
        $this->assertSame('Sent.', $note->output['text']);
        $this->assertNothingWaits();
    }

    // Fails without: a delay of the called version passed as the evaluated flow's own is.
    public function test_a_delay_there_passes_at_once()
    {
        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'wait', 'type' => 'delay', 'config' => ['for' => '2 hours']],
            ['id' => 'done', 'type' => 'output', 'config' => ['text' => 'Dear Ann.']],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'wait'],
            ['from' => 'wait', 'port' => 'out', 'to' => 'done'],
        ]);

        $this->passes($this->thanks(), $this->endingAt('thanked'));

        $this->assertNothingWaits();
    }

    // Fails without: an approval with no answer left failing the called run alone, so that the call leaves by `failed`.
    public function test_an_approval_there_with_no_answer_fails_the_call()
    {
        $this->asks();

        $evaluation = $this->passes($this->thanks(), $this->endingAt('broke'));

        $note = $this->calledBy($this->played($evaluation));
        $this->assertSame(['failed', CaseAnswers::noneLeft('ask')], [$note->status, $note->error]);
        $this->assertNothingWaits();
    }

    // Fails without: the chain's sum and mark read for a version that calls a flow alone.
    public function test_an_evaluation_of_a_flow_that_calls_none_reads_nothing_more()
    {
        $version = $this->customerNote();
        $chains = [];
        DB::listen(function (QueryExecuted $query) use (&$chains) {
            if (str_contains($query->sql, 'chain_run_id')) {
                $chains[] = $query->sql;
            }
        });

        $this->passes($version, $this->endingAt('write'));

        $this->assertSame([], $chains);
    }

    /**
     * `paid-order-thanks`, which asks and then calls `customer-note`, which asks too. Both approvals are named `ask`,
     * so a case's answers are taken in the order the two were asked. A broken `write` fails.
     */
    private function askingTwice(bool $broken = false): Version
    {
        $this->app->make(Registry::class)->node(new ClosureNode('writes', function () use ($broken) {
            return $broken ? throw new \RuntimeException('No pen.') : new Outcome('out', ['text' => 'Dear Ann.']);
        }));
        $ask = ['id' => 'ask', 'type' => 'approval', 'config' => ['question' => 'Send it?', 'show' => 'A note.']];
        $says = fn (string $id, string $text) => ['id' => $id, 'type' => 'output', 'config' => ['text' => $text]];
        $this->activated('customer-note', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'write', 'type' => 'writes'],
            $ask,
            $says('sent', 'Sent.'),
            $says('kept', 'Kept. {{ nodes.ask.note }}'),
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'write'],
            ['from' => 'write', 'port' => 'out', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'sent'],
            ['from' => 'ask', 'port' => 'no', 'to' => 'kept'],
        ]);

        return $this->activated('paid-order-thanks', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            $ask,
            ['id' => 'note', 'type' => 'subflow', 'config' => ['flow' => 'customer-note']],
            $says('thanked', '{{ nodes.note.output.text }} {{ nodes.ask.note }}'),
            $says('broke', 'It failed. {{ nodes.ask.note }}'),
            $says('dropped', 'Dropped.'),
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'ask'],
            ['from' => 'ask', 'port' => 'yes', 'to' => 'note'],
            ['from' => 'ask', 'port' => 'no', 'to' => 'dropped'],
            ['from' => 'note', 'port' => 'out', 'to' => 'thanked'],
            ['from' => 'note', 'port' => 'failed', 'to' => 'broke'],
        ]);
    }

    /** A real run of `paid-order-thanks`, stopped at its own approval and then answered yes with a note. */
    private function approvedWithANote(): Run
    {
        Bus::fake([ResumeRun::class]);
        $run = $this->thank(['text' => 'Hi']);
        $this->app->make(Plexus::class)->answer($this->waitOf($run), true, 'ada', 'Go on.');

        return $this->takenOn($run);
    }

    /** @return list<string> the nodes the run went through, each with the port it left by */
    private function path(Run $run): array
    {
        return Halt::standing($run)->map(fn (Step $step) => "{$step->node_id}:{$step->port}")->all();
    }

    /** Plays a case filled from the run, which must end at $node and go the run's way to its answer. */
    private function playsBack(Version $version, Run $run, string $node): Run
    {
        // A case names no empty map, as the dashboard's form saves it.
        $case = $this->endingAt($node) + array_filter(RunAnswers::of([$run]));

        $played = $this->played($this->passes($version, $case));

        $this->assertSame($this->path($run), $this->path($played));
        $this->assertSameStored($run->output, $played->output);

        return $played;
    }

    // Fails without: each approval's answer and note taken from the run and from the run it called, in the order asked.
    public function test_a_case_filled_from_a_run_plays_the_way_the_run_went(): void
    {
        $version = $this->askingTwice();
        $run = $this->approvedWithANote();
        $called = $this->calledBy($run);
        $this->app->make(Plexus::class)->answer($this->waitOf($called), false, 'ada', 'Shorter.');
        $called = $this->takenOn($called);
        $run = $this->takenOn($run);
        $this->assertSame('Kept. Shorter. Go on.', $run->output['text']);

        $played = $this->playsBack($version, $run, 'thanked');

        $this->assertSame($this->path($called), $this->path($this->calledBy($played)));
    }

    // Fails without: the result of a failed call taken from the run, so that the play makes no call.
    public function test_a_case_filled_from_a_run_whose_call_failed_plays_that_way_too(): void
    {
        $version = $this->askingTwice(broken: true);
        $run = $this->approvedWithANote();
        $this->assertSame('It failed. Go on.', $run->output['text']);

        $played = $this->playsBack($version, $run, 'broke');

        $this->assertSame(0, Run::where('origin_run_id', $played->getKey())->count());
    }

    /** Two versions of `customer-note`, the second active and called by the caller's; answers the caller's and the first. */
    private function calledOfTwo(?Closure $does = null): array
    {
        $first = $this->customerNote(['fields' => [['name' => 'order', 'type' => 'string']]]);
        $this->customerNote(does: $does);

        return [$this->thanks(), $first];
    }

    /** Makes the version the active one of its flow, as another process does: nothing here is told of it. */
    private function activatedElsewhere(Version $version): void
    {
        DB::table('plexus_flows')->where('id', $version->flow_id)->update(['active_version_id' => $version->getKey()]);
    }

    // Fails without: the active versions read afresh before each play of the command's one process.
    public function test_a_called_flow_that_changes_between_two_plays_closes_the_commands_evaluation()
    {
        $first = null;
        [, $first] = $this->calledOfTwo(function () use (&$first) {
            $this->activatedElsewhere($first);

            return new Outcome('out', ['text' => 'Dear Ann.']);
        });
        $this->only('paid-order-thanks', $this->endingAt('thanked'));

        $this->artisan('plexus:eval', ['flow' => 'paid-order-thanks', '--runs' => 2, '--limit' => '9.00', '--yes' => true])->assertExitCode(1);

        $evaluation = Evaluation::sole();
        $this->assertSame(['error', ComponentsChanged::SENTENCE], [$evaluation->status, $evaluation->ended_because]);
        $this->assertSame(1, $evaluation->results()->count());
    }

    // Fails without: the active versions read afresh before an evaluation is opened.
    public function test_an_evaluation_is_not_opened_once_a_called_flow_has_changed()
    {
        [$version, $first] = $this->calledOfTwo();
        $this->only('paid-order-thanks', $this->endingAt('thanked'));
        // Remembered from here on.
        $this->assertFalse($version->componentsChanged());
        $this->activatedElsewhere($first);

        $this->expectException(ComponentsChanged::class);

        $this->app->make(Evaluator::class)->open($version);
    }

    /** An evaluation of the version, opened and ended in an error before any play. */
    private function errored(Version $version): Evaluation
    {
        $this->only('paid-order-thanks', $this->endingAt('thanked'));
        $evaluation = $this->app->make(Evaluator::class)->open($version);
        $evaluation->update(['status' => 'error', 'finished_at' => now()]);

        return $evaluation;
    }

    // Fails without: the active versions read afresh by the replay itself, after its question was asked.
    public function test_a_replay_is_refused_once_a_called_flow_has_changed_since_its_question()
    {
        [$version, $first] = $this->calledOfTwo();
        $evaluation = $this->errored($version);
        $evaluator = $this->app->make(Evaluator::class);
        $evaluator->replayable($evaluation);
        $this->activatedElsewhere($first);
        $stored = (array) DB::table('plexus_evaluations')->sole();

        try {
            $evaluator->replay($evaluation);
            $this->fail('The replay was played.');
        } catch (ComponentsChanged) {
            $this->assertSame($stored, (array) DB::table('plexus_evaluations')->sole());
            $this->assertSame(0, $evaluation->results()->count());
        }
    }

    /** Makes the version the active one of its flow while the command reckons its estimate, which it does before it asks. */
    private function activatedAsTheCommandAsks(Version $version): void
    {
        $done = false;
        DB::listen(function (QueryExecuted $query) use ($version, &$done) {
            if (! $done && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'cost_partial')) {
                $done = true;
                $this->activatedElsewhere($version);
            }
        });
    }

    // Fails without: ComponentsChanged caught around the command's play.
    public function test_the_command_says_in_one_sentence_that_a_called_flow_changed_while_it_asked()
    {
        [, $first] = $this->calledOfTwo();
        $this->only('paid-order-thanks', $this->endingAt('thanked'));
        $this->activatedAsTheCommandAsks($first);

        $this->artisan('plexus:eval', ['flow' => 'paid-order-thanks'])
            ->expectsConfirmation('Play it?', 'yes')
            ->expectsOutput(ComponentsChanged::SENTENCE)
            ->assertExitCode(1);

        $this->assertSame(0, Evaluation::count());
    }

    // Fails without: ComponentsChanged caught around the command's replay.
    public function test_the_command_says_the_same_of_a_replay()
    {
        [$version, $first] = $this->calledOfTwo();
        $evaluation = $this->errored($version);
        $this->activatedAsTheCommandAsks($first);

        $this->artisan('plexus:eval', ['flow' => 'paid-order-thanks', '--replay' => $evaluation->getKey()])
            ->expectsConfirmation('Play it?', 'yes')
            ->expectsOutput(ComponentsChanged::SENTENCE)
            ->assertExitCode(1);

        $this->assertSame('error', $evaluation->fresh()->status);
    }
}
