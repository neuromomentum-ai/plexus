<?php

namespace NeuroMomentum\Plexus\Engine;

use Illuminate\Support\Facades\DB;
use NeuroMomentum\Plexus\Exceptions\AgentFailed;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Redaction\PatternRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;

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
     *
     * @throws \InvalidArgumentException for an evaluation's run on a thread no evaluation made, before anything is stored
     */
    public function run(Version $version, array $input, ?Thread $thread = null, string $trigger = StartedBy::MANUAL, ?float $deadline = null, array $attributes = [], bool $budgeted = false): Run
    {
        $started = hrtime(true);
        $run = $this->begin($version, $input, $thread, $trigger, $attributes);

        $this->execute($run, $version, $input, $thread, $deadline, $budgeted, $started, false);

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
     * of the ending is stored, only the steps, each as it was taken. $deadline and $budgeted are as run() has them.
     */
    public function play(Run $run, ?float $deadline = null, bool $budgeted = false): bool
    {
        $started = hrtime(true);

        return $this->execute($run, null, $run->input ?? [], null, $deadline, $budgeted, $started, true);
    }

    /**
     * The loop of run() and play(), written once. $stored is a stored row's play: its ending is written over a row
     * still running, where run() ends its own row unconditionally. Answers whether the ending was written.
     */
    private function execute(Run $run, ?Version $version, array $input, ?Thread $thread, ?float $deadline, bool $budgeted, int $started, bool $stored): bool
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
            $output = [];
            $endedAt = null;
            $route = [];
            $current = $graph->trigger()['id'];
            $sequence = 0;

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

                $step->update($this->stored($context->taken()) + [
                    'port' => $outcome->port,
                    'output' => $outcome->output,
                    'finished_at' => now(),
                    'duration_ms' => self::since($stepStarted),
                ] + $this->spent($outcome->usage, $costs));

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
        } catch (\Throwable $error) {
            return $this->fail($run, $error::class.': '.$error->getMessage(), $costs, $started, RunFailure::NODE, $stored);
        }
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
            self::tell($failure);
        }

        try {
            return ['input' => null] + $errorColumn($error === null ? null : (new PatternRedactor)->redact($error));
        } catch (\Throwable $failure) {
            self::tell($failure);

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

    /** Reports a redactor's failure; a report that throws is let go, so the run goes on. */
    private static function tell(\Throwable $failure): void
    {
        try {
            report($failure);
        } catch (\Throwable) {
        }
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
