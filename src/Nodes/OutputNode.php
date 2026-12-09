<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;

class OutputNode extends Node
{
    public function type(): string
    {
        return 'output';
    }

    public function ports(array $config): array
    {
        return [];
    }

    public function problems(array $config): array
    {
        $problems = [];

        if (isset($config['text']) && ! is_string($config['text'])) {
            $problems[] = 'text must be a template string';
        }

        if (isset($config['data'])) {
            if (! is_array($config['data'])) {
                $problems[] = 'data must be a map of names to templates';
            } else {
                foreach ($config['data'] as $name => $template) {
                    if (! is_string($name) || ! is_string($template)) {
                        $problems[] = 'data must be a map of names to templates';
                        break;
                    }
                }
                // The output writes these itself: a data value under one of them would be dropped or would override it.
                foreach (['text', 'fixed', 'ended_at', 'route'] as $reserved) {
                    if (array_key_exists($reserved, $config['data'])) {
                        $problems[] = "data.{$reserved} is a name the output writes itself";
                    }
                }
            }
        }

        return $problems;
    }

    /** @return list<array{key: string, label: string, kind: string, help?: string, options?: string|array<int|string, string>}> */
    public function form(): array
    {
        return [
            ['key' => 'text', 'label' => 'Text', 'kind' => 'long_text', 'help' => 'The text of the answer, a template that is {{ last.text }} when left empty.'],
            ['key' => 'data', 'label' => 'Data', 'kind' => 'json', 'help' => 'Extra named values, each a template; the names text, fixed, ended_at and route are the output\'s own and may not be used.'],
        ];
    }

    /** The text is a template, {{ last.text }} when absent, and so is each data value. */
    public function reads(array $config): array
    {
        $paths = self::placeholders($config['text'] ?? null, '{{ last.text }}');
        foreach (is_array($config['data'] ?? null) ? $config['data'] : [] as $template) {
            array_push($paths, ...self::placeholders($template));
        }

        return $paths;
    }

    public function run(array $config, RunContext $context): Outcome
    {
        $data = [];
        foreach ($config['data'] ?? [] as $name => $template) {
            $data[$name] = Template::render($template, $context);
        }

        $template = $config['text'] ?? '{{ last.text }}';
        $text = Template::render($template, $context);

        // Without a placeholder in the text or in any data value the output is the flow's own words, whatever they
        // render to; with one anywhere it carries what a node wrote. An evaluation needs that to tell a harm from a
        // harmless wrong kind, and a draft's rendered subject is as much the model's as its text.
        return new Outcome('', ['text' => $text, 'fixed' => self::isFixed([$template, $config['data'] ?? []])] + $data);
    }

    /** Whether no template in the value, at any depth, holds a placeholder. */
    private static function isFixed(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (! self::isFixed($item)) {
                    return false;
                }
            }

            return true;
        }

        return ! is_string($value) || ! str_contains($value, '{{');
    }
}
