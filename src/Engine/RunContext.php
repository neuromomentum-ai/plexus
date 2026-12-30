<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Evaluation\CaseAnswers;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;

/** The data of one run: its input, what each node put out, and the latest output that was not empty as `last`. */
final class RunContext
{
    /** The conversation this run belongs to, when it has one; the interpreter sets it. */
    public ?Thread $thread = null;

    /** The version being run, so a node can read its knowledge; the interpreter sets it. */
    public ?Version $version = null;

    /** The id of the node about to run, so a node can keep state of its own; the interpreter sets it. */
    public ?string $nodeId = null;

    /** When the run must end, as a microtime(true) value, or null for no limit; a model node reads it to bound its call. */
    public ?float $deadline = null;

    /** The case's answers, while an evaluation plays the run, or null; the interpreter sets it. */
    public ?CaseAnswers $answers = null;

    private array $data;

    /** What the node about to run read from the run, for its step to keep. */
    private array $given = [];

    public function __construct(array $input)
    {
        $this->data = ['input' => $input, 'nodes' => [], 'last' => []];
    }

    /** A run's data as all() gave it, taken up again: a run going on from its wait's snapshot. */
    public static function restore(array $data): self
    {
        $context = new self([]);
        $context->data = $data;

        return $context;
    }

    /** The whole seconds left of the run, which its last call may take; null where the run has no deadline. */
    public function secondsLeft(): ?int
    {
        return $this->deadline === null ? null : max(0, (int) floor($this->deadline - microtime(true)));
    }

    /** Reads a dot path such as 'input.text' or 'nodes.decide.structured.kind'. */
    public function get(string $path, mixed $default = null): mixed
    {
        $value = $this->data;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Writes a dot path, making the levels on the way; a node keeps its own state under `visits`, `feedback`, `asked`,
     * `loaded`, `noes` and `calls`, and waited() counts the waits of each node under `waits`. Loops alone writes
     * under Loops::KEY.
     */
    public function set(string $path, mixed $value): void
    {
        $target = &$this->data;
        foreach (explode('.', $path) as $segment) {
            if (! isset($target[$segment]) || ! is_array($target[$segment])) {
                $target[$segment] = [];
            }
            $target = &$target[$segment];
        }
        $target = $value;
    }

    /** Counts one more wait of the node and answers its round: how many times it has waited in this run. */
    public function waited(string $node): int
    {
        $round = (int) $this->get("waits.{$node}", 0) + 1;
        $this->set("waits.{$node}", $round);

        return $round;
    }

    public function forget(string $path): void
    {
        $segments = explode('.', $path);
        $last = array_pop($segments);
        $target = &$this->data;
        foreach ($segments as $segment) {
            if (! isset($target[$segment]) || ! is_array($target[$segment])) {
                return;
            }
            $target = &$target[$segment];
        }
        unset($target[$last]);
    }

    /**
     * Records what a node put out. A node with no output (a condition only chooses a port) leaves `last`
     * as it was, so "decide, then route, then say {{ last.text }}" still reads the decision.
     */
    public function put(string $nodeId, array $output): void
    {
        $this->data['nodes'][$nodeId] = $output;
        if ($output !== []) {
            $this->data['last'] = $output;
        }
    }

    /** Records what the running node read from the run; a node calls it before anything that can throw, so a failed step has it. */
    public function given(array $input): void
    {
        $this->given = $input;
    }

    /** What the node gave, once: the interpreter takes it after the node and before the next one. */
    public function taken(): array
    {
        $given = $this->given;
        $this->given = [];

        return $given;
    }

    public function all(): array
    {
        return $this->data;
    }

    /** Puts back what all() gave; the version, the deadline and the node's id stay as they are. */
    public function rewind(array $data): void
    {
        $this->data = $data;
    }
}
