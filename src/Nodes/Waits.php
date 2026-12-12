<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

/**
 * A node type that can wait implements this beside NodeType: its run() answers an outcome that carries a WaitFor, and
 * when the run goes on its resume() is asked instead of run().
 */
interface Waits
{
    /**
     * Turns the answer into the outcome the run goes on with. The outcome may not carry a wait: a node that waits again
     * as it goes on fails the run. The context is the one restored from the wait's snapshot, with no thread. What the
     * call spends is added to the node's step and counts to the day that step started, before the wait.
     */
    public function resume(array $config, RunContext $context, Answer $answer): Outcome;
}
