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

    /**
     * What this node puts out, by its settings: each a dot path under nodes.<id>, with its type. Null when the type
     * does not say, [] when it puts out nothing. A list of groups may say the rows of one item in `fields`, their paths
     * from the item down.
     *
     * @return ?list<array{path: string, type: string, list?: true, fields?: list<array<string, mixed>>}>
     */
    public function gives(array $config): ?array
    {
        return null;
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

    /** Whether a step of this type has a failure of its own that the run can leave it by. */
    public function canFail(): bool
    {
        return FailureSettings::canFailByDefault($this);
    }

    /** Whether a failed step of this type can be tried again. */
    public function canTryAgain(): bool
    {
        return FailureSettings::canTryAgainByDefault($this);
    }

    /**
     * The dashboard's form of this type's config, a field for each key it draws. docs/reference/extending.md names the
     * kinds of field and the keys each takes. With no fields the config is edited as JSON.
     * A `choice` with a list of its own stands on its `default` while the key is absent.
     *
     * @return list<array{key: string, label: string, kind: string, help?: string, options?: string|list<string>|array<string, string>, also?: list<string>|array<string, string>, template?: true, default?: string, of?: string, add?: string, units?: list<string>, required?: true, types?: list<string>, none?: string, fields?: list<array>, only?: string, from?: string, section?: string, when_empty?: string|int}>
     */
    public function form(): array
    {
        return [];
    }

    /** What a step of this type does, in a sentence the dashboard shows above its form, or null. */
    public function says(): ?string
    {
        return null;
    }

    /**
     * The groups of the form, a field's `section` naming one; `when_empty` is said of a closed one with none set.
     *
     * @return list<array{name: string, title: string, says: string, when_empty?: string}>
     */
    public function sections(): array
    {
        return [];
    }
}
