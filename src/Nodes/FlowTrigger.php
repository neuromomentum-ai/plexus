<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Dashboard\NewFlow;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\Trigger;

/** Starts a run when a run of another flow ends. */
class FlowTrigger extends Node
{
    /** The ways a run ends that a trigger may listen to. */
    public const ENDINGS = [RunStatus::DONE, RunStatus::FAILED, RunStatus::REFUSED];

    /** The keys of the input a run is given, each with its type; `fields` holds the paths that may go. */
    public const GIVEN = ['flow' => 'string', 'run' => 'integer', 'status' => 'string', 'failure' => 'string', 'fields' => 'group'];

    public const MOST_FIELDS = 20;

    public const PATH_LENGTH = 190;

    /** One path: names of A-Z a-z 0-9 _ - joined by dots, PATH_LENGTH characters at most. */
    public const PATH = '/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\z/';

    public function type(): string
    {
        return 'trigger.flow';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function trigger(): bool
    {
        return true;
    }

    public function problems(array $config): array
    {
        $problems = [];
        $paths = $this->paths($config);

        if (! NewFlow::isSlug($config['flow'] ?? null) || ! Trigger::listsSome($config['on'] ?? null, self::ENDINGS)) {
            $problems[] = 'a flow trigger needs a flow and at least one ending';
        }

        if ($paths === null) {
            $problems[] = 'fields must list at most '.self::MOST_FIELDS.' paths of the output, each once, such as order.id';
        }

        if (array_key_exists('when', $config)) {
            array_push($problems, ...Conditions::problems($config['when'], $paths, null, 'the fields that may go'));
        }

        if (array_key_exists('coalesce_seconds', $config)) {
            $problems[] = 'a flow trigger gathers nothing: leave coalesce_seconds out';
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help: string, options?: string|array<string, string>, of?: string}> */
    public function form(): array
    {
        return [
            ['key' => 'flow', 'label' => 'Flow', 'kind' => 'choice', 'help' => 'One of the flows here. A run of it that an evaluation plays starts nothing.', 'options' => 'flows'],
            ['key' => 'on', 'label' => 'When its run ends', 'kind' => 'names', 'help' => 'At least one.', 'options' => [RunStatus::DONE => 'Done', RunStatus::FAILED => 'Failed', RunStatus::REFUSED => 'Refused']],
            ['key' => 'fields', 'label' => 'Fields of its output that may go', 'kind' => 'returns', 'of' => 'flow', 'help' => 'A run is given the ended run\'s flow, run, status and failure, and the ticked fields under fields. Nothing else of its output goes into a run. At most 20.'],
            ['key' => 'when', 'label' => 'Conditions', 'kind' => 'conditions', 'help' => 'At most ten, all of which must hold. With none, every ending counts.'],
        ];
    }

    /**
     * The ended run's keys and each path that may go, as `any`: what the other flow returns is not read here. A name
     * above a path is a group, given once and before it, unless it may go itself.
     *
     * @return list<array{path: string, type: string, list?: true}>
     */
    public function gives(array $config): array
    {
        $types = self::GIVEN;
        foreach ($this->paths($config) ?? [] as $path) {
            $at = 'fields';
            foreach (explode('.', $path) as $name) {
                $at .= ".{$name}";
                $types[$at] ??= 'group';
            }
            $types[$at] = 'any';
        }

        return array_map(fn (string $path, string $type) => ['path' => $path, 'type' => $type], array_keys($types), $types);
    }

    public function run(array $config, RunContext $context): Outcome
    {
        return new Outcome('out', $context->get('input', []));
    }

    /**
     * The paths of the output that may go, [] where the config has no `fields`; null where it is no sound list of them.
     *
     * @return ?list<string>
     */
    private function paths(array $config): ?array
    {
        if (! array_key_exists('fields', $config)) {
            return [];
        }
        $paths = $config['fields'];
        if (! is_array($paths) || ! array_is_list($paths) || count($paths) > self::MOST_FIELDS) {
            return null;
        }

        foreach ($paths as $path) {
            if (! is_string($path) || strlen($path) > self::PATH_LENGTH || preg_match(self::PATH, $path) !== 1) {
                return null;
            }
        }

        return count(array_unique($paths)) === count($paths) ? $paths : null;
    }
}
