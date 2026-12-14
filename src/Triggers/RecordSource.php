<?php

namespace NeuroMomentum\Plexus\Triggers;

/** A model class an application names, with the fields of it a flow may be started with. */
final class RecordSource
{
    /** A field's name: a letter or _ first, then letters, digits or _, 64 at most. */
    public const FIELD = '/\A[A-Za-z_][A-Za-z0-9_]{0,63}\z/';

    /** @var list<string> sorted, each once */
    public readonly array $fields;

    /** @param  list<string>  $fields */
    public function __construct(
        public readonly string $name,
        public readonly string $class,
        array $fields,
        public readonly ?string $declared = null,
    ) {
        $fields = array_values(array_unique($fields));
        sort($fields);
        $this->fields = $fields;
    }

    /** "{class}|{field},{field}", and "|{declared}" after it when one was given. */
    public function version(): string
    {
        return $this->class.'|'.implode(',', $this->fields).($this->declared === null ? '' : '|'.$this->declared);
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
