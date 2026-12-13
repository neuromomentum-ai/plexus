<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\Template;

abstract class Node implements NodeType
{
    public function problems(array $config): array
    {
        return [];
    }

    public function uses(array $config): array
    {
        return [];
    }

    /**
     * The dot paths this node reads from the run with this config, in reading order (`nodes.ask.prompt`, `input.text`):
     * the placeholders of each template setting, or of its default when it is not set, and each path a setting names. A
     * setting not read from the run, such as instructions, is left out. It does not throw on a malformed config.
     *
     * @return list<string>
     */
    public function reads(array $config): array
    {
        return [];
    }

    /** The paths of the placeholders of a template setting, or of its default when it is null; none when it is not a string. */
    protected static function placeholders(mixed $template, ?string $default = null): array
    {
        $template ??= $default;

        return is_string($template) ? Template::paths($template) : [];
    }

    public function trigger(): bool
    {
        return false;
    }

    public function callsModel(): bool
    {
        return false;
    }

    public function bounds(): array
    {
        return [];
    }

    /**
     * The dashboard's form of this type's config, of kind text, long_text, number, choice, names, toggle, json, schema.
     * `options` (choice, names) is a source (models, tools, guards, histories, knowledge, skills, records, events) or a
     * fixed list; `also` adds fixed values to a source. With no fields the config is edited as JSON.
     *
     * @return list<array{key: string, label: string, kind: string, help?: string, options?: string|list<string>|array<string, string>, also?: list<string>|array<string, string>}>
     */
    public function form(): array
    {
        return [];
    }
}
