<?php

namespace NeuroMomentum\Plexus\Engine;

use Carbon\CarbonImmutable;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Jobs\ResumeRun;
use NeuroMomentum\Plexus\Models\Halt;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\FailNode;
use NeuroMomentum\Plexus\Nodes\FailureSettings;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\WaitFor;
use NeuroMomentum\Plexus\Nodes\Waits;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\HaltPlace;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitAnswer;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;

class Interpreter
{
    use DetectsConcurrencyErrors;

    /** The keys a run writes onto its output itself, over whatever the last node put there. */
    public const RUNS_OWN = ['ended_at', 'route'];

    /** The keys of a kept state that are columns of plexus_halts; every other key is its `context`. */
    private const array HALT_COLUMNS = ['place', 'node_id', 'from_step', 'after_step', 'wait_id', 'limit_seconds', 'shown'];

    public function __construct(private readonly Registry $registry) {}

    /**
     * Runs a version from its trigger. A fault inside fails the run, unless its step tries again or is left by `error`;
     * only a failure to write the row or ending is thrown. $deadline is a microtime(true) value. $budgeted: a model
     * call that cannot be priced fails the run. $answers (evaluations only) answers each wait at once.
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
     * Stores a run's row as `running` and plays nothing: the first half of run().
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

    /** The second half of run(): plays a row begin() stored. The run's duration counts from here. */
    public function proceed(Run $run, Version $version, array $input, ?Thread $thread = null, ?float $deadline = null, bool $budgeted = false): Run
    {
        $this->execute($run, $version, $input, $thread, $deadline, $budgeted, hrtime(true), false);

        return $run;
    }

    /**
     * Plays a stored row its caller has taken as running, with the row's input and on $thread. The ending is written by
     * Run::close() only over a row still running: true when it was. False when the run stopped at a wait, or when the
     * row was found closed (by a job's failed(), by plexus:prune), and then only the steps are stored.
     */
    public function play(Run $run, ?float $deadline = null, bool $budgeted = false, ?Thread $thread = null): bool
    {
        $started = hrtime(true);

        return $this->execute($run, null, $run->input ?? [], $thread, $deadline, $budgeted, $started, true);
    }

    /**
     * The first play of run() and play(), through the loop walk() shares with resume(). $stored: the ending is written
     * only over a row still running, where run() ends its own row unconditionally. False for a run that waits.
     * The run holds the answer, since run() and proceed() give back the run alone.
     */
    private function execute(Run $run, ?Version $version, array $input, ?Thread $thread, ?float $deadline, bool $budgeted, int $started, bool $stored, ?CaseAnswers $answers = null): bool
    {
        return $run->endedByItsPlay = app(Playing::class)->during($run, function () use ($run, $version, $input, $thread, $deadline, $budgeted, $started, $stored, $answers): bool {
            $costs = [];

            try {
                // A stored row's version is read here: the row may be gone, and a play never throws.
                $version ??= $run->version;
                $graph = $version->graph($this->registry);
                $context = new RunContext($input);
                $context->thread = $thread;
                $context->version = $version;
                $context->deadline = $deadline;
                $context->answers = $answers;
                $max = app(Options::class)->maxSteps();

                return $this->walk($run, $graph, $context, $graph->trigger()['id'], 0, [], [], null, $costs, $max, $input, $thread, $deadline, $budgeted, $started, $stored, $answers);
            } catch (\Throwable $error) {
                return $this->fail($run, $error::class.': '.$error->getMessage(), $costs, $started, RunFailure::NODE, $stored);
            }
        });
    }

    /**
     * Plays on a run its caller has claimed after a wait (the run `running`, the wait's `resumed_at` set), from the
     * wait's snapshot, which is cleared. The node's Waits::resume() is given the answer, and its outcome completes the
     * open step. True when the ending was written; false when the row was found closed or the run waits again.
     */
    public function resume(Run $run, Wait $wait, ?float $deadline = null, bool $budgeted = false): bool
    {
        return app(Playing::class)->during($run, function () use ($run, $wait, $deadline, $budgeted): bool {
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

                if (! is_array($snapshot)) {
                    return $this->failStep($run, $step, null, $costs, $started, $stepStarted, "The wait {$wait->getKey()} holds no snapshot to go on from.");
                }
                if ($wait->due_at === null) {
                    return $this->failStep($run, $step, null, $costs, $started, $stepStarted, "The wait {$wait->getKey()} holds no time it was due.");
                }

                return $this->takeAnswer($run, $step, $wait, self::answerState($wait), $costs, $started, $stepStarted, null, $deadline, $budgeted);
            } catch (\Throwable $error) {
                // The fault may have come before the snapshot was cleared, or from its clearing.
                try {
                    $this->clearSnapshot($wait);
                } catch (\Throwable $clearing) {
                    Reporting::quietly($clearing);
                }

                return $this->failAtOpenStep($run, $wait->step, $error, $costs, $started, $stepStarted);
            }
        });
    }

    /**
     * Plays on a run its caller has taken as running, from the state $halt still holds. True when the ending was
     * written; false when the row was found closed or the run waits again.
     */
    public function goOn(Run $run, Halt $halt, ?Thread $thread, ?float $deadline, bool $budgeted): bool
    {
        if ($halt->place === HaltPlace::START) {
            return $this->play($run, $deadline, $budgeted, $thread);
        }

        return app(Playing::class)->during($run, function () use ($run, $halt, $thread, $deadline, $budgeted): bool {
            $kept = $halt->context;
            // The run's duration and cost count on from what was kept.
            $started = hrtime(true) - (int) ($kept['played_ms'] ?? 0) * 1_000_000;
            $costs = $kept['costs'] ?? [];
            $stepStarted = hrtime(true);
            // The step row opened for an answer, which a fault has to close.
            $open = null;

            try {
                if (! in_array($halt->place, [HaltPlace::STEP, HaltPlace::ANSWER], true)) {
                    throw new \LogicException("A run cannot be played on from the place {$halt->place}.");
                }
                $version = $run->version;
                $graph = $version->graph($this->registry);
                $max = app(Options::class)->maxSteps();
                $handled = $kept['handled'] ?? null;

                if ($halt->place === HaltPlace::STEP) {
                    $context = self::restored($kept['data'], $version, $thread, $deadline);

                    return $this->walk($run, $graph, $context, $halt->node_id, $halt->after_step, $kept['route'], [], null, $costs, $max, $run->input ?? [], $thread, $deadline, $budgeted, $started, true, handled: $handled);
                }

                $at = self::state(HaltPlace::ANSWER, $halt->node_id, $kept['data'], $kept['route'], $handled) + ['from_step' => $halt->from_step, 'wait_id' => $halt->wait_id];
                $over = self::over($halt->after_step, $max, $deadline);
                if ($over !== null) {
                    return $this->fail($run, $over, $costs, $started, RunFailure::LIMIT, true, $at + ['after_step' => $halt->after_step]);
                }
                $wait = Wait::query()->useWritePdo()->findOrFail($halt->wait_id);
                $node = $graph->node($halt->node_id);
                $given = $run->steps()->useWritePdo()->where('sequence', $halt->from_step)->firstOrFail()->input;

                $stepStarted = hrtime(true);
                $step = $run->openStep($halt->after_step + 1, $halt->node_id, $node['type'], ['input' => $given]);
                $open = $step->sequence;

                return $this->takeAnswer($run, $step, $wait, $at, $costs, $started, $stepStarted, $thread, $deadline, $budgeted);
            } catch (\Throwable $error) {
                return $this->failAtOpenStep($run, $open, $error, $costs, $started, $stepStarted);
            }
        });
    }

    /**
     * Gives the wait's answer to its node with $step as the open step, and walks on from that step's number. A fault
     * is the caller's to catch, and to close $step.
     *
     * @param  array<string, mixed>  $at  the state at this step: `data`, `route`, `handled`, and where its wait is
     * @param  list<float>  $costs
     */
    private function takeAnswer(Run $run, Step $step, Wait $wait, #[\SensitiveParameter] array $at, array &$costs, int $started, int $stepStarted, ?Thread $thread, ?float $deadline, bool $budgeted): bool
    {
        // A failure from here on is this step's.
        $at = ['from_step' => $step->sequence] + $at;
        $version = $run->version;
        $graph = $version->graph($this->registry);
        $node = $graph->node($wait->node_id);
        $type = $this->registry->nodeType($node['type']);
        // By reference: where the step's write throws, the caller's $costs still hold what the answer spent.
        $failed = function (string $message, string $failure = RunFailure::NODE, ?Usage $usage = null) use ($run, $step, $at, $started, $stepStarted, &$costs): bool {
            return $this->failStep($run, $step, $at, $costs, $started, $stepStarted, $message, $failure, $usage);
        };

        if (! $type instanceof Waits) {
            return $failed("The node {$wait->node_id} is no longer of a type that waits.");
        }

        $context = self::restored($at['data'], $version, $thread, $deadline);
        $context->nodeId = $wait->node_id;
        $max = app(Options::class)->maxSteps();
        $answer = new Answer(
            $wait->answer,
            $wait->note,
            $wait->answered_by,
            $wait->answered_at === null ? null : CarbonImmutable::instance($wait->answered_at),
            $wait->round,
            CarbonImmutable::instance($wait->due_at),
        );

        $failedBefore = $run->failedSteps();
        // The step holds its input from before the wait.
        $outcome = $this->completed($run, $step, $type, $node['config'], $context, $answer, $budgeted, true, null, $stepStarted, $costs);
        if (is_array($outcome)) {
            return $failed(...$outcome);
        }

        $context->put($wait->node_id, $outcome->output);
        $route = $at['route'];
        $handled = $at['handled'] ?? null;
        // A step left by `error` holds its failure.
        if ($step->failure !== null && $this->canEndOnPurpose($graph)) {
            $handled = self::held($at, $costs, $started, $failedBefore);
        }
        $route[] = ['node' => $wait->node_id, 'port' => $outcome->port];

        return $this->walk($run, $graph, $context, $graph->next($wait->node_id, $outcome->port), $step->sequence, $route, $outcome->output, $wait->node_id, $costs, $max, $run->input ?? [], $thread, $deadline, $budgeted, $started, true, handled: $handled);
    }

    /**
     * Closes the open step as failed by its own fault and ends the run at it, keeping $at; null keeps none.
     *
     * @param  array<string, mixed>|null  $at
     * @param  list<float>  $costs
     */
    private function failStep(Run $run, Step $step, #[\SensitiveParameter] ?array $at, array &$costs, int $started, int $stepStarted, string $message, string $failure = RunFailure::NODE, ?Usage $usage = null): bool
    {
        $step->update(['error' => $this->stored([], $message)['error']] + Step::failedEnding($failure, self::since($stepStarted)) + $this->spentAgain($step, $usage, $costs));

        return $this->fail($run, $message, $costs, $started, $failure, true, $at === null ? null : $at + ['after_step' => $step->sequence]);
    }

    /**
     * Ends a run taken on for a fault of the runner, which keeps no state. A step still open at $sequence is closed
     * as failed, so a failed run holds no open step; null where none was opened.
     *
     * @param  list<float>  $costs
     */
    private function failAtOpenStep(Run $run, ?int $sequence, \Throwable $error, array $costs, int $started, int $stepStarted): bool
    {
        $message = $error::class.': '.$error->getMessage();
        if ($sequence !== null) {
            $this->closeStep($run->getKey(), $sequence, $message, RunFailure::NODE, self::since($stepStarted));
        }

        return $this->fail($run, $message, $costs, $started, RunFailure::NODE, true);
    }

    /**
     * Closes as failed the step a run left open at this wait, in one conditional update over a step still open, so a
     * completed step is never overwritten. Its time is $ms, else the snapshot's step_ms. A failed write is reported;
     * with $quietly false it is thrown, for a caller whose transaction must undo the ending with it.
     *
     * @internal for the package's own endings of a run that waits or was taken on after a wait.
     */
    public function closeWaitingStep(Wait $wait, string $error, string $failure, ?int $ms = null, bool $quietly = true): void
    {
        $ms ??= is_array($wait->context) && isset($wait->context['step_ms']) ? (int) $wait->context['step_ms'] : null;
        $this->closeStep($wait->run_id, $wait->step, $error, $failure, $ms, $quietly);
    }

    /** closeWaitingStep(), for a run's step by its number, whatever wait it has. */
    private function closeStep(int|string $run, int $sequence, string $error, string $failure, ?int $ms, bool $quietly = true): void
    {
        // By query: a model held may still carry what a completion that failed gave it.
        $close = fn () => Step::query()
            ->where('run_id', $run)
            ->where('sequence', $sequence)
            ->whereNull('finished_at')
            ->update(['error' => $this->stored([], $error)['error']] + Step::failedEnding($failure, $ms));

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
     * Clears the wait's snapshot when its run stops waiting, in one update over a wait that still holds it. With
     * plexus.redact_steps on, its `shown` is redacted by the same update, so once: it is read as written only while the
     * run waits. The id of a called run is kept.
     *
     * @internal for the package's own endings of a run that waits or was taken on after a wait.
     */
    public function clearSnapshot(Wait $wait): void
    {
        $cleared = ['context' => null];
        if ($wait->shown !== null && $wait->kind !== WaitKind::RUN && PlexusConfig::redactSteps()) {
            $cleared['shown'] = $this->stored([], $wait->shown)['error'];
        }

        Wait::query()->whereKey($wait->getKey())->whereNotNull('context')->update($cleared);
    }

    /**
     * The loop of a play: steps from $current until the run ends, fails or stops at a wait (see wait()). $max is the
     * steps the whole run may take. A fault while writing a step or the ending is let out to the caller, which fails
     * the run with what $costs holds by then. A step that is tried again is a step of its own, under the same limits.
     *
     * @param  list<array{node: string, port: string}>  $route
     * @param  list<float>  $costs
     * @param  array<string, mixed>|null  $handled  the state of the last step whose failure was handled, held beside the
     *                                              context so no template reads it
     */
    private function walk(Run $run, Graph $graph, RunContext $context, ?string $current, int $sequence, array $route, array $output, ?string $endedAt, array &$costs, int $max, array $input, ?Thread $thread, ?float $deadline, bool $budgeted, int $started, bool $stored, ?CaseAnswers $answers = null, #[\SensitiveParameter] ?array $handled = null): bool
    {
        $holds = $this->canEndOnPurpose($graph);
        // How many times the node at $current has been tried again in this visit.
        $tried = 0;
        while ($current !== null) {
            $over = self::over($sequence, $max, $deadline);
            if ($over !== null) {
                $next = self::state(HaltPlace::STEP, $current, $context->all(), $route, $handled) + ['from_step' => null, 'after_step' => $sequence];

                return $this->fail($run, $over, $costs, $started, RunFailure::LIMIT, $stored, $next);
            }

            $node = $graph->node($current);
            $type = $this->registry->nodeType($node['type']);
            $step = $run->openStep(++$sequence, $current, $node['type']);

            $context->nodeId = $current;
            $context->taken();
            $stepStarted = hrtime(true);

            $config = FailureSettings::without($node['config']);
            $data = $context->all();
            // Where a failure of this step leaves the run to go on from.
            $here = self::state(HaltPlace::STEP, $current, $data, $route, $handled) + ['from_step' => $sequence];
            $thrown = null;

            try {
                $outcome = $type->run($config, $context);
            } catch (\Throwable $error) {
                $thrown = $error;
            }

            if ($thrown !== null) {
                [$message, $failure, $usage] = self::thrown($thrown);
                // Under a budget a call that cannot be priced ends the run: going on would spend what the budget cannot see.
                $goesOn = ! ($budgeted && self::unpriced($usage));
                $again = $goesOn && $tried < FailureSettings::tries($type, $node['config']) && self::mayPass($type, $thrown);

                if ($again || ! $goesOn || ! FailureSettings::leaves($type, $node['config'])) {
                    $step->update($this->stored($context->taken(), $message) + Step::failedEnding($failure, self::since($stepStarted)) + $this->spent($usage, $costs));
                    if (! $again) {
                        return $this->fail($run, $message, $costs, $started, $failure, $stored, $here + ['after_step' => $sequence]);
                    }
                    $tried++;
                    $context->rewind($data);

                    continue;
                }
                $failedBefore = $run->failedSteps();
                $outcome = $this->handled($run, $stored, $step, $context, $data, $thrown, $message, $failure, $context->taken(), ['duration_ms' => self::since($stepStarted)] + $this->spent($usage, $costs));
                if ($holds) {
                    $handled = self::held($here, $costs, $started, $failedBefore);
                }
            } elseif ($budgeted && self::unpriced($outcome->usage)) {
                $message = self::notPriced($outcome->usage);
                $step->update($this->stored($context->taken(), $message) + Step::failedEnding(RunFailure::NODE, self::since($stepStarted)) + $this->spent($outcome->usage, $costs));

                return $this->fail($run, $message, $costs, $started, RunFailure::NODE, $stored, $here + ['after_step' => $sequence]);
            } elseif ($outcome->wait !== null) {
                // Only an evaluation's wait goes on, answered at once from its case, its step completed by wait().
                $outcome = $this->wait($run, $step, $node, $context, $outcome, $here, $route, $costs, $started, $stepStarted, $thread !== null, $stored, $answers);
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

            if ($type instanceof FailNode) {
                // The run can go on from the failure that led here; with none, the row names the step that ended it.
                $ended = $handled ?? ['place' => HaltPlace::NONE, 'node_id' => $current];

                return $this->fail($run, $outcome->output['message'], $costs, $started, RunFailure::ENDED, $stored, $ended + ['after_step' => $sequence]);
            }

            $context->put($current, $outcome->output);
            $output = $outcome->output;
            $endedAt = $current;
            $route[] = ['node' => $current, 'port' => $outcome->port];
            $current = $graph->next($current, $outcome->port);
            $tried = 0;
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

    /** Why a run whose last step is $sequence may take no other, or null. */
    private static function over(int $sequence, int $max, ?float $deadline): ?string
    {
        return match (true) {
            $sequence >= $max => "The run did not end within {$max} steps.",
            $deadline !== null && microtime(true) >= $deadline => 'The run did not end in time.',
            default => null,
        };
    }

    /** The context of a run taken on again, over the data it held. */
    private static function restored(array $data, Version $version, ?Thread $thread, ?float $deadline): RunContext
    {
        $context = RunContext::restore($data);
        $context->version = $version;
        $context->thread = $thread;
        $context->deadline = $deadline;

        return $context;
    }

    /**
     * Stops the run at a node that waits: the wait and the status `waiting` are written in one transaction over a row
     * still running, and false is returned, as it is for a row found closed. On a thread, or with no queue, no Waits
     * type or no waits' table, the run fails and fail()'s answer is returned; with $answers, answered()'s.
     *
     * @param  array{type: string, config: array}  $node
     * @param  array<string, mixed>  $here  the state to go on from where this step fails
     * @param  list<array{node: string, port: string}>  $route
     * @param  list<float>  $costs
     */
    private function wait(Run $run, Step $step, array $node, RunContext $context, Outcome $outcome, #[\SensitiveParameter] array $here, array $route, array &$costs, int $started, int $stepStarted, bool $onAThread, bool $stored, ?CaseAnswers $answers): bool|Outcome
    {
        if ($answers !== null) {
            return $this->answered($run, $step, $node, $context, $outcome, $answers, $costs, $started, $stepStarted, $stored);
        }

        $type = $node['type'];
        $refused = match (true) {
            $onAThread => [RunFailure::NODE, Wait::ON_A_THREAD],
            ! Worker::works(ResumeRun::class) => [RunFailure::QUEUE, Wait::NO_QUEUE],
            ! $this->registry->nodeType($type) instanceof Waits => [RunFailure::NODE, "A node of type {$type} cannot wait: it does not implement Waits."],
            ! Wait::migrated() => [RunFailure::NODE, Wait::NOT_MIGRATED],
            default => null,
        };
        if ($refused !== null) {
            $this->stopCalled($run, $outcome->wait);
            [$failure, $message] = $refused;
            $step->update($this->stored($context->taken(), $message) + Step::failedEnding($failure, self::since($stepStarted)) + $this->spent($outcome->usage, $costs));

            return $this->fail($run, $message, $costs, $started, $failure, $stored, $here + ['after_step' => $step->sequence]);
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
        ] + array_intersect_key($here, ['handled' => true]);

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
            $this->stopCalled($run, $outcome->wait);
            // The rollback undid the rows but not the models: put both back as stored, so every column is written again.
            $run->setRawAttributes($runBefore, true);
            $step->setRawAttributes($stepBefore, true);
            $message = $error::class.': '.$error->getMessage();
            $step->update($this->stored($given, $message) + Step::failedEnding(RunFailure::NODE, self::since($stepStarted)) + $spent);

            return $this->fail($run, $message, $costs, $started, RunFailure::NODE, $stored, $here + ['after_step' => $step->sequence]);
        }

        if ($foundClosed) {
            $this->stopCalled($run, $outcome->wait);
            // The step is closed all the same, as each step of a play that finds its row closed is: what its node was
            // given and spent, and no port. Outside the transaction, which is rolled back already: a write that fails
            // is let out as any step's is, and nothing rolls back twice.
            $step->update($this->stored($given) + ['finished_at' => now(), 'duration_ms' => self::since($stepStarted)] + $spent);

            return false;
        }

        $this->raiseWaiting($run, $wait);

        return false;
    }

    /**
     * Raises RunWaiting for a wait just stored.
     *
     * @internal for the package's own putting of a run to wait.
     */
    public function raiseWaiting(Run $run, Wait $wait): void
    {
        // Inside a transaction of the host's the event waits for its commit. Only a listener run at once, with no
        // transaction open, is caught here, and reported: the run is stored waiting, and nothing of it is to be undone.
        // Inside a host's transaction a listener that throws does so at the host's commit.
        try {
            DB::connection($run->getConnectionName())->afterCommit(fn () => app(Playing::class)->during($run, fn () => event(new RunWaiting($run, $wait))));
        } catch (\Throwable $listener) {
            Reporting::quietly($listener);
        }
    }

    /** Stops the run this wait was for, since $run does not wait for its end; a fault is reported. Another kind has none. */
    private function stopCalled(Run $run, WaitFor $wait): void
    {
        if ($wait->kind !== WaitKind::RUN) {
            return;
        }

        try {
            app(WaitingRuns::class)->stopCalled((int) $wait->shown, "run {$run->getKey()}");
        } catch (\Throwable $error) {
            Reporting::quietly($error);
        }
    }

    /**
     * An evaluation's wait, answered at once and not stored: `passed` for a time, the case's next answer for a person; a
     * wait for a run fails the run. Returns the outcome of resume(), or that of its failure left by `error`, or, when
     * the run failed there, whether its ending was written.
     *
     * @param  array{type: string, config: array}  $node
     * @param  list<float>  $costs
     */
    private function answered(Run $run, Step $step, array $node, RunContext $context, Outcome $outcome, CaseAnswers $answers, array &$costs, int $started, int $stepStarted, bool $stored): bool|Outcome
    {
        $given = $context->taken();
        // What the node spent before its wait, counted once and held on the step, so the going on adds to it.
        $step->fill($this->spent($outcome->usage, $costs));
        $failed = function (string $message, string $failure = RunFailure::NODE, ?Usage $usage = null) use ($run, $step, $given, $started, $stepStarted, $stored, &$costs): bool {
            $step->update($this->stored($given, $message) + Step::failedEnding($failure, self::since($stepStarted)) + $this->spentAgain($step, $usage, $costs));

            return $this->fail($run, $message, $costs, $started, $failure, $stored);
        };

        $type = $this->registry->nodeType($node['type']);
        if (! $type instanceof Waits) {
            return $failed("A node of type {$node['type']} cannot wait: it does not implement Waits.");
        }

        if ($outcome->wait->kind === WaitKind::RUN) {
            return $failed('A case cannot answer a wait for a run.');
        }

        $answer = $outcome->wait->kind === WaitKind::TIME ? ['answer' => WaitAnswer::PASSED, 'note' => null] : $answers->next($step->node_id);
        if ($answer === null) {
            return $failed(CaseAnswers::noneLeft($step->node_id));
        }

        $round = (int) $context->get("waits.{$step->node_id}", 0) + 1;
        $context->set("waits.{$step->node_id}", $round);

        $answer = new Answer($answer['answer'], $answer['note'], null, CarbonImmutable::now(), $round, $outcome->wait->until);
        // No evaluation is played under a budget.
        $resumed = $this->completed($run, $step, $type, $node['config'], $context, $answer, false, $stored, $given, $stepStarted, $costs);

        return is_array($resumed) ? $failed(...$resumed) : $resumed;
    }

    /**
     * Asks a type's Waits::resume() and closes its step where the run goes on: as completed, or as left by `error`.
     * An array refuses, with the step still open: the message, the failure and the usage. A null $given keeps the
     * input the step holds; $whileRunning is handled()'s.
     *
     * @param  list<float>  $costs
     * @return Outcome|array{string, string, ?Usage}
     */
    private function completed(Run $run, Step $step, Waits $type, array $config, RunContext $context, Answer $answer, bool $budgeted, bool $whileRunning, ?array $given, int $stepStarted, array &$costs): Outcome|array
    {
        $data = $context->all();

        try {
            $outcome = $type->resume(FailureSettings::without($config), $context, $answer);
        } catch (\Throwable $error) {
            [$message, $failure, $usage] = self::thrown($error);
            if (! FailureSettings::leaves($type, $config) || ($budgeted && self::unpriced($usage))) {
                return [$message, $failure, $usage];
            }

            return $this->handled($run, $whileRunning, $step, $context, $data, $error, $message, $failure, $given, ['duration_ms' => self::since($stepStarted)] + $this->spentAgain($step, $usage, $costs));
        }

        if ($budgeted && self::unpriced($outcome->usage)) {
            return [self::notPriced($outcome->usage), RunFailure::NODE, $outcome->usage];
        }
        if ($outcome->wait !== null) {
            return ['A node cannot wait again as it goes on.', RunFailure::NODE, $outcome->usage];
        }

        $step->update(($given === null ? [] : $this->stored($given)) + [
            'port' => $outcome->port,
            'output' => $outcome->output,
            'finished_at' => now(),
            'duration_ms' => self::since($stepStarted),
        ] + $this->spentAgain($step, $outcome->usage, $costs));

        return $outcome;
    }

    /**
     * Closes a failed step the run goes on from, left by `error`, over the context's $data from before the call. The
     * outcome given back holds what failed. A null $given keeps the input the step holds. The run counts it; with
     * $whileRunning, for a stored row, only while it runs, as its ending is written.
     */
    private function handled(Run $run, bool $whileRunning, Step $step, RunContext $context, array $data, \Throwable $error, string $message, string $failure, ?array $given, array $columns): Outcome
    {
        $context->rewind($data);
        $stored = $this->stored($given ?? [], $message);
        if ($given === null) {
            unset($stored['input']);
        }
        $step->update($stored + ['port' => FailureSettings::PORT, 'output' => null] + Step::failedEnding($failure, null) + $columns);
        $run->countFailedStep($whileRunning);

        return new Outcome(FailureSettings::PORT, ['failure' => $failure, 'error' => $error->getMessage() === '' ? $error::class : $error->getMessage()]);
    }

    /**
     * What a type's own throw says of its step. A model call that failed may still have been billed, and budgets must
     * see what it spent.
     *
     * @return array{string, string, ?Usage} the message as stored, the failure, the usage
     */
    private static function thrown(\Throwable $error): array
    {
        $message = $error::class.': '.$error->getMessage();

        return $error instanceof AgentFailed ? [$message, $error->kind, $error->usage] : [$message, RunFailure::NODE, null];
    }

    /** Whether a call was made that no price in the config covers. */
    private static function unpriced(?Usage $usage): bool
    {
        return $usage !== null && Prices::cost($usage) === null;
    }

    private static function notPriced(Usage $usage): string
    {
        return "A model call could not be priced: {$usage->model}.";
    }

    /** Whether another try may pass: a model's provider or structure failure, or anything a type that calls no model threw. */
    private static function mayPass(NodeType $type, \Throwable $error): bool
    {
        return ! $type->callsModel() || ($error instanceof AgentFailed && $error->kind !== 'size');
    }

    /**
     * Writes a failed ending and, with it, the state to go on from; null keeps none.
     *
     * @param  list<float>  $costs
     * @param  array<string, mixed>|null  $state  see keep(); its costs and time are added here
     */
    private function fail(Run $run, string $error, array $costs, int $started, string $failure, bool $stored, #[\SensitiveParameter] ?array $state = null): bool
    {
        $played = self::since($started);
        $ending = Run::failedEnding($failure, $error) + [
            'cost_usd' => $costs === [] ? null : array_sum($costs),
            'duration_ms' => $played,
        ];

        if ($state !== null && $state['place'] !== HaltPlace::NONE) {
            $state = ['costs' => $costs, 'played_ms' => $played] + $state;
        }

        return $this->endKeeping($run, fn (): bool => $this->end($run, $ending, $stored), $state ?? ['place' => HaltPlace::NONE]);
    }

    /**
     * The ending $end writes, answering whether it did, and its row in one transaction. A state that cannot be stored
     * gives way to a row with no state, and that to the ending alone, so no ending is lost for its state.
     *
     * @internal for the package's own endings of a run that failed.
     *
     * @param  \Closure(): bool  $end
     * @param  array<string, mixed>  $state  see keep()
     */
    public function endKeeping(Run $run, \Closure $end, #[\SensitiveParameter] array $state): bool
    {
        $connection = DB::connection($run->getConnectionName());
        $level = $connection->transactionLevel();
        // A transaction the database ended at an earlier statement takes no savepoint: the ending is written alone.
        if (! $this->keeps($run) || OpenTransactions::endedByTheDatabase($connection, $level)) {
            return $end();
        }
        if ($state['place'] !== HaltPlace::NONE) {
            // A state that holds a count of its own was taken before a later failure was counted: the count stays.
            $state += ['failed_steps' => $run->failedSteps()];
        }

        $before = $run->getAttributes();
        // A state of no place is written again as it is: it names the step that ended the run.
        $bare = $state['place'] === HaltPlace::NONE ? $state : ['place' => HaltPlace::NONE] + array_intersect_key($state, ['after_step' => true]);

        foreach ([$state, $bare] as $attempt => $kept) {
            try {
                return $connection->transaction(function () use ($run, $end, $kept): bool {
                    $written = $end();
                    if ($written) {
                        $this->writeHalt($run, $kept);
                    }

                    return $written;
                });
            } catch (\Throwable $error) {
                // The rollback undid the row but not the model: put it back as stored, so every column is written again.
                $run->setRawAttributes($before, true);
                if ($attempt === 0) {
                    // The transaction's own fault may quote a statement, and one of them holds the state.
                    Reporting::quietly(Reporting::withoutValues($error));
                }
                // With the caller's transaction gone, a second writing's savepoint would leave the level wrong.
                if (OpenTransactions::endedByTheDatabase($connection, $level)) {
                    break;
                }
            }
        }

        return $end();
    }

    /**
     * Writes the row of a run's ending, once the run holds it: the column keys of $state into their columns, the rest
     * into `context`, `after_step` being the run's last step where the state names none. An evaluation's run keeps no
     * row, nor does any run on a host without the table. A write that fails is thrown.
     *
     * @internal for the package's own endings of a run that failed or was stopped.
     *
     * @param  array<string, mixed>  $state
     */
    public function keep(Run $run, #[\SensitiveParameter] array $state): void
    {
        $this->withoutState(fn () => $this->writeHalt($run, $state));
    }

    /**
     * Calls $write, which stores a kept state or a part of it. A fault is thrown without what it was to hold.
     *
     * @internal for the package's own writes of a kept state.
     *
     * @template T
     *
     * @param  \Closure(): T  $write
     * @return T
     */
    public function withoutState(\Closure $write): mixed
    {
        try {
            return $write();
        } catch (\Throwable $error) {
            // A deadlock or a lock timeout keeps the driver's words and code, by which the application's transaction()
            // tries again. The driver's words hold no values; the statement's hold the state, and the trace its arguments.
            $driver = $error->getPrevious();
            if ($driver !== null && $this->causedByConcurrencyError($driver)) {
                throw self::saidAgain($driver);
            }
            // A statement's values hold the state, which no Redactor has seen: none leaves with the fault.
            throw Reporting::withoutValues($error);
        }
    }

    /** The driver's fault anew: its words and its code, with a trace and a previous that hold nothing of the write. */
    private static function saidAgain(#[\SensitiveParameter] \Throwable $driver): \PDOException
    {
        return new class($driver->getMessage(), $driver->getCode()) extends \PDOException
        {
            public function __construct(string $message, int|string $code)
            {
                parent::__construct($message);
                // A SQLSTATE is a string, which the constructor does not take.
                $this->code = $code;
            }
        };
    }

    /**
     * keep() with the fault as the database gave it, by whose words Laravel tells a deadlock: for a caller that
     * catches it and strips what it reports.
     *
     * @param  array<string, mixed>  $state
     */
    private function writeHalt(Run $run, #[\SensitiveParameter] array $state): void
    {
        if (! $this->keeps($run)) {
            return;
        }

        $columns = array_intersect_key($state, array_flip(self::HALT_COLUMNS));
        $context = array_diff_key($state, $columns);

        Halt::create($columns + [
            'run_id' => $run->getKey(),
            'flow_id' => $run->flow_id,
            'failure' => $run->failure,
            'halted_at' => $run->finished_at,
            'after_step' => (int) ($columns['after_step'] ?? $run->steps()->max('sequence')),
            'context' => $context === [] ? null : $context,
        ]);
    }

    /** Whether an ending of this run keeps a row. */
    private function keeps(Run $run): bool
    {
        return $run->triggered_by !== StartedBy::EVALUATION && Halt::migrated();
    }

    /**
     * A state to go on from at a node: the context's data and the route as they were before it.
     *
     * @param  list<array{node: string, port: string}>  $route
     * @param  array<string, mixed>|null  $handled
     * @return array{place: string, node_id: string, data: array, route: list<array{node: string, port: string}>, handled?: array}
     */
    private static function state(string $place, string $node, array $data, array $route, ?array $handled): array
    {
        return ['place' => $place, 'node_id' => $node, 'data' => $data, 'route' => $route] + ($handled === null ? [] : ['handled' => $handled]);
    }

    /**
     * The state of a run that fails at the step its wait's answer was given to: the wait's snapshot, unredacted, and
     * where it goes on. Null for a damaged wait, which has nothing to go on from.
     *
     * @internal for the package's own endings of a run taken on after a wait.
     *
     * @return array<string, mixed>|null
     */
    public static function answerState(Wait $wait): ?array
    {
        if (! is_array($wait->context) || $wait->due_at === null) {
            return null;
        }

        return ['place' => HaltPlace::ANSWER, 'node_id' => $wait->node_id, 'from_step' => $wait->step, 'wait_id' => $wait->getKey()] + $wait->context;
    }

    /**
     * The state of a step whose failure was handled, as it is held for the ending: with the costs and time so far, and
     * the count of failed steps before this one.
     *
     * @param  list<float>  $costs
     */
    private static function held(#[\SensitiveParameter] array $state, array $costs, int $started, int $failedSteps): array
    {
        return ['costs' => $costs, 'played_ms' => self::since($started), 'failed_steps' => $failedSteps] + $state;
    }

    /** Whether the graph has a step of the type fail: only such a run can use the state of a handled failure. */
    private function canEndOnPurpose(Graph $graph): bool
    {
        foreach ($graph->nodes() as $node) {
            if ($this->registry->nodeType($node['type']) instanceof FailNode) {
                return true;
            }
        }

        return false;
    }

    /**
     * Writes an ending over a row still running for a stored row, and for one run() made whatever its status. A play
     * writes none over a run sent on since it began.
     */
    private function end(Run $run, array $ending, bool $stored): bool
    {
        if ($stored) {
            return $run->closeUnlessResumedSince($ending, RunStatus::RUNNING);
        }
        // Only a run old enough to have been closed as abandoned can have been sent on. Its row is read without naming
        // the column, and written by the model, whose events a host hears.
        if ($run->pastAbandonedMinutes()) {
            $row = Run::query()->useWritePdo()->lockForUpdate()->find($run->getKey());
            if (($row?->getAttributes()['resumed_at'] ?? null) !== null) {
                $run->setRawAttributes($row->getAttributes(), true);

                return false;
            }
        }

        $run->update($ending);

        return true;
    }

    /**
     * What a step stores of its input and error. With plexus.redact_steps on, every string of both goes through the
     * bound Redactor; the run's own columns, its error too, are never redacted. A Redactor that throws fails no run:
     * the step keeps no input, and its error is masked by the PatternRedactor, or null if that throws too.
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
     * Every string of $value, at any depth, through $redactor; an object is taken as its JSON. The entries of a
     * `messages` list keep their `role` and `loaded`, which the run page reads whatever the redactor rewrites.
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
     * @param  list<float>  $costs
     */
    private function spent(?Usage $usage, array &$costs): array
    {
        $columns = Prices::columns($usage);
        if ($columns['cost_usd'] !== null) {
            $costs[] = $columns['cost_usd'];
        }

        return $columns;
    }

    /**
     * What a step completed after its wait stores of what Waits::resume() spent: nothing when it spent nothing; else
     * this call's tokens and cost added to the step's, and its cost added to the run's.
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
        $unpriced = fn (?string $model, mixed $cost) => $model !== null && $cost === null;
        if ($unpriced($step->model, $step->cost_usd) || $unpriced($spent['model'], $spent['cost_usd'])) {
            $spent['cost_usd'] = null;
        } elseif ($step->cost_usd !== null) {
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
