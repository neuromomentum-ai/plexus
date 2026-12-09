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
     * The dot paths this node reads from the run with this config, in the order it reads them (`nodes.ask.prompt`,
     * `input.text`, `last.text`): the paths of the placeholders of each setting it renders as a template, the path
     * a setting names, and those of the default template a setting falls back to. A setting that is not read from the
     * run, such as instructions, is not among them. It never throws on a malformed config: it answers what it can.
     * A type of the host's that does not say has none.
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
     * How the dashboard lets a person fill in this type's config: a list of fields, each
     * `['key' => string, 'label' => string, 'kind' => 'text'|'long_text'|'number'|'choice'|'names'|'toggle'|'json'|'schema',
     * 'help' => string, 'options' => 'models'|'tools'|'guards'|'histories'|'knowledge'|'skills'|list<string>|array<string, string>, 'also' => list<string>|array<string, string>]`,
     * with `help`, `options` and `also` optional. A `schema` field holds a JSON Schema of an object, edited as a list of
     * named properties while each is of a simple type, else as JSON. `options` belongs to `choice` and `names` only, and is the name of a source or a
     * fixed list: strings, or a map of each value to its label. A `choice` or `names` field whose
     * `options` is a source may also carry `also`, such a fixed list of values offered beside the names the source lists
     * (the `none` a history may be). A type that describes none is edited as raw JSON.
     *
     * @return list<array{key: string, label: string, kind: string, help?: string, options?: string|list<string>|array<string, string>, also?: list<string>|array<string, string>}>
     */
    public function form(): array
    {
        return [];
    }
}
