<?php

namespace NeuroMomentum\Plexus\Exceptions;

use InvalidArgumentException;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\Version;

/** A version or thread given for a run that belongs to another flow. */
class NotOfThisFlow extends InvalidArgumentException
{
    public static function given(string $kind, string $owner, string $flow): self
    {
        return new self("The {$kind} belongs to the flow {$owner}, not to {$flow}.");
    }

    /**
     * Throws unless each of them is of the flow: a run under this flow's name would hide which flow ran.
     *
     * @param  array<string, Version|Thread|null>  $given  by kind
     */
    public static function unless(Flow $flow, array $given): void
    {
        foreach ($given as $kind => $one) {
            if ($one !== null && (int) $one->flow_id !== (int) $flow->getKey()) {
                throw self::given($kind, Flow::find($one->flow_id)->slug ?? "#{$one->flow_id}", $flow->slug);
            }
        }
    }
}
