<?php

namespace NeuroMomentum\Plexus\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Models\Evaluation;

/**
 * Plays one play of a running evaluation and queues the next, so no request and no single job holds the whole of
 * something that takes most of an hour. It holds two integers, not models: the row is read afresh when it runs.
 *
 * What makes one player of an evaluation the only one is the turn a job takes before it plays, never the queue: no
 * unique lock, no cache, no middleware, no retry. A copy of a job whose turn is taken plays nothing and queues nothing,
 * so two copies never become two chains.
 *
 * failed() closes the evaluation when the queue gives the job up: a worker killed in the middle of a play leaves its
 * job reserved, and the queue fails it once retry_after has passed, without handle(). It closes only a row still
 * running at the turn this job carried (it never took it) or at the turn it took. A job that failed because playOne()
 * threw, or because the next play could not be queued, has already closed the evaluation, so nothing matches; one
 * reopened since is at a later turn and is left alone, since a reopening adds two to the turn and so is never the turn
 * after this job's, even when this job never took its own. With retry_after longer than the job's timeout, as docs/guides/evaluating.md
 * asks, a job the queue gives up is one whose worker is dead. With a shorter one, the queue fails the second delivery
 * while the first copy is still playing: the evaluation is then closed mid-way, the first copy stores its play, finds
 * the row closed and queues nothing; nothing is played twice, and a replay goes on.
 *
 * One hole is known: a worker killed in the instant between queueing the next job and acknowledging its own. If no
 * worker then runs for the whole of retry_after, the queue gives the job already played up before it hands out the
 * next one, and the evaluation is closed though its next job waits (which then plays nothing). Nothing is spent, and a
 * replay goes on.
 */
class PlayEvaluation implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /** $timeout is set by Worker::dispatch() from the cases: what the longest play of the set may take. */
    public function __construct(public int $evaluation, public int $turn, public int $timeout = 60) {}

    public function handle(Evaluator $evaluator): void
    {
        $row = Evaluation::find($this->evaluation);
        if ($row === null) {
            return;
        }

        // Abandoned is the end for a job that waited in the queue past the minutes: the evaluation already reads as
        // abandoned and holds nothing of the month's ceiling, so it must not spend now, after another evaluation may
        // have taken what was left. Closed in the one conditional write that closes it, which leaves a live one alone.
        if ($row->closeAbandoned()) {
            return;
        }

        // One write for all of it: a stopped or closed evaluation, a turn already taken by another copy of this job,
        // a turn not yet reached, and the turns of before a reopening take nothing.
        if (! $row->takeTurn($this->turn)) {
            return;
        }

        // For the turn this job took, never one a stop and a reopening made since. An error closes the evaluation in
        // playOne() and is let out: this job then fails, as it should.
        if ($evaluator->playOne($row, $this->turn + 1) === null) {
            return;
        }

        // Read again: the play may have ended the evaluation, or someone may have stopped it or reopened it meanwhile.
        $row = Evaluation::find($this->evaluation);
        if ($row === null || $row->status !== EvaluationStatus::RUNNING || $row->turn !== $this->turn + 1) {
            return;
        }

        try {
            Worker::dispatch($row);
        } catch (\Throwable $error) {
            // Nothing will play the next one: the evaluation says so now, and does not wait for plexus:prune. The
            // exception is let out, so the worker reports it to the log and the queue keeps this job among its failed
            // ones: the row's sentence leaves out its message, which may name a host or a table.
            $evaluator->failedToGoOn($row, $error);

            throw $error;
        }
    }

    /** Called by the queue when it gives this job up; it closes what the dead worker left, and nothing else. */
    public function failed(?\Throwable $exception): void
    {
        $row = Evaluation::find($this->evaluation);
        if ($row === null) {
            return;
        }

        $evaluator = app(Evaluator::class);
        if (! $evaluator->leftUnfinished($row, $this->turn)) {
            $evaluator->leftUnfinished($row, $this->turn + 1);
        }
    }
}
