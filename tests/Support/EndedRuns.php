<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use Closure;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\GoOnRun;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** Runs that ended failed or were stopped, in every way one can, each made by the package's own code. */
trait EndedRuns
{
    use CallingFlow;
    use FailedFlows;
    use WaitingFlow;
    use WithoutForeignKeys;

    private const BROKE_OFF = 'This run broke off in the middle of a step and kept no state, so it cannot go on. Run the flow again.';

    private const KEPT_NONE = 'This run failed before Plexus kept the state of a failed run, so it cannot go on. Run the flow again.';

    private const TAKEN = 'This run was started by run {origin}, which already took its failure. It cannot go on.';

    private const CONVERSATION = 'This run is a turn of a conversation that has later turns, so it cannot go on.';

    private function plexus(): Plexus
    {
        return $this->app->make(Plexus::class);
    }

    public static function endings(): array
    {
        return [
            'the limit of steps' => ['atTheLimitOfSteps', 'step', 'send', 'This run reached the limit of 2 steps. Raise the limit in Settings and it can go on.'],
            'the limit of time' => ['atTheLimitOfTime', 'step', 'send', null],
            'a failure of a type' => ['aStepFails', 'step', 'send', null],
            'a failure after an answer' => ['failsAfterItsAnswer', 'answer', 'pause', null],
            'a call with no price' => ['anUnpricedCall', 'step', 'send', null],
            'a refused wait' => ['aRefusedWait', 'step', 'pause', null],
            'a fault of the runner' => ['aFaultAtAStep', 'none', null, self::BROKE_OFF],
            'a fault before the first step' => ['aFaultBeforeTheFirstStep', 'start', null, null],
            'refused after an answer' => ['refusedAfterItsAnswer', 'answer', 'pause', null],
            'a version gone' => ['theVersionIsGone', 'start', null, Run::GONE],
            'abandoned after it began' => ['abandonedAtAStep', null, null, self::BROKE_OFF],
            'abandoned on the queue' => ['abandonedOnTheQueue', 'start', null, null],
            'not handed over' => ['notHandedOver', 'start', null, null],
            'expired and closed' => ['expiredAndClosed', 'start', null, null],
            'expired and still queued' => ['expiredAndStillQueued', 'start', null, null],
            'stopped while it waited' => ['stopped', 'wait', 'pause', null],
            'stopped after an answer' => ['stoppedAfterItsAnswer', 'wait', 'pause', null],
            'ended with no failed step' => ['endedWithNoFailedStep', 'none', 'give_up', 'No step failed in this run: the step give_up ended it. It cannot go on.'],
            'ended after a handled failure' => ['endedAfterAHandledFailure', 'step', 'summarize', null],
            'a later step failed' => ['aLaterStepFailed', 'step', 'notify', null],
            'a caller took it' => ['calledAndTaken', 'step', 'write', self::TAKEN],
            'called and stopped with its caller' => ['stoppedWithItsCaller', 'wait', 'ask', null],
            'the caller of a stopped call' => ['aStoppedCaller', 'wait', 'note', null],
            'called and failed by itself while its caller was stopped' => ['failedUnderAStoppedCaller', 'step', 'send', null],
            'an evaluation' => ['playedByAnEvaluation', null, null, 'This run was played by an evaluation, so it cannot go on.'],
            'a chat turn' => ['aChatTurn', 'step', 'does', null],
            'a chat turn with a later one' => ['aChatTurnWithALaterOne', 'step', 'does', self::CONVERSATION],
            'a run with no thread' => ['ofRunWithNoThread', 'step', 'send', null],
            'failed before the states were kept' => ['failedBeforeStatesWereKept', null, null, self::KEPT_NONE],
            'stopped before the states were kept' => ['stoppedBeforeStatesWereKept', null, null, 'This run was stopped before Plexus kept the state of a stopped run, so it cannot go on. Run the flow again.'],
            'a damaged wait' => ['aDamagedWait', 'none', null, self::BROKE_OFF],
            'a type that no longer waits' => ['aTypeThatNoLongerWaits', 'answer', 'pause', null],
            'ended with no state of the failure' => ['endedWithNoStateOfTheFailure', 'none', 'give_up', self::KEPT_NONE],
            'a going on refused before it was taken' => ['refusedAsItWentOn', 'step', 'send', null],
            'a going on that expired' => ['expiredAsItWentOn', 'step', 'send', null],
            'a going on abandoned on the queue' => ['abandonedBeforeItWentOn', 'step', 'send', null],
            'a going on not handed over' => ['goingOnNotHandedOver', 'step', 'send', null],
            'a going on that broke off' => ['abandonedAsItWentOn', null, null, self::BROKE_OFF],
            // The order of the questions, where two of them would answer.
            'a chat turn with no step row and a later one' => ['aChatTurnThatNeverBeganWithALaterOne', 'start', null, self::CONVERSATION],
            'a called run with no step row' => ['calledAndNeverBegan', 'start', null, self::TAKEN],
            'a fault at the limit of steps' => ['aFaultAtTheLimit', 'none', null, self::BROKE_OFF],
        ];
    }

    private function atTheLimitOfSteps(int $max = 2): Run
    {
        config(['plexus.max_steps' => $max]);

        return $this->play($this->flow(array_fill_keys([...self::fillers($max - 2), 'draft', 'send'], null)));
    }

    /** A run of $steps steps whose last one fails. */
    private function aStepFailsAtThe(int $steps): Run
    {
        return $this->play($this->flow(array_fill_keys(self::fillers($steps - 2), null) + ['send' => self::fails()], 'long'));
    }

    /** @return list<string> the ids of $count steps that only answer */
    private static function fillers(int $count): array
    {
        return $count > 0 ? array_map(fn (int $n) => "s{$n}", range(1, $count)) : [];
    }

    private function atTheLimitOfTime(): Run
    {
        return $this->play($this->flow(['draft' => function ($config, $context) {
            while ($context->deadline !== null && microtime(true) < $context->deadline) {
                usleep(10_000);
            }

            return new Outcome('out', []);
        }, 'send' => null]), microtime(true) + 2.0);
    }

    private function aStepFails(): Run
    {
        return $this->play($this->flow(['send' => self::fails()]));
    }

    /** Makes the type of `send` one that may be tried again and does $does, or always fails. */
    private function sendCanTryAgain(?Closure $does = null): void
    {
        $this->app->make(Registry::class)->node(new class('does-send', $does ?? self::fails()) extends ClosureNode
        {
            public function canTryAgain(): bool
            {
                return true;
            }
        });
    }

    private function failsThreeTimes(): Run
    {
        $version = $this->flow(['send' => [null, ['try_again' => 2]]]);
        $this->sendCanTryAgain();

        return $this->play($version);
    }

    private function aWaitingRun(): Run
    {
        $this->waits();

        return $this->plexus()->run('waits', ['text' => 'hi']);
    }

    private function failsAfterItsAnswer(): Run
    {
        $run = $this->aWaitingRun();
        $this->refusesItsAnswer();
        $this->takenOn($run);

        return $run;
    }

    private function anUnpricedCall(): Run
    {
        config(['plexus.prices' => ['m1' => ['input' => 1, 'output' => 1]]]);

        return $this->play($this->flow(['send' => ClosureNode::spends('unpriced')]), budgeted: true);
    }

    private function aRefusedWait(): Run
    {
        $version = $this->waits();
        config(['plexus.queue.connection' => 'sync']);
        $run = $this->app->make(Interpreter::class)->run($version, ['text' => 'hi']);
        config(['plexus.queue.connection' => 'database']);

        return $run;
    }

    private function aFaultAtAStep(): Run
    {
        Step::updating(fn ($step) => $step->node_id === 'send' ? throw new \RuntimeException('the write failed') : null);

        return $this->play($this->flow(['send' => null]));
    }

    private function aFaultBeforeTheFirstStep(): Run
    {
        $version = $this->flow(['send' => null]);
        $this->unreadable($version);

        return $this->play($version->fresh());
    }

    private function refusedAfterItsAnswer(): Run
    {
        $this->waits(['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]);
        $run = $this->plexus()->run('waits', ['text' => 'hi']);
        // What a step spent, written by hand: the day's budget is reached while the run waits.
        $run->steps()->where('node_id', 'draft')->update(['cost_usd' => 2.0]);
        $this->takenOn($run);

        return $run;
    }

    /** A run of the version, asked for and not yet taken by its job. */
    private function aQueuedRun(Version $version): Run
    {
        Queue::fake();
        $version->flow->update(['active_version_id' => $version->getKey()]);

        return $this->app->make(QueuedRuns::class)->ask($version->flow->fresh(), ['text' => 'hi']);
    }

    private function theVersionIsGone(): Run
    {
        $run = $this->aQueuedRun($this->flow(['send' => null]));
        // A version deleted by hand, which the foreign keys of the package would not leave a run of.
        $this->withoutForeignKeys(function () use ($run) {
            $run->update(['version_id' => 999_999]);
            $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);
        });

        return $run->fresh();
    }

    private function abandonedAtAStep(): Run
    {
        $run = null;
        $version = $this->flow(['send' => function () use (&$run) {
            $this->app->make(QueuedRuns::class)->abandon($run->getKey());

            return new Outcome('out', []);
        }]);
        $run = $this->aQueuedRun($version);
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time(), 270);

        return $run->fresh();
    }

    private function abandonedOnTheQueue(): Run
    {
        $run = $this->aQueuedRun($this->flow(['send' => null]));
        $this->app->make(QueuedRuns::class)->abandon($run->getKey());

        return $run->fresh();
    }

    private function notHandedOver(): Run
    {
        $this->flow(['send' => null])->flow->update(['active_version_id' => Version::query()->value('id')]);
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new \RuntimeException('no queue'));

        try {
            $this->app->make(QueuedRuns::class)->ask(Version::query()->first()->flow, ['text' => 'hi']);
        } catch (\RuntimeException) {
        }

        return Run::query()->sole();
    }

    private function expiredAndStillQueued(): Run
    {
        $run = $this->aQueuedRun($this->flow(['send' => null]));
        $this->travel(2)->days();

        return $run;
    }

    private function expiredAndClosed(): Run
    {
        $run = $this->expiredAndStillQueued();
        $this->app->make(QueuedRuns::class)->play($run->getKey(), time() - 200_000, 270);

        return $run->fresh();
    }

    private function stopped(): Run
    {
        $run = $this->aWaitingRun();

        return $this->plexus()->stop($run, 'bob');
    }

    private function stoppedAfterItsAnswer(): Run
    {
        $run = $this->aWaitingRun();
        $this->answeredByHand($this->waitOf($run));

        return $this->plexus()->stop($run, 'bob');
    }

    private function endedWithNoFailedStep(): Run
    {
        return $this->play($this->branching(['notify', 'give_up']));
    }

    private function endedAfterAHandledFailure(): Run
    {
        return $this->play($this->branching(['fetch', 'summarize', 'notify', 'give_up'], ['summarize']));
    }

    private function aLaterStepFailed(): Run
    {
        return $this->play($this->branching(['summarize', 'notify', 'give_up'], ['summarize'], self::fails()));
    }

    private function calledAndTaken(): Run
    {
        $this->customerNote(does: self::fails());
        $this->thanks();

        return $this->calledBy($this->thank());
    }

    private function aStoppedCaller(): Run
    {
        $this->asks();
        $this->thanks();
        $caller = $this->thank();

        return $this->plexus()->stop($caller, 'bob');
    }

    private function stoppedWithItsCaller(): Run
    {
        return $this->calledBy($this->aStoppedCaller());
    }

    private function failedUnderAStoppedCaller(): Run
    {
        $caller = null;
        // The caller is stopped while the called run plays on after its answer, which the stop cannot reach.
        $this->asks(sends: function () use (&$caller) {
            $this->plexus()->stop($caller, 'bob');

            throw new \RuntimeException('no');
        });
        $this->thanks();
        $caller = $this->thank();
        $called = $this->calledBy($caller);
        $this->takenOn($called);

        return $called->fresh();
    }

    private function playedByAnEvaluation(): Run
    {
        return $this->app->make(Interpreter::class)->run($this->flow(['send' => self::fails()]), ['text' => 'hi'], null, StartedBy::EVALUATION);
    }

    /** The flow `chat`, whose run fails at its step `does` when it is told `boom`. */
    private function chatFlow(): Version
    {
        $registry = $this->app->make(Registry::class);
        $registry->node(new ClosureNode('does-chat', fn ($config, $context) => $context->get('input.text') === 'boom'
            ? throw new AgentFailed('no')
            : new Outcome('out', ['text' => 'Hello.'])));

        return $this->activated('chat', [
            ['id' => 'start', 'type' => 'trigger.chat'],
            ['id' => 'does', 'type' => 'does-chat'],
        ], [['from' => 'start', 'port' => 'out', 'to' => 'does']]);
    }

    private function say(Thread $thread, string $text): Run
    {
        return $this->plexus()->run('chat', ['text' => $text], $thread);
    }

    private function aChatTurn(): Run
    {
        $this->chatFlow();

        return $this->say($this->plexus()->thread('chat', 'room'), 'boom');
    }

    private function aChatTurnWithALaterOne(): Run
    {
        $this->chatFlow();
        $thread = $this->plexus()->thread('chat', 'room');
        $turn = $this->say($thread, 'boom');
        $this->say($thread, 'hi');

        return $turn;
    }

    private function aChatTurnThatNeverBeganWithALaterOne(): Run
    {
        $version = $this->chatFlow();
        $thread = $this->plexus()->thread('chat', 'room');
        $turn = $this->app->make(Interpreter::class)->begin($version, ['text' => 'first'], $thread, StartedBy::CHAT);
        $this->unreadable($version);
        $this->app->make(Interpreter::class)->play($turn);
        $this->app->make(Interpreter::class)->begin($version, ['text' => 'next'], $thread, StartedBy::CHAT);

        return $turn->fresh();
    }

    private function calledAndNeverBegan(): Run
    {
        // The called flow's graph is read as it is played: a type that reads no more fails it before its first step.
        $version = $this->customerNote();
        $this->thanks();
        $this->unreadable($version);

        return $this->calledBy($this->thank());
    }

    private function aFaultAtTheLimit(): Run
    {
        $run = $this->aFaultAtAStep();
        config(['plexus.max_steps' => 1]);

        return $run;
    }

    /** Damages the version's graph so that it no longer reads. */
    private function unreadable(Version $version): void
    {
        // Read and written anew: MySQL stores JSON with a spacing of its own.
        $graph = json_decode($version->getRawOriginal('graph'), true);
        $graph['nodes'] = array_map(fn (array $node) => ['type' => 'gone-'.$node['type']] + $node, $graph['nodes']);
        DB::table('plexus_versions')->where('id', $version->getKey())->update(['graph' => json_encode($graph)]);
    }

    private function aDoneTurn(Thread $thread): void
    {
        $this->say($thread, 'hi');
    }

    private function aTurnAtWork(Thread $thread, Version $version): void
    {
        $this->app->make(Interpreter::class)->begin($version, ['text' => 'hi'], $thread, StartedBy::CHAT);
    }

    private function aFailedTurn(Thread $thread): void
    {
        $this->say($thread, 'boom');
    }

    /** A refused turn as a row: the package stores none of a thread's, and a host's table may hold one. */
    private function aRefusedTurn(Thread $thread, Version $version): void
    {
        Run::create(Run::refusedColumns($version->flow, $version, $thread, StartedBy::CHAT, null, null, ['text' => 'hi'], new Refusal('rate', '')) + ['started_at' => now()]);
    }

    private function anEntry(Thread $thread): void
    {
        $this->plexus()->entry($thread, 'note', 'Is it sent?', 'It is.');
    }

    private function anEarlierTurnEndedLater(Thread $thread, Version $version, Run $earlier): void
    {
        $this->app->make(Interpreter::class)->play($earlier);
    }

    private function nothing(): void {}

    private function theThreadDeleted(Thread $thread): void
    {
        $thread->delete();
    }

    private function ofRunWithNoThread(): Run
    {
        $this->flow(['send' => self::fails()])->flow->update(['active_version_id' => Version::query()->value('id')]);

        return $this->plexus()->run('kept', ['text' => 'hi']);
    }

    private function failedBeforeStatesWereKept(): Run
    {
        $run = $this->aStepFails();
        Halt::query()->delete();

        return $run;
    }

    private function stoppedBeforeStatesWereKept(): Run
    {
        $run = $this->stopped();
        Halt::query()->delete();

        return $run;
    }

    private function aDamagedWait(): Run
    {
        $run = $this->aWaitingRun();
        $this->waitOf($run)->update(['context' => null]);
        $this->takenOn($run);

        return $run;
    }

    private function aTypeThatNoLongerWaits(): Run
    {
        $run = $this->aWaitingRun();
        $this->app->make(Registry::class)->node(new ClosureNode('pause', fn () => new Outcome('yes', []), ['yes', 'no', 'none', 'passed'], ['no']));
        $this->takenOn($run);

        return $run;
    }

    private function endedWithNoStateOfTheFailure(): Run
    {
        $run = $this->play($this->branching(['summarize', 'hold', 'give_up'], ['summarize']));
        $wait = $this->waitOf($run);
        // As a wait begun by a version that held no state of a handled failure.
        $wait->update(['context' => array_diff_key($wait->context, ['handled' => true])]);
        $this->goOnAnswered($run);

        return $run->fresh();
    }

    /** `start`, `summarize` (left by `error`), `tidy`, `check` (leads back by `again`), then `give_up`. */
    private function branchingBack(Closure $check): Version
    {
        $this->app->make(Registry::class)->node(new ClosureNode('does-check', $check, ['again', 'done'], ['again']));
        $this->app->make(Registry::class)->node(new ClosureNode('does-summarize', fn () => new Outcome('out', [])));
        $this->app->make(Registry::class)->node(new ClosureNode('does-tidy', fn () => new Outcome('out', [])));

        return $this->activated('branching-back', [
            ['id' => 'start', 'type' => 'trigger.manual'],
            ['id' => 'summarize', 'type' => 'does-summarize', 'config' => ['on_failure' => 'error']],
            ['id' => 'tidy', 'type' => 'does-tidy'],
            ['id' => 'check', 'type' => 'does-check'],
            ['id' => 'give_up', 'type' => 'fail'],
        ], [
            ['from' => 'start', 'port' => 'out', 'to' => 'summarize'],
            ['from' => 'summarize', 'port' => 'out', 'to' => 'tidy'],
            ['from' => 'summarize', 'port' => 'error', 'to' => 'tidy'],
            ['from' => 'tidy', 'port' => 'out', 'to' => 'check'],
            ['from' => 'check', 'port' => 'again', 'to' => 'tidy'],
            ['from' => 'check', 'port' => 'done', 'to' => 'give_up'],
        ]);
    }

    /** Sends the failed run on and returns the job put on the queue, which no worker has had. */
    private function sentOn(Run $run): GoOnRun
    {
        Queue::fake();
        $this->app->make(HaltedRuns::class)->goOn($run, 'bob');

        return Queue::pushed(GoOnRun::class)->sole();
    }

    private function work(GoOnRun $job): void
    {
        $this->app->call([$job, 'handle']);
    }

    private function refusedAsItWentOn(): Run
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $run->flow->update(['settings' => ['budget' => ['day' => 1.0, 'month' => 10.0, 'currency' => 'USD', 'usd_rate' => 1.0]]]);
        $run->steps()->where('node_id', 'start')->update(['cost_usd' => 2.0]);
        $this->work($job);

        return $run->fresh();
    }

    private function expiredAsItWentOn(): Run
    {
        $run = $this->aStepFails();
        $job = $this->sentOn($run);
        $this->travel(2)->days();
        $this->work($job);

        return $run->fresh();
    }

    private function abandonedBeforeItWentOn(): Run
    {
        $run = $this->aStepFails();
        $this->sentOn($run)->failed(null);

        return $run->fresh();
    }

    private function goingOnNotHandedOver(): Run
    {
        $run = $this->aStepFails();
        $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new \RuntimeException('no queue'));
        try {
            $this->app->make(HaltedRuns::class)->goOn($run, 'bob');
        } catch (\RuntimeException) {
        }

        return $run->fresh();
    }

    private function abandonedAsItWentOn(): Run
    {
        $job = null;
        $played = 0;
        $version = $this->flow(['send' => function () use (&$job, &$played) {
            if (++$played === 1) {
                throw new \RuntimeException('no');
            }
            $job->failed(null);

            return new Outcome('out', []);
        }]);
        $run = $this->play($version);
        $job = $this->sentOn($run);
        $this->work($job);

        return $run->fresh();
    }
}
