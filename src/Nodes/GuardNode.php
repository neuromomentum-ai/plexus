<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Registry;

class GuardNode extends Node
{
    private const DEFAULT_TEXT = '{{ last.text }}';

    public function __construct(private readonly Registry $registry) {}

    public function type(): string
    {
        return 'guard';
    }

    public function ports(array $config): array
    {
        return ['out'];
    }

    public function uses(array $config): array
    {
        return is_string($config['use'] ?? null) && $config['use'] !== '' ? ["guard:{$config['use']}"] : [];
    }

    public function problems(array $config): array
    {
        $problems = [];

        if (isset($config['text']) && ! is_string($config['text'])) {
            $problems[] = 'text must be a template string';
        }

        $use = $config['use'] ?? null;
        if (! is_string($use) || $use === '') {
            return [...$problems, 'use must name a guard'];
        }
        if (! $this->registry->hasGuard($use)) {
            return [...$problems, "no guard is registered as \"{$use}\""];
        }
        foreach ($this->registry->guardRequires($use) as $option) {
            if (! array_key_exists($option, $config)) {
                $problems[] = "the {$use} guard needs the option {$option}";
            }
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'use', 'label' => 'Guard', 'kind' => 'choice', 'help' => 'The name of a registered guard; the guard\'s own options, a fallback or a pattern, are set under "Other settings". Required.', 'options' => 'guards'],
            ['key' => 'text', 'label' => 'Text', 'kind' => 'long_text', 'help' => 'The text to guard, a template that is {{ last.text }} when left empty.', 'template' => true, 'default' => self::DEFAULT_TEXT],
        ];
    }

    /** The text is a template; it is {{ last.text }} when absent. */
    public function reads(array $config): array
    {
        return self::placeholders($config['text'] ?? null, self::DEFAULT_TEXT);
    }

    public function gives(array $config): ?array
    {
        return [
            ['path' => 'text', 'type' => 'string'],
            ['path' => 'changed', 'type' => 'boolean'],
        ];
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $text = Template::render($config['text'] ?? self::DEFAULT_TEXT, $context);
        $context->given(['text' => $text]);
        $guarded = $this->registry->resolveGuard($config['use'])($text, $config, $context);

        return new Outcome('out', ['text' => $guarded, 'changed' => $guarded !== $text]);
    }
}
