<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

/** A node that starts a run: one port, out, which puts out what the run was started with. */
abstract class TriggerNode extends Node
{
    /** The help of a row of names that may not be left with none ticked. */
    protected const string NAMES_HELP = 'At least one.';

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function trigger(): bool
    {
        return true;
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }

    /**
     * The form's row of the window that events are gathered in, with what the type adds about them.
     *
     * @return array{key: string, label: string, kind: string, help: string}
     */
    protected static function gathersField(string $also = ''): array
    {
        return [
            'key' => 'coalesce_seconds',
            'label' => 'One run for the events of',
            'kind' => 'number',
            'help' => 'How many seconds events are gathered for, from 1 to 3600: '
                .'events of one subject within that time make one run, with the fields of the latest. '
                .$also.'Left empty, each event makes a run.',
        ];
    }

    /**
     * The form's row of the conditions on what starts a run.
     *
     * @param  'event'|'ending'|'mail'  $each  what is counted where there is no condition
     * @return array{key: string, label: string, kind: string, help: string}
     */
    protected static function conditionsField(string $each): array
    {
        return [
            'key' => 'when',
            'label' => 'Conditions',
            'kind' => 'conditions',
            'help' => "At most ten, all of which must hold. With none, every {$each} counts.",
        ];
    }
}
