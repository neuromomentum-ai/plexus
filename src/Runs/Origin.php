<?php

namespace NeuroMomentum\Plexus\Runs;

use NeuroMomentum\Plexus\Models\Run;

/** The run that starts another: its id, its own depth, and the first run of its chain. */
final class Origin
{
    /** The columns of a run's row that say its origin. */
    public const array COLUMNS = ['origin_run_id', 'origin_depth', 'chain_run_id'];

    public function __construct(public readonly int $run, public readonly int $depth, public readonly int $chain) {}

    /** Of a stored run: its id, its origin_depth (0 when absent), and its chain_run_id (its own id where null). */
    public static function of(Run $run): self
    {
        // Read from the attributes: a host that has not run the migrations may hold neither column.
        $attributes = $run->getAttributes();
        $id = (int) $run->getKey();

        return new self($id, (int) ($attributes['origin_depth'] ?? 0), (int) ($attributes['chain_run_id'] ?? $id));
    }

    /** The depth of a run this one starts: $depth + 1. */
    public function next(): int
    {
        return $this->depth + 1;
    }

    /** @return array{origin_run_id: int, origin_depth: int, chain_run_id: int} what the started run stores */
    public function columns(): array
    {
        return ['origin_run_id' => $this->run, 'origin_depth' => $this->next(), 'chain_run_id' => $this->chain];
    }
}
