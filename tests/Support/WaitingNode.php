<?php

namespace NeuroMomentum\Plexus\Tests\Support;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Nodes\Answer;
use NeuroMomentum\Plexus\Nodes\Node;
use NeuroMomentum\Plexus\Nodes\Outcome;
use NeuroMomentum\Plexus\Nodes\WaitFor;
use NeuroMomentum\Plexus\Nodes\Waits;

/**
 * A node type that waits, `pause`: for a person's answer to `shown` (by default), or for a time with `kind` `time`,
 * `minutes` from now (60 by default). When the run goes on it leaves by the port of the answer, which it puts out.
 */
class WaitingNode extends Node implements Waits
{
    public function type(): string
    {
        return 'pause';
    }

    public function ports(array $config): array
    {
        return ['yes', 'no', 'none', 'passed'];
    }

    public function bounds(): array
    {
        return ['no'];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $until = now()->addMinutes($config['minutes'] ?? 60);
        $wait = ($config['kind'] ?? null) === 'time'
            ? WaitFor::time($until)
            : WaitFor::person($config['shown'] ?? 'Publish this?', $until);

        return new Outcome('yes', [], null, $wait);
    }

    public function resume(array $config, RunContext $context, Answer $answer): Outcome
    {
        return new Outcome($answer->answer, ['answer' => $answer->answer, 'note' => $answer->note, 'by' => $answer->by, 'round' => $answer->round]);
    }
}
