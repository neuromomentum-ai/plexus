<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Events\RunEnded;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Tests\Support\ClosureFlow;
use NeuroMomentum\Plexus\Tests\Support\EndedRuns;
use NeuroMomentum\Plexus\Tests\Support\ListeningFlow;
use NeuroMomentum\Plexus\Tests\TestCase;

/** What a draft's run from the editor, and a run it called, tells nobody and counts nowhere. */
class DraftRunTest extends TestCase
{
    use ClosureFlow, EndedRuns {
        EndedRuns::plexus insteadof ClosureFlow;
    }
    use ListeningFlow;
    use RefreshDatabase;

    /** @var list<string> the kinds of the runs RunEnded told of */
    private array $heard = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['plexus.queue.connection' => 'database']);
        Queue::fake();
        Event::listen(function (RunEnded $event) {
            $this->heard[] = $event->run->triggered_by;
        });
    }

    /** A run of $flow asked for as the editor asks for a draft's, and played by its job. */
    private function draftRun(Flow $flow, array $input = ['text' => 'Hi']): Run
    {
        return $this->askedFor($flow, $input, StartedBy::DRAFT, 'editor:Ona');
    }

    private function askedFor(Flow $flow, array $input, string $by, string $caller): Run
    {
        $runs = $this->app->make(QueuedRuns::class);
        $run = $runs->ask($flow, $input, $by, $caller);
        $runs->play($run->getKey(), time(), 270);

        return $run->fresh();
    }

    private function manualRun(Flow $flow): Run
    {
        return $this->askedFor($flow, ['text' => 'Hi'], StartedBy::MANUAL, 'dashboard:Ona');
    }

    private function runsOf(Flow $flow): int
    {
        return Run::query()->where('flow_id', $flow->getKey())->count();
    }

    // Fails without: Firings::ofRun() leaving out a draft's run.
    public function test_a_drafts_run_starts_no_listening_flow(): void
    {
        $first = $this->flowThat('first');
        $after = $this->listeningToFlow();

        $this->assertSame('done', $this->draftRun($first)->status);
        $this->assertSame(0, $this->runsOf($after));

        $this->manualRun($first);
        $this->assertSame(1, $this->runsOf($after));
    }

    // Fails without: Ending::raise() raising no RunEnded for a draft's run.
    public function test_a_drafts_run_is_not_told_to_listeners_of_run_ended(): void
    {
        $first = $this->flowThat('first');

        $this->draftRun($first);
        $this->manualRun($first);

        $this->assertSame(['manual'], $this->heard);
    }

    // Fails without: the question asked where a wait's answer ends a draft's run.
    public function test_a_drafts_run_that_ended_after_a_wait_is_told_to_nobody(): void
    {
        $this->waits();
        $flow = $this->flow;
        $after = $this->listeningToFlow('waits');

        $draft = $this->draftRun($flow);
        $this->takenOn($draft);
        $this->assertSame('done', $draft->fresh()->status);
        $this->assertSame([[], 0], [$this->heard, $this->runsOf($after)]);

        $this->takenOn($this->manualRun($flow));
        $this->assertSame([['manual'], 1], [$this->heard, $this->runsOf($after)]);
    }

    // Fails without: the question asked where a draft's run ends after "Go on".
    public function test_a_drafts_run_that_ended_after_it_went_on_is_told_to_nobody(): void
    {
        $tries = 0;
        $version = $this->flow(['send' => function () use (&$tries) {
            return ++$tries % 2 === 1 ? throw new \RuntimeException('no') : new Outcome('out', ['text' => 'Sent.']);
        }]);
        $version->activate();
        $flow = $version->flow->fresh();
        $after = $this->listeningToFlow('kept');

        $draft = $this->draftRun($flow);
        $this->work($this->sentOn($draft));
        $this->assertSame('done', $draft->fresh()->status);
        $this->assertSame([[], 0], [$this->heard, $this->runsOf($after)]);

        Queue::fake();
        $manual = $this->manualRun($flow);
        $this->work($this->sentOn($manual));
        $this->assertSame('done', $manual->fresh()->status);
        $this->assertContains('manual', $this->heard);
        $this->assertSame(1, $this->runsOf($after));
    }

    // Fails without: a called run asked whether the run that began its chain is a draft's.
    public function test_a_run_a_drafts_run_called_starts_no_flow_and_counts_toward_no_rest(): void
    {
        $this->customerNote(does: fn () => throw new AgentFailed('no answer'),
            settings: ['breaker' => ['failures' => 5, 'window_minutes' => 5, 'rest_minutes' => 10]]);
        $thanks = $this->thanks()->flow->fresh();
        $after = $this->listeningToFlow('customer-note', ['failed']);
        $failures = fn (Run $called): int => count(Cache::get('plexus:breaker:'.$called->flow_id)['failures'] ?? []);

        $called = $this->calledBy($this->draftRun($thanks));
        $this->assertSame(['failed', 'provider'], [$called->status, $called->failure]);
        $this->assertSame([0, 0], [$failures($called), $this->runsOf($after)]);

        $called = $this->calledBy($this->manualRun($thanks));
        $this->assertSame([1, 1], [$failures($called), $this->runsOf($after)]);
    }

    // Fails without: a called run that ended after a wait asked whether its chain began as a draft.
    public function test_a_run_a_drafts_run_called_is_not_told_where_it_ended_after_a_wait(): void
    {
        $this->asks();
        $thanks = $this->thanks()->flow->fresh();

        $called = $this->calledBy($this->draftRun($thanks));
        $this->takenOn($called);
        $this->assertSame('done', $called->fresh()->status);
        $this->assertSame([], $this->heard);

        $this->takenOn($this->calledBy($this->manualRun($thanks)));
        $this->assertContains('subflow', $this->heard);
    }
}
