<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;

class DelayNode extends Node implements Waits
{
    private const MINIMUM = 60;

    private const MAXIMUM = 2592000;

    public function type(): string
    {
        return 'delay';
    }

    public function says(): ?string
    {
        return 'Stops the run for the time you set, then goes on.';
    }

    public function canFail(): bool
    {
        return false;
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function callsModel(): bool
    {
        return false;
    }

    public function bounds(): array
    {
        return [];
    }

    public function problems(array $config): array
    {
        $seconds = self::seconds($config);

        return $seconds === null || $seconds < self::MINIMUM || $seconds > self::MAXIMUM
            ? ['for must be a whole number of minutes, hours or days, from 1 minute to 30 days, as "2 hours"']
            : [];
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>, units?: list<string>, required?: true}> */
    public function form(): array
    {
        return [
            ['key' => 'for', 'label' => 'Wait for', 'kind' => 'duration',
                'units' => ['minute', 'hour', 'day'], 'required' => true,
                'help' => 'How long the run waits before it goes on, from 1 minute to 30 days. Required.'],
        ];
    }

    /** What the run puts out when it goes on after the wait. */
    public function gives(array $config): ?array
    {
        return [
            ['path' => 'until', 'type' => 'string'],
            ['path' => 'waited_seconds', 'type' => 'integer'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $until = now()->addSeconds((int) self::seconds($config));
        $context->given(['until' => $until->utc()->toIso8601String()]);

        return new Outcome(wait: WaitFor::time($until));
    }

    public function resume(array $config, RunContext $context, Answer $answer): Outcome
    {
        $started = $answer->due->subSeconds((int) self::seconds($config));

        return new Outcome('out', [
            'until' => $answer->due->utc()->toIso8601String(),
            'waited_seconds' => max(0, (int) $started->diffInSeconds($answer->at ?? now(), false)),
        ]);
    }

    private static function seconds(array $config): ?int
    {
        return Duration::seconds($config['for'] ?? null, ['minute', 'hour', 'day']);
    }
}
