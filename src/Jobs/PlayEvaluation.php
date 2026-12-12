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
 * Plays one play of a running evaluation and queues the next. The turn a job takes makes one player the only one: a
 * second delivery plays nothing. retry_after must exceed the timeout, or the evaluation is closed mid-play. A worker
 * killed between queueing the next job and acknowledging its own may leave a live evaluation closed.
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
