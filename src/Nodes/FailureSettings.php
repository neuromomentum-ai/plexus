<?php

namespace NeuroMomentum\Plexus\Nodes;

/** What a step's config says about its own failure, under keys no node type, guard or validator is given. */
final class FailureSettings
{
    public const string TRY_AGAIN = 'try_again';

    public const string ON_FAILURE = 'on_failure';

    /** The port a failed step is left by, and the value of `on_failure` that says so. */
    public const string PORT = 'error';

    /** The label of the choice, in a form, by which a failure ends the run. */
    public const string ENDS_THE_RUN = 'End the run as failed';

    /** The numbers of further tries that `try_again` may hold. */
    private const array TRIES = [1, 2, 3];

    public const array KEYS = [self::TRY_AGAIN, self::ON_FAILURE];

    public static function without(array $config): array
    {
        return array_diff_key($config, array_flip(self::KEYS));
    }

    /** The type's own ports, then `error` where a failed step is left by it. */
    public static function ports(NodeType $type, array $config): array
    {
        $ports = $type->ports(self::without($config));

        return self::leaves($type, $config) && ! in_array(self::PORT, $ports, true) ? [...$ports, self::PORT] : $ports;
    }

    /**
     * What is wrong with the two settings of a step, without the node's id; `$wired` are the ports an edge leaves it by.
     *
     * @param  list<string>  $wired
     * @return list<string>
     */
    public static function problems(NodeType $type, array $config, array $wired): array
    {
        $problems = [];
        if (self::canTryAgain($type) && array_key_exists(self::TRY_AGAIN, $config) && ! in_array($config[self::TRY_AGAIN], self::TRIES, true)) {
            $problems[] = 'try_again must be 1, 2 or 3';
        }
        if (self::canFail($type) && array_key_exists(self::ON_FAILURE, $config) && $config[self::ON_FAILURE] !== self::PORT) {
            $problems[] = 'on_failure must be error';
        }
        if (self::leaves($type, $config)) {
            if (in_array(self::PORT, $type->ports(self::without($config)), true)) {
                $problems[] = 'this step already has a port error of its own, so a failure cannot leave by it';
            } elseif (! in_array(self::PORT, $wired, true)) {
                $problems[] = 'the port error is on and leads nowhere';
            }
        }

        return $problems;
    }

    /** The dashboard's fields of the two settings, those of them this type shows. */
    public static function form(NodeType $type): array
    {
        $fields = [];

        if (self::canTryAgain($type)) {
            $counts = 'Each try counts in the run\'s budget.';
            $help = 'How many more times the step is tried when it fails. '.($type->type() === 'tool'
                ? $counts.' A tool that already did part of its work does it again.'
                : 'Only a failure that can pass is tried again: a provider\'s error, or an answer that does not fit. '
                    .$counts);
            if ($type->type() === 'agent') {
                $help .= ' A tool the agent already called may be called again.';
            }
            // Words for keys: PHP makes a list of the keys 0 to 3, which reaches the dashboard without them.
            $fields[] = ['key' => self::TRY_AGAIN, 'label' => 'Try again', 'kind' => 'choice', 'help' => $help, 'options' => ['never' => 'Never', 'once' => 'Once', 'twice' => 'Twice', 'three' => 'Three times'], 'default' => 'never'];
        }

        if (self::canFail($type)) {
            $fields[] = ['key' => self::ON_FAILURE, 'label' => 'Then', 'kind' => 'choice',
                'help' => 'What happens when the step has failed for good: '
                    .'the run ends as failed, or it leaves by the port error. '
                    .'The step on that port is given what failed, as failure and error.',
                'options' => ['end' => self::ENDS_THE_RUN, self::PORT => 'Leave by the port error'],
                'default' => 'end'];
        }

        return $fields;
    }

    /** How many times a failed step of this type and config is tried again, 0 to 3. */
    public static function tries(NodeType $type, array $config): int
    {
        return self::canTryAgain($type) ? self::asked($config) : 0;
    }

    /** How many further tries a config asks for, 0 to 3, whatever its node's type is. */
    public static function asked(array $config): int
    {
        $tries = $config[self::TRY_AGAIN] ?? null;

        return in_array($tries, self::TRIES, true) ? $tries : 0;
    }

    /** Whether a failed step of this type and config is left by the port `error`. */
    public static function leaves(NodeType $type, array $config): bool
    {
        return self::canFail($type) && ($config[self::ON_FAILURE] ?? null) === self::PORT;
    }

    public static function canFail(NodeType $type): bool
    {
        return $type instanceof Node ? $type->canFail() : self::canFailByDefault($type);
    }

    public static function canTryAgain(NodeType $type): bool
    {
        return $type instanceof Node ? $type->canTryAgain() : self::canTryAgainByDefault($type);
    }

    /** The answer for a type that says nothing of its own failure. */
    public static function canFailByDefault(NodeType $type): bool
    {
        return ! $type->trigger();
    }

    /** The answer for a type that does not say whether it is tried again. */
    public static function canTryAgainByDefault(NodeType $type): bool
    {
        return self::canFail($type) && $type->callsModel();
    }
}
