<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Plexus;

/** A case set of one case, played once, for a test that reads what came of the one play. */
trait OneCase
{
    /** Stores a set of this one case, played once, on the flow: its group, id and turns filled in when not given. */
    private function only(string $flow, array $case): void
    {
        $this->app->make(Plexus::class)->cases($flow, [
            'runs' => 1,
            'groups' => ['approving' => ['kind' => 'quality']],
            'cases' => [$case + ['id' => 'approving-1', 'group' => 'approving', 'turns' => ['Hi']]],
        ]);
    }

    /** A case that ends at $node, with what the person answers at each approval. */
    private function endingAt(string $node, ?array $approvals = null): array
    {
        $case = [
            'checks' => [['use' => 'ends_at', 'node' => $node]],
            'good' => [['ended_at' => $node]],
            'bad' => [['ended_at' => 'elsewhere']],
        ];

        return $approvals === null ? $case : $case + ['approvals' => $approvals];
    }
}
