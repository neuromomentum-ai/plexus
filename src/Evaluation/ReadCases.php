<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Models\Flow;

/**
 * A flow's case set with the `cases_hash` column read beside it. Whether the flow still holds the set is told by that
 * column and not by the set's own hash: MySQL may give a number back otherwise than it was stored.
 */
final class ReadCases
{
    private readonly ?string $column;

    /** @param  Flow  $flow  the flow as it was read when its cases were */
    public function __construct(public readonly CaseSet $set, Flow $flow)
    {
        $this->column = $flow->cases_hash;
    }

    /** The set where the flow, read afresh, holds the same column; null where it differs or where none was stored. */
    public function setOf(Flow $flow): ?CaseSet
    {
        return $this->column !== null && $this->column === $flow->cases_hash ? $this->set : null;
    }
}
