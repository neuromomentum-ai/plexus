<?php

namespace NeuroMomentum\Plexus\Tools;

use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Mail\Cut;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Step;
use NeuroMomentum\Plexus\Models\ToolCall;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\Reporting;
use Throwable;
use WeakMap;

/** The steps being played and the calls of tools they made. Scoped, as Playing is. */
final class ToolCalls
{
    /** @var WeakMap<Run, Step> the step each run being played has open */
    private WeakMap $open;

    /** @var array<string, int> the calls counted in this process, by run and tool */
    private array $counted = [];

    /** @var array<int, int> how many calls each step has, by its id */
    private array $positions = [];

    /** @var array<int, float> the price of each step's calls not handed out yet, by its id */
    private array $owed = [];

    public function __construct(private readonly Playing $playing)
    {
        $this->open = new WeakMap;
    }

    /** Notes which step of the run is being played, and answers it. */
    public function opened(Run $run, Step $step): Step
    {
        return $this->open[$run] = $step;
    }

    /** The open step of the innermost run being played, or null with none. */
    public function step(): ?Step
    {
        $run = $this->playing->run();
        $step = $run === null ? null : ($this->open[$run] ?? null);

        return $step?->finished_at === null ? $step : null;
    }

    /**
     * How many calls of the tool the step's run has had: over all its steps, one an evaluation answered too, one
     * refused for the limit not. Read from the writer, since a replica that lags would let a limit be got round.
     */
    public function made(Step $step, string $tool): int
    {
        $here = $this->counted[self::key($step, $tool)] ?? 0;
        if (! ToolCall::migrated()) {
            return $here;
        }
        $stored = ToolCall::counted(ToolCall::query()->useWritePdo()->where('run_id', $step->run_id)->where('tool', $tool))
            ->count();

        // A call whose row could not be written is counted here alone.
        return max($stored, $here);
    }

    /**
     * Counts a call, keeps its price for the step's cost and writes it down. The tool has acted by then, so a write
     * that fails is reported and never thrown.
     *
     * @param  array{arguments?: ?array<string, mixed>, result?: ?string, failed?: bool, refused?: ?string, call_usd?: ?float, duration_ms?: ?int}  $facts
     */
    public function add(Step $step, string $tool, #[\SensitiveParameter] array $facts): void
    {
        $id = (int) $step->getKey();
        if (ToolCall::counts($facts['refused'] ?? null)) {
            $this->counted[self::key($step, $tool)] = ($this->counted[self::key($step, $tool)] ?? 0) + 1;
        }
        if (isset($facts['call_usd'])) {
            $this->owed[$id] = ($this->owed[$id] ?? 0.0) + $facts['call_usd'];
        }
        if (! ToolCall::migrated()) {
            return;
        }

        try {
            $this->positions[$id] ??= ToolCall::query()->useWritePdo()->where('step_id', $id)->count();
            $row = new ToolCall([
                'run_id' => $step->run_id,
                'step_id' => $id,
                'tool' => $tool,
                'position' => ++$this->positions[$id],
                'arguments' => self::clean($facts['arguments'] ?? null),
                'result' => Cut::at(self::clean($facts['result'] ?? null), Lengths::TOOL_RESULT)[0],
                'created_at' => now(),
            ] + $facts);
            // In a transaction of its own: a failed statement aborts one the host holds open on PostgreSQL.
            $row->getConnection()->transaction(fn () => $row->save());
        } catch (Throwable $unwritten) {
            Reporting::quietly(Reporting::withoutValues($unwritten));
        }
    }

    /** The price of the step's calls not handed out yet, once each; null where none had a price. */
    public function settle(Step $step): ?float
    {
        $owed = $this->owed[(int) $step->getKey()] ?? null;
        unset($this->owed[(int) $step->getKey()]);

        return $owed;
    }

    private static function key(Step $step, string $tool): string
    {
        return $step->run_id.' '.$tool;
    }

    /** The value with its texts, and its keys, as every database takes them: UTF-8 and without NUL. */
    private static function clean(#[\SensitiveParameter] mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace("\0", '', Library::text($value));
        }
        if (! is_array($value)) {
            return $value;
        }
        $clean = [];
        foreach ($value as $key => $item) {
            $clean[self::clean($key)] = self::clean($item);
        }

        return $clean;
    }
}
