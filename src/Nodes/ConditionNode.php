<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

class ConditionNode extends Node
{
    private const OPERATORS = ['equals', 'in', 'matches', 'exists'];

    public function type(): string
    {
        return 'condition';
    }

    public function says(): ?string
    {
        return 'Chooses where the run goes next, with no model. '
            .'The cases are tried from the top, and the run leaves by the port of the first that holds, '
            .'or by else when none holds.';
    }

    public function canFail(): bool
    {
        return false;
    }

    public function ports(array $config): array
    {
        $ports = [];
        foreach ($this->cases($config) as $case) {
            if (is_array($case) && is_string($case['port'] ?? null)) {
                $ports[] = $case['port'];
            }
        }

        return [...$ports, 'else'];
    }

    public function problems(array $config): array
    {
        $cases = $config['cases'] ?? null;
        if (! is_array($cases) || $cases === []) {
            return ['cases must list at least one case'];
        }

        $problems = [];
        foreach (array_values($cases) as $index => $case) {
            $label = 'case '.($index + 1);
            if (! is_array($case)) {
                $problems[] = "{$label} must be an object";

                continue;
            }
            if (! is_string($case['port'] ?? null) || $case['port'] === '') {
                $problems[] = "{$label} needs a port";
            } elseif ($case['port'] === 'else') {
                $problems[] = "{$label} may not use the port name else, which is the fallback";
            }
            if (! is_string($case['path'] ?? null) || $case['path'] === '') {
                $problems[] = "{$label} needs a path";
            }

            $given = array_filter(self::OPERATORS, fn ($operator) => array_key_exists($operator, $case));
            if (count($given) !== 1) {
                $problems[] = "{$label} needs exactly one of equals, in, matches or exists";

                continue;
            }
            $operator = reset($given);
            $value = $case[$operator];
            $bad = match ($operator) {
                'equals' => ! is_scalar($value),
                'in' => ! is_array($value) || ! array_is_list($value),
                'matches' => ! is_string($value) || @preg_match($value, '') === false,
                'exists' => ! is_bool($value),
            };
            if ($bad) {
                $problems[] = match ($operator) {
                    'equals' => "{$label}: equals must be a string, number or boolean",
                    'in' => "{$label}: in must be a list",
                    'matches' => "{$label}: matches must be a regular expression with delimiters",
                    'exists' => "{$label}: exists must be true or false",
                };
            }
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'cases', 'label' => 'Cases', 'kind' => 'cases',
                'help' => 'Each case compares a value of the run with what you write and names a port. '
                    .'They are tried from the top, and the first that holds decides. '
                    .'When none holds, the run leaves by the port else. Required.'],
        ];
    }

    /** The path of each case is read as a path, not as a template. */
    public function reads(array $config): array
    {
        $paths = [];
        foreach ($this->cases($config) as $case) {
            if (is_array($case) && is_string($case['path'] ?? null)) {
                $paths[] = $case['path'];
            }
        }

        return $paths;
    }

    /** Nothing: it only chooses the port. */
    public function gives(array $config): ?array
    {
        return [];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $values = [];
        foreach ($this->cases($config) as $case) {
            $values[$case['path']] = $context->get($case['path']);
            $context->given(['values' => $values]);
            if ($this->holds($case, $context)) {
                return new Outcome($case['port']);
            }
        }

        return new Outcome('else');
    }

    private function cases(array $config): array
    {
        return is_array($config['cases'] ?? null) ? array_values($config['cases']) : [];
    }

    private function holds(array $case, RunContext $context): bool
    {
        $value = $context->get($case['path']);

        if (array_key_exists('exists', $case)) {
            return ($value !== null) === $case['exists'];
        }
        if ($value === null) {
            return false;
        }
        if (array_key_exists('equals', $case)) {
            return $value === $case['equals'];
        }
        if (array_key_exists('in', $case)) {
            return in_array($value, $case['in'], true);
        }

        return is_scalar($value) && @preg_match($case['matches'], (string) $value) === 1;
    }
}
