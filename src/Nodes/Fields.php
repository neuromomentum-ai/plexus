<?php

namespace NeuroMomentum\Plexus\Nodes;

/** The fields a guard or a check says its options with, as `Node::form()` writes them, and what is read through them. */
final class Fields
{
    public const KINDS_OF_OPTIONS = ['text', 'long_text', 'number', 'toggle', 'choice', 'list', 'duration', 'pattern', 'node', 'port', 'group', 'rows'];

    /** The kinds that hold fields of their own, which hold no group or rows in turn. */
    private const HOLDERS = ['group', 'rows'];

    /** @return list<array<string, mixed>> the form of a type, none where it is no `Node` or its form throws */
    public static function formOf(NodeType $type): array
    {
        if (! $type instanceof Node) {
            return [];
        }

        try {
            return $type->form();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Why the dashboard cannot draw these fields, one sentence each, in the fields' order. $whose names their owner,
     * as `guard withhold` or `check shop.rules`. $taken are the keys that owner keeps for itself, which no field at the
     * top level of $fields may take.
     *
     * @param  list<array{key?: string, label?: string, kind?: string, options?: mixed, of?: string, template?: bool, fields?: list<array>}>  $fields
     * @param  list<string>  $taken
     * @return list<string>
     */
    public static function problems(array $fields, string $whose, array $taken = []): array
    {
        return array_map(fn (string $problem) => self::sentence($whose, $problem), self::problemsOf($fields, $taken, self::ownerOf($whose)));
    }

    /** The sentence of a key that the owner of the fields keeps for itself. */
    public static function taken(string $key, string $whose): string
    {
        return self::sentence($whose, self::keptBy($key, self::ownerOf($whose)));
    }

    private static function ownerOf(string $whose): string
    {
        return match (true) {
            str_starts_with($whose, 'guard ') => 'the guard node itself',
            str_starts_with($whose, 'node type ') => 'the step itself',
            default => 'the check itself',
        };
    }

    private static function keptBy(string $key, string $owner): string
    {
        return "{$key} is a key of {$owner}";
    }

    private static function sentence(string $whose, string $problem): string
    {
        return "The fields of the {$whose}: {$problem}.";
    }

    /**
     * @param  list<string>  $taken
     * @return list<string>
     */
    private static function problemsOf(array $fields, array $taken, string $owner): array
    {
        $problems = [];
        $seen = [];
        $nodes = [];
        foreach ($fields as $field) {
            if (is_array($field) && ($field['kind'] ?? null) === 'node') {
                $nodes[] = self::text($field['key'] ?? null);
            }
        }

        foreach ($fields as $field) {
            if (! is_array($field)) {
                $problems[] = 'an entry is not a field';

                continue;
            }
            if (! is_string($field['key'] ?? null) || $field['key'] === '') {
                $problems[] = 'a field has no key';

                continue;
            }
            $key = $field['key'];
            $kind = self::text($field['kind'] ?? null);

            if (! in_array($kind, self::KINDS_OF_OPTIONS, true)) {
                $problems[] = "{$key} is of the kind {$kind}, which a guard's or a check's field may not be";
            }
            if (($field['template'] ?? null) === true) {
                $problems[] = "{$key} is a template, which a guard's or a check's field may not be";
            }
            if (in_array($key, $seen, true)) {
                $problems[] = "{$key} is named twice";
            }
            if (in_array($key, $taken, true)) {
                $problems[] = self::keptBy($key, $owner);
            }
            $seen[] = $key;
            if ($kind === 'choice' && (! is_array($field['options'] ?? null) || $field['options'] === [])) {
                $problems[] = "{$key} is a choice with no list of its own";
            }
            if ($kind === 'port') {
                $of = self::text($field['of'] ?? null);
                if (! in_array($of, $nodes, true)) {
                    $problems[] = "the port {$key} names {$of}, which is no field of the kind node";
                }
            }
            if (in_array($kind, self::HOLDERS, true)) {
                $inner = is_array($field['fields'] ?? null) ? $field['fields'] : [];
                foreach ($inner as $innerField) {
                    if (is_array($innerField) && in_array($innerField['kind'] ?? null, self::HOLDERS, true)) {
                        $problems[] = "{$key} holds a group or rows inside a group or rows";
                        break;
                    }
                }
                $problems = [...$problems, ...self::problemsOf(self::withoutHolders($inner), [], $owner)];
            }
        }

        return $problems;
    }

    /** The fields of a group or rows but those that are a group or rows, which are named by their holder. */
    private static function withoutHolders(array $fields): array
    {
        return array_values(array_filter($fields, fn (mixed $field) => ! is_array($field) || ! in_array($field['kind'] ?? null, self::HOLDERS, true)));
    }

    /**
     * Each pattern this config holds by these fields: a field of the kind pattern, each item of a list of patterns, inside
     * a group and rows too, labelled by its field. A key that is not set gives none; a pattern is given as stored.
     *
     * @return list<array{label: string, pattern: mixed}>
     */
    public static function patterns(array $fields, array $config): array
    {
        $patterns = [];
        foreach ($fields as $field) {
            if (! is_array($field) || ! is_string($field['key'] ?? null) || ! array_key_exists($field['key'], $config)) {
                continue;
            }
            $label = self::text($field['label'] ?? null);
            $value = $config[$field['key']];
            $inner = is_array($field['fields'] ?? null) ? $field['fields'] : [];
            $kind = $field['kind'] ?? null;

            if ($kind === 'pattern') {
                $patterns[] = ['label' => $label, 'pattern' => $value];
            } elseif ($kind === 'list' && ($field['of'] ?? null) === 'pattern' && is_array($value)) {
                foreach ($value as $item) {
                    $patterns[] = ['label' => $label, 'pattern' => $item];
                }
            } elseif ($kind === 'group' && is_array($value)) {
                $patterns = [...$patterns, ...self::patterns($inner, $value)];
            } elseif ($kind === 'rows' && is_array($value)) {
                foreach ($value as $row) {
                    if (is_array($row)) {
                        $patterns = [...$patterns, ...self::patterns($inner, $row)];
                    }
                }
            }
        }

        return $patterns;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
