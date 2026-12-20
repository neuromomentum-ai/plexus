<?php

namespace NeuroMomentum\Plexus\Triggers;

/** A model class an application names, with the fields of it a flow may be started with. */
final class RecordSource
{
    /** A field's name: a letter or _ first, then letters, digits or _, 64 at most. */
    public const FIELD = '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/';

    /** A field's type: one of four words, and [] after it for a list of them. */
    public const TYPE = '/\A(string|number|integer|boolean)(\[\])?\z/';

    /** @var list<string> sorted, each once */
    public readonly array $fields;

    /** @var array<string, string> a field's type where the application gave one, as written ("integer", "string[]") */
    public readonly array $types;

    /**
     * @param  list<string>  $fields
     * @param  array<string, string>  $types
     */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        array $fields,
        public readonly ?string $declared = null,
        array $types = [],
    ) {
        $fields = array_values(array_unique($fields));
        sort($fields);
        $this->fields = $fields;
        ksort($types);
        $this->types = $types;
    }

    /** "{class}|{field},{field}", and "|{declared}" after it when one was given. */
    public function version(): string
    {
        return $this->class.'|'.implode(',', $this->fields).($this->declared === null ? '' : '|'.$this->declared);
    }

    /**
     * Each name of $fields, sorted and once, with its type or null: an entry with an integer key is a name, one with a
     * string key a name and its type. A name given twice keeps the type it was given.
     *
     * @param  array<int|string, string>  $fields
     * @return array<string, ?string>
     */
    public static function named(array $fields): array
    {
        $named = [];
        foreach ($fields as $key => $value) {
            if (is_int($key)) {
                $named[$value] ??= null;
            } else {
                $named[$key] = $value;
            }
        }
        ksort($named);

        return $named;
    }

    /**
     * A type as the application wrote it, read as its word and whether it is a list; `any` for a field with no type.
     *
     * @return array{type: string, list: bool}
     */
    public static function typed(?string $word): array
    {
        if ($word === null) {
            return ['type' => 'any', 'list' => false];
        }
        $list = str_ends_with($word, '[]');

        return ['type' => $list ? substr($word, 0, -2) : $word, 'list' => $list];
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, ?string>  $types  a field's type, missing or null where it has none
     * @return list<array{name: string, type: string, list: bool}> each of $names, in their order
     */
    public static function typedAll(array $names, array $types): array
    {
        return array_map(fn (string $name) => ['name' => $name] + self::typed($types[$name] ?? null), $names);
    }

    /** @return list<string> the fields a version string names; [] when it is not of this shape */
    public static function fieldsOf(string $version): array
    {
        $parts = explode('|', $version);
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return [];
        }

        $fields = explode(',', $parts[1]);
        foreach ($fields as $field) {
            if (preg_match(self::FIELD, $field) !== 1) {
                return [];
            }
        }

        return $fields;
    }
}
