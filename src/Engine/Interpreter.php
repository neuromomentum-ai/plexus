<?php

namespace NeuroMomentum\Plexus\Engine;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\Waits;
use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;

class Interpreter
{
    public function __construct(private readonly Registry $registry) {}

    /**
     * Runs a version from its trigger; a fault inside the run fails the run and is not thrown. What is let out is a
     * failure to write the run's own row: to store it, or to store its ending.
     * A run still going when $deadline (a microtime(true) value) passes fails before its next step.
     * $attributes are further columns of the run's row (its caller and tag).
     * $budgeted is set by whoever ran the fences: the flow has a budget, so a model call that cannot be priced
     * fails the run, since spending nobody can count would slip past the budget.
     * $trigger is `manual`, `chat` or `evaluation`; an evaluation's run is one no fence or spend counts.
     * $answers, an evaluation's alone, answers each wait at once from its case: nothing of the wait is stored.
     *
     * @throws \InvalidArgumentException for an evaluation's run on a thread no evaluation made, and for $answers given
     *                                   to a run that is not an evaluation's, before anything is stored
     */
    public function run(Version $version, array $input, ?Thread $thread = null, string $trigger = StartedBy::MANUAL, ?float $deadline = null, array $attributes = [], bool $budgeted = false, ?CaseAnswers $answers = null): Run
    {
        if ($answers !== null && $trigger !== StartedBy::EVALUATION) {
            throw new \InvalidArgumentException('Only an evaluation\'s run takes its answers from a case.');
        }

        $started = hrtime(true);
        $run = $this->begin($version, $input, $thread, $trigger, $attributes);

        $this->execute($run, $version, $input, $thread, $deadline, $budgeted, $started, false, $answers);

        return $run;
    }

    /**
     * Stores a run's row, `running`, as run() stores it, and plays nothing: the first half of run().
     *
     * @throws \InvalidArgumentException as run() does, before anything is stored
     */
    public function begin(Version $version, array $input, ?Thread $thread = null, string $trigger = StartedBy::MANUAL, array $attributes = []): Run
    {
        // The run writes its two messages to the thread: an evaluation's must never land in a user's conversation.
        if ($trigger === StartedBy::EVALUATION && $thread !== null && ! isset($thread->meta['evaluation'])) {
            throw new \InvalidArgumentException('An evaluation plays only on a thread it made itself.');
        }

        return Run::create($attributes + [
            'flow_id' => $version->flow_id,
            'version_id' => $version->getKey(),
            'thread_id' => $thread?->getKey(),
            'triggered_by' => $trigger,
            'status' => RunStatus::RUNNING,
            'input' => $input,
            'started_at' => now(),
        ]);
    }

    /** Plays a row begin() stored, as run() plays its own: the second half of run(). The run's duration counts from here. */
    public function proceed(Run $run, Version $version, array $input, ?Thread $thread = null, ?float $deadline = null, bool $budgeted = false): Run
    {
        $this->execute($run, $version, $input, $thread, $deadline, $budgeted, hrtime(true), false);

        return $run;
    }

    /**
     * Plays a stored row its caller has taken as running, from the trigger of the row's own version, with the row's
     * input and no thread; a fault inside the play fails the run and is not thrown, save a failure to write the row's
     * ending. The ending, done or failed, is written by Run::close() only over a row still running: true when that
     * write ended the row, false when the play found the row closed (by failed(), by plexus:prune), and then nothing
     * of the ending is stored, only the steps, each as it was taken. False too when the run stopped at a wait: it is
     * stored `waiting` and has not ended. $deadline and $budgeted are as run() has them.
     */
    public function play(Run $run, ?float $deadline = null, bool $budgeted = false): bool
    {
        $started = hrtime(true);

        return $this->execute($run, null, $run->input ?? [], null, $deadline, $budgeted, $started, true);
    }

    /**
     * The first play of run() and play(): from the version's trigger, with a context of the input alone, through the
     * loop walk() shares with resume(). $stored is a stored row's play: its ending is written over a row still running,
     * where run() ends its own row unconditionally. Answers whether the ending was written: false for a run that waits.
     */
    private function execute(Run $run, ?Version $version, array $input, ?Thread $thread, ?float $deadline, bool $budgeted, int $started, bool $stored, ?CaseAnswers $answers = null): bool
    {
        $costs = [];

        try {
            // A stored row's version is read here: the row may be gone, and a play never throws.
            $version ??= $run->version;
            $graph = $version->graph($this->registry);
            $context = new RunContext($input);
            $context->thread = $thread;
            $context->version = $version;
            $context->deadline = $deadline;
            $max = (int) app(Options::class)->get('max_steps');

            return $this->walk($run, $graph, $context, $graph->trigger()['id'], 0, [], [], null, $costs, $max, $input, $thread, $deadline, $budgeted, $started, $stored, $answers);
        } catch (\Throwable $error) {
            return $this->fail($run, $error::class.': '.$error->getMessage(), $costs, $started, RunFailure::NODE, $stored);
        }
    }

    /**
     * Plays on a run its caller has taken on after a wait (the run `running`, the wait's `resumed_at` set), from the
     * wait's snapshot: the context, the route, the count of steps, the costs, and the time played, which the run's
     * duration goes on from. The snapshot is cleared, and with plexus.redact_steps on the wait's `shown` goes through
     * the chain a step's error goes through. The node's type is given the wait's answer by Waits::resume(); its outcome
     * completes the open step (port, output, the step's time before the wait and this call's, and what this call spent
     * added to what the step holds) and the run goes on from the node after it through the loop of the first play. Its
     * ending is written over a row still running: true when it was, false when the row was found closed or the run
     * waits again. A node whose type no longer waits, an outcome that says wait again, an unpriced model call of a flow
     * with a budget and a resume() that throws fail the run, the step closed as a failed step is; a fault elsewhere
     * fails the run and is not thrown, save a failure to write the run's ending.
     */
    public function resume(Run $run, Wait $wait, ?float $deadline = null, bool $budgeted = false): bool
    {
        $snapshot = $wait->context;
        // The run's duration is the time played: the clock is set back by what was played before the wait.
        $started = hrtime(true) - (int) ($snapshot['played_ms'] ?? 0) * 1_000_000;
        $costs = $snapshot['costs'] ?? [];
        // The step's time is its node's before the wait and this call's: its clock is set back by the first.
        $stepStarted = hrtime(true) - (int) ($snapshot['step_ms'] ?? 0) * 1_000_000;

        try {
            // The open step, which the answer completes.
            $step = $run->steps()->where('sequence', $wait->step)->firstOrFail();

            // The snapshot is cleared whatever comes of the going on.
            $this->clearSnapshot($wait);

            $version = $run->version;
            $graph = $version->graph($this->registry);
            $node = $graph->node($wait->node_id);
            $type = $this->registry->nodeType($node['type']);
            $failed = function (string $message, string $failure = RunFailure::NODE, ?Usage $usage = null) use ($run, $step, $started, $stepStarted, &$costs): bool {
                $step->update(['error' => $this->stored([], $message)['error'], 'failure' => $failure, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $this->spentAgain($step, $usage, $costs));

                return $this->fail($run, $message, $costs, $started, $failure, true);
            };

            if (! is_array($snapshot)) {
                return $failed("The wait {$wait->getKey()} holds no snapshot to go on from.");
            }
            if ($wait->due_at === null) {
                return $failed("The wait {$wait->getKey()} holds no time it was due.");
            }
            if (! $type instanceof Waits) {
                return $failed("The node {$wait->node_id} is no longer of a type that waits.");
            }

            $context = RunContext::restore($snapshot['data']);
            $context->version = $version;
            $context->deadline = $deadline;
            $context->nodeId = $wait->node_id;
            $max = (int) app(Options::class)->get('max_steps');
            $answer = new Answer(
                $wait->answer,
                $wait->note,
                $wait->answered_by,
                $wait->answered_at === null ? null : CarbonImmutable::instance($wait->answered_at),
                $wait->round,
                CarbonImmutable::instance($wait->due_at),
            );

            try {
                $outcome = $type->resume($node['config'], $context, $answer);
            } catch (\Throwable $error) {
                // A model call that failed may still have been billed; budgets must see what it spent.
                return $failed($error::class.': '.$error->getMessage(), $error instanceof AgentFailed ? $error->kind : RunFailure::NODE, $error instanceof AgentFailed ? $error->usage : null);
            }

            if ($budgeted && $outcome->usage !== null && Prices::cost($outcome->usage) === null) {
                return $failed("A model call could not be priced: {$outcome->usage->model}.", RunFailure::NODE, $outcome->usage);
            }
            if ($outcome->wait !== null) {
                return $failed('A node cannot wait again as it goes on.', RunFailure::NODE, $outcome->usage);
            }

            $step->update([
                'port' => $outcome->port,
                'output' => $outcome->output,
                'finished_at' => now(),
                'duration_ms' => self::since($stepStarted),
            ] + $this->spentAgain($step, $outcome->usage, $costs));

            $context->put($wait->node_id, $outcome->output);
            $route = $snapshot['route'];
            $route[] = ['node' => $wait->node_id, 'port' => $outcome->port];

            return $this->walk($run, $graph, $context, $graph->next($wait->node_id, $outcome->port), $snapshot['sequence'], $route, $outcome->output, $wait->node_id, $costs, $max, $run->input ?? [], null, $deadline, $budgeted, $started, true);
        } catch (\Throwable $error) {
            $message = $error::class.': '.$error->getMessage();
            // A waiting step still open faulted before its completion was written: closed as failed, so a failed run
            // holds no open step, and as stored, not with what a completion that failed gave its model.
            $this->closeWaitingStep($wait, $message, RunFailure::NODE, self::since($stepStarted));
            // The fault may have come before the snapshot was cleared, or from its clearing.
            try {
                $this->clearSnapshot($wait);
            } catch (\Throwable $clearing) {
                Reporting::quietly($clearing);
            }

            return $this->fail($run, $message, $costs, $started, RunFailure::NODE, true);
        }
    }

    /**
     * Closes as failed the step a run left open at this wait, in one conditional update over a step still open, so a
     * step already completed is never overwritten: the run's error (through the chain a step's error goes through) and
     * failure, finished now, and its time $ms, or the snapshot's step_ms while the wait still holds one; a time not
     * known is left as stored, and so are what it was given and what it spent. A write that fails is reported, the
     * run's ending being what is let out; with $quietly false it is thrown, for a caller whose transaction must undo
     * the ending with it.
     *
     * @internal for the package's own endings of a run that waits or was taken on after a wait.
     */
    public function closeWaitingStep(Wait $wait, string $error, string $failure, ?int $ms = null, bool $quietly = true): void
    {
        $ms ??= is_array($wait->context) && isset($wait->context['step_ms']) ? (int) $wait->context['step_ms'] : null;
        $close = fn () => Step::query()
            ->where('run_id', $wait->run_id)
            ->where('sequence', $wait->step)
            ->whereNull('finished_at')
            ->update(['error' => $this->stored([], $error)['error'], 'failure' => $failure, 'finished_at' => now()] + ($ms === null ? [] : ['duration_ms' => $ms]));

        if (! $quietly) {
            $close();

            return;
        }

        try {
            $close();
        } catch (\Throwable $closing) {
            Reporting::quietly($closing);
        }
    }

    /**
     * Clears the wait's snapshot once its run no longer waits, whether it goes on or not, and with plexus.redact_steps
     * on puts its `shown` through the chain a step's error goes through: the text shown is read as written only while
     * the run waits. One conditional update over a wait that still holds its snapshot, so the text is redacted once.
     *
     * @internal for the package's own endings of a run that waits or was taken on after a wait.
     */
    public function clearSnapshot(Wait $wait): void
    {
        $cleared = ['context' => null];
        if ($wait->shown !== null && PlexusConfig::redactSteps()) {
            $cleared['shown'] = $this->stored([], $wait->shown)['error'];
        }

        Wait::query()->whereKey($wait->getKey())->whereNotNull('context')->update($cleared);
    }

    /**
     * The loop of a play, written once: steps from $current until the run ends, fails or stops at a wait (see wait()).
     * The first play enters it at the trigger with nothing taken; a run going on after a wait at the node after it,
     * with the count of steps, the route, the output and the node it last took, and $costs as they stand. $max is the
     * steps the whole run may take. A fault while writing a step or the ending is let out to the caller, which fails
     * the run with what $costs holds by then.
     *
     * @param  list<array{node: string, port: string}>  $route
     * @param  list<float>  $costs
     */
    private function walk(Run $run, Graph $graph, RunContext $context, ?string $current, int $sequence, array $route, array $output, ?string $endedAt, array &$costs, int $max, array $input, ?Thread $thread, ?float $deadline, bool $budgeted, int $started, bool $stored, ?CaseAnswers $answers = null): bool
    {
        while ($current !== null) {
            if ($sequence >= $max) {
                return $this->fail($run, "The run did not end within {$max} steps.", $costs, $started, RunFailure::LIMIT, $stored);
            }
            if ($deadline !== null && microtime(true) >= $deadline) {
                return $this->fail($run, 'The run did not end in time.', $costs, $started, RunFailure::LIMIT, $stored);
            }

            $node = $graph->node($current);
            $step = $run->steps()->create([
                'sequence' => ++$sequence,
                'node_id' => $current,
                'type' => $node['type'],
                'started_at' => now(),
            ]);

            $context->nodeId = $current;
            $context->taken();
            $stepStarted = hrtime(true);

            try {
                $outcome = $this->registry->nodeType($node['type'])->run($node['config'], $context);
            } catch (\Throwable $error) {
                $message = $error::class.': '.$error->getMessage();
                // A model call that failed may still have been billed; budgets must see what it spent.
                $usage = $error instanceof AgentFailed ? $error->usage : null;
                $failure = $error instanceof AgentFailed ? $error->kind : RunFailure::NODE;
                $step->update($this->stored($context->taken(), $message) + ['failure' => $failure, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $this->spent($usage, $costs));

                return $this->fail($run, $message, $costs, $started, $failure, $stored);
            }

            if ($budgeted && $outcome->usage !== null && Prices::cost($outcome->usage) === null) {
                $message = "A model call could not be priced: {$outcome->usage->model}.";
                $step->update($this->stored($context->taken(), $message) + ['failure' => RunFailure::NODE, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $this->spent($outcome->usage, $costs));

                return $this->fail($run, $message, $costs, $started, RunFailure::NODE, $stored);
            }

            if ($outcome->wait !== null) {
                // Only an evaluation's wait goes on, answered at once from its case, its step completed by wait().
                $outcome = $this->wait($run, $step, $node['type'], $node['config'], $context, $outcome, $route, $costs, $started, $stepStarted, $thread !== null, $stored, $answers);
                if (! $outcome instanceof Outcome) {
                    return $outcome;
                }
            } else {
                $step->update($this->stored($context->taken()) + [
                    'port' => $outcome->port,
                    'output' => $outcome->output,
                    'finished_at' => now(),
                    'duration_ms' => self::since($stepStarted),
                ] + $this->spent($outcome->usage, $costs));
            }

            $context->put($current, $outcome->output);
            $output = $outcome->output;
            $endedAt = $current;
            $route[] = ['node' => $current, 'port' => $outcome->port];
            $current = $graph->next($current, $outcome->port);
        }

        // Which node ended the run, and the way it came, are part of its output: an evaluation reads the route from it.
        $output['ended_at'] = $endedAt;
        $output['route'] = $route;

        // Done and remembered together, or neither: a run marked done must have left its thread complete.
        $before = $run->getAttributes();
        $written = true;
        try {
            DB::connection($run->getConnectionName())->transaction(function () use ($run, $output, $costs, $started, $thread, $input, $stored, &$written) {
                $written = $this->end($run, [
                    'status' => RunStatus::DONE,
                    'output' => $output,
                    'cost_usd' => $costs === [] ? null : array_sum($costs),
                    'finished_at' => now(),
                    'duration_ms' => self::since($started),
                ], $stored);

                if ($written && $thread !== null) {
                    $this->remember($thread, $run, $input, $output);
                }
            });
        } catch (\Throwable $error) {
            // The rollback undid the row but not the model: put it back as stored, so fail() writes every column.
            $run->setRawAttributes($before, true);

            throw $error;
        }

        return $written;
    }

    /**
     * Stops the run at a node whose outcome says wait. A run on a thread, one where no queue can take it on later, one
     * at a node whose type does not implement Waits and one on a database the waits' migration has not reached fail
     * there, their step closed as a failed step is. Otherwise the open step (what its node was given and what it spent,
     * no port, no end), the wait with the snapshot of the run and the status `waiting` (with the time played and the
     * cost so far) are written in one transaction, over a row still running, and RunWaiting is raised after the commit.
     * Answers false: the run has not ended. A row found closed rolls the transaction back and is left as it is; the
     * step is then closed with what its node was given and spent, and no port, and no wait is stored.
     * With $answers, an evaluation's, see answered(): the wait is answered at once, and nothing of it is stored.
     *
     * @param  list<array{node: string, port: string}>  $route
     * @param  list<float>  $costs
     */
    private function wait(Run $run, Step $step, string $type, array $config, RunContext $context, Outcome $outcome, array $route, array &$costs, int $started, int $stepStarted, bool $onAThread, bool $stored, ?CaseAnswers $answers): bool|Outcome
    {
        if ($answers !== null) {
            return $this->answered($run, $step, $type, $config, $context, $outcome, $answers, $costs, $started, $stepStarted, $stored);
        }

        $refused = match (true) {
            $onAThread => [RunFailure::NODE, Wait::ON_A_THREAD],
            ! Worker::works(ResumeRun::class) => [RunFailure::QUEUE, Wait::NO_QUEUE],
            ! $this->registry->nodeType($type) instanceof Waits => [RunFailure::NODE, "A node of type {$type} cannot wait: it does not implement Waits."],
            ! Wait::migrated() => [RunFailure::NODE, Wait::NOT_MIGRATED],
            default => null,
        };
        if ($refused !== null) {
            [$failure, $message] = $refused;
            $step->update($this->stored($context->taken(), $message) + ['failure' => $failure, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $this->spent($outcome->usage, $costs));

            return $this->fail($run, $message, $costs, $started, $failure, $stored);
        }

        $given = $context->taken();
        $spent = $this->spent($outcome->usage, $costs);
        // The round: how many times this node has waited in this run, this time included.
        $round = (int) $context->get("waits.{$step->node_id}", 0) + 1;
        $context->set("waits.{$step->node_id}", $round);
        $played = self::since($started);
        $snapshot = [
            'data' => $context->all(),
            'route' => $route,
            'sequence' => $step->sequence,
            'costs' => $costs,
            'played_ms' => $played,
            'step_ms' => self::since($stepStarted),
        ];

        $connection = DB::connection($run->getConnectionName());
        $runBefore = $run->getAttributes();
        $stepBefore = $step->getAttributes();
        $foundClosed = false;
        $connection->beginTransaction();
        try {
            // The run's row first: a row found closed rolls back before anything else is written, and the wait's
            // foreign key reads a row this transaction already holds.
            $written = $run->close([
                'status' => RunStatus::WAITING,
                'cost_usd' => $costs === [] ? null : array_sum($costs),
                'duration_ms' => $played,
            ], RunStatus::RUNNING);

            if ($written) {
                $step->update($this->stored($given) + $spent);
                $wait = Wait::create([
                    'run_id' => $run->getKey(),
                    'flow_id' => $run->flow_id,
                    'node_id' => $step->node_id,
                    'step' => $step->sequence,
                    'kind' => $outcome->wait->kind,
                    'round' => $round,
                    'shown' => $outcome->wait->shown,
                    'due_at' => $outcome->wait->until,
                    'context' => $snapshot,
                ]);

                $connection->commit();
            } else {
                $foundClosed = true;
                $connection->rollBack();
            }
        } catch (\Throwable $error) {
            $connection->rollBack();
            // The rollback undid the rows but not the models: put both back as stored, so every column is written again.
            $run->setRawAttributes($runBefore, true);
            $step->setRawAttributes($stepBefore, true);
            $message = $error::class.': '.$error->getMessage();
            $step->update($this->stored($given, $message) + ['failure' => RunFailure::NODE, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $spent);

            return $this->fail($run, $message, $costs, $started, RunFailure::NODE, $stored);
        }

        if ($foundClosed) {
            // The step is closed all the same, as each step of a play that finds its row closed is: what its node was
            // given and spent, and no port. Outside the transaction, which is rolled back already: a write that fails
            // is let out as any step's is, and nothing rolls back twice.
            $step->update($this->stored($given) + ['finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $spent);

            return false;
        }

        // Inside a transaction of the host's the event waits for its commit. Only a listener run at once, with no
        // transaction open, is caught here, and reported: the run is stored waiting, and nothing of it is to be undone.
        // Inside a host's transaction a listener that throws does so at the host's commit.
        try {
            $connection->afterCommit(fn () => event(new RunWaiting($run, $wait)));
        } catch (\Throwable $listener) {
            Reporting::quietly($listener);
        }

        return false;
    }

    /**
     * An evaluation's wait, answered at once: `passed` for a time, the case's next answer for a person; nothing of it
     * is stored. Answers the outcome of resume(), its step completed with what both calls spent; or, the run failed
     * there and its step closed as a failed step is, whether its ending was written, as fail() answers.
     *
     * @param  list<float>  $costs
     */
    private function answered(Run $run, Step $step, string $type, array $config, RunContext $context, Outcome $outcome, CaseAnswers $answers, array &$costs, int $started, int $stepStarted, bool $stored): bool|Outcome
    {
        $given = $context->taken();
        // What the node spent before its wait, counted once and held on the step, so the going on adds to it.
        $step->fill($this->spent($outcome->usage, $costs));
        $failed = function (string $message, string $failure = RunFailure::NODE, ?Usage $usage = null) use ($run, $step, $given, $started, $stepStarted, $stored, &$costs): bool {
            $step->update($this->stored($given, $message) + ['failure' => $failure, 'finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $this->spentAgain($step, $usage, $costs));

            return $this->fail($run, $message, $costs, $started, $failure, $stored);
        };

        $node = $this->registry->nodeType($type);
        if (! $node instanceof Waits) {
            return $failed("A node of type {$type} cannot wait: it does not implement Waits.");
        }

        $answer = $outcome->wait->kind === WaitKind::TIME ? ['answer' => WaitAnswer::PASSED, 'note' => null] : $answers->next($step->node_id);
        if ($answer === null) {
            return $failed(CaseAnswers::noneLeft($step->node_id));
        }

        $round = (int) $context->get("waits.{$step->node_id}", 0) + 1;
        $context->set("waits.{$step->node_id}", $round);

        try {
            $resumed = $node->resume($config, $context, new Answer($answer['answer'], $answer['note'], null, CarbonImmutable::now(), $round, $outcome->wait->until));
        } catch (\Throwable $error) {
            // A model call that failed may still have been billed; budgets must see what it spent.
            return $failed($error::class.': '.$error->getMessage(), $error instanceof AgentFailed ? $error->kind : RunFailure::NODE, $error instanceof AgentFailed ? $error->usage : null);
        }

        if ($resumed->wait !== null) {
            return $failed('A node cannot wait again as it goes on.', RunFailure::NODE, $resumed->usage);
        }

        $step->update($this->stored($given) + [
            'port' => $resumed->port,
            'output' => $resumed->output,
            'finished_at' => now(),
            'duration_ms' => self::since($stepStarted),
        ] + $this->spentAgain($step, $resumed->usage, $costs));

        return $resumed;
    }

    private function fail(Run $run, string $error, array $costs, int $started, string $failure, bool $stored): bool
    {
        return $this->end($run, [
            'status' => RunStatus::FAILED,
            'error' => $error,
            'failure' => $failure,
            'cost_usd' => $costs === [] ? null : array_sum($costs),
            'finished_at' => now(),
            'duration_ms' => self::since($started),
        ], $stored);
    }

    /** How an ending is written: over a row still running when the row is a stored one's, unconditionally when run() made it. */
    private function end(Run $run, array $ending, bool $stored): bool
    {
        if ($stored) {
            return $run->close($ending, RunStatus::RUNNING);
        }

        $run->update($ending);

        return true;
    }

    /**
     * What a step stores of what its node was given, and of its error when it has one. With plexus.redact_steps off
     * (the default) both are kept exactly as they are. On, every string of the input, at any depth, and the error go
     * through the bound Redactor, save a message's `role` and `loaded`, which Plexus writes itself; keys and values that
     * are not text are kept, and an object is taken as it would be stored (its JSON, a whole float's fraction kept). A redactor that throws is reported and fails no run: the step then keeps no input, and its
     * error is masked by the PatternRedactor, or kept as null if that throws too. The run's own columns are never
     * redacted here.
     *
     * @return array{input: ?array, error?: ?string}
     */
    private function stored(array $given, ?string $error = null): array
    {
        $input = $given === [] ? null : $given;
        $errorColumn = fn (?string $value) => $error === null ? [] : ['error' => $value];

        if (! PlexusConfig::redactSteps()) {
            return ['input' => $input] + $errorColumn($error);
        }

        try {
            $redactor = app(Redactor::class);

            return ['input' => $input === null ? null : self::redacted($input, $redactor)] + $errorColumn($error === null ? null : $redactor->redact($error));
        } catch (\Throwable $failure) {
            Reporting::quietly($failure);
        }

        try {
            return ['input' => null] + $errorColumn($error === null ? null : (new PatternRedactor)->redact($error));
        } catch (\Throwable $failure) {
            Reporting::quietly($failure);

            return ['input' => null] + $errorColumn(null);
        }
    }

    /** What Plexus writes itself into a message it records: never a person's text, and read back by the run page. */
    private const OWN_MESSAGE_KEYS = ['role', 'loaded'];

    /**
     * Every string of $value, at any depth, through $redactor; keys and other values kept, an object taken as its JSON.
     * The entries of a `messages` list are messages: their `role` and `loaded` are kept as they are, so the run page
     * still reads the skills an agent kept, whatever the redactor rewrites.
     */
    private static function redacted(array $value, Redactor $redactor, bool $message = false): array
    {
        foreach ($value as $key => $item) {
            if ($message && in_array($key, self::OWN_MESSAGE_KEYS, true)) {
                continue;
            }
            if (is_object($item)) {
                $item = $value[$key] = json_decode(json_encode($item, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
            }
            if (is_string($item)) {
                $value[$key] = $redactor->redact($item);
            } elseif (is_array($item) && $key === 'messages') {
                foreach ($item as $index => $entry) {
                    if (is_object($entry)) {
                        $entry = json_decode(json_encode($entry, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
                    }
                    $item[$index] = is_array($entry) ? self::redacted($entry, $redactor, true) : (is_string($entry) ? $redactor->redact($entry) : $entry);
                }
                $value[$key] = $item;
            } elseif (is_array($item)) {
                $value[$key] = self::redacted($item, $redactor);
            }
        }

        return $value;
    }

    /** Milliseconds since an hrtime(true) reading. */
    private static function since(int $started): int
    {
        return intdiv(hrtime(true) - $started, 1_000_000);
    }

    /**
     * The step's usage columns, and its cost added to the run's.
     *
     * @param  list<float>  $costs
     */
    private function spent(?Usage $usage, array &$costs): array
    {
        $cost = Prices::cost($usage);
        if ($cost !== null) {
            $costs[] = $cost;
        }

        return [
            'provider' => $usage?->provider,
            'model' => $usage?->model,
            'input_tokens' => $usage?->input ?? 0,
            'output_tokens' => $usage?->output ?? 0,
            'cache_read_tokens' => $usage?->cacheRead ?? 0,
            'cache_write_tokens' => $usage?->cacheWrite ?? 0,
            'cost_usd' => $cost,
        ];
    }

    /**
     * What a step completed after its wait stores of what Waits::resume() spent: nothing when it spent nothing, so the
     * step keeps what its node spent before the wait; else this call's tokens and cost added to the step's, with this
     * call's provider and model, and its cost added to the run's.
     *
     * @param  list<float>  $costs
     */
    private function spentAgain(Step $step, ?Usage $usage, array &$costs): array
    {
        if ($usage === null) {
            return [];
        }

        $spent = $this->spent($usage, $costs);
        foreach (['input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens'] as $column) {
            $spent[$column] += (int) $step->{$column};
        }
        if ($step->cost_usd !== null) {
            $spent['cost_usd'] = (float) $step->cost_usd + ($spent['cost_usd'] ?? 0.0);
        }

        return $spent;
    }

    /**
     * Both messages or neither, and neither when either text is blank: a provider refuses an empty text
     * block, so one stored would break every later turn of the thread. The run itself keeps everything.
     */
    private function remember(Thread $thread, Run $run, array $input, array $output): void
    {
        $asked = is_scalar($input['text'] ?? null) ? (string) $input['text'] : '';
        $answered = is_scalar($output['text'] ?? null) ? (string) $output['text'] : '';
        if (trim($asked) === '' || trim($answered) === '') {
            return;
        }

        $thread->messages()->create([
            'run_id' => $run->getKey(),
            'role' => 'user',
            'text' => $asked,
        ]);
        $thread->messages()->create([
            'run_id' => $run->getKey(),
            'role' => 'assistant',
            'text' => $answered,
            'tool_calls' => is_array($output['tool_calls'] ?? null) ? $output['tool_calls'] : null,
        ]);
    }
}
