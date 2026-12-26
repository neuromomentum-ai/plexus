<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Support\Lengths;

/** The conditions a trigger's config may name under `when`, and whether they hold for a firing's input. */
final class Conditions
{
    public const MOST = 10;

    public const MOST_IN = 50;

    public const OPERATORS = ['changed', 'equals', 'not_equals', 'in', 'contains', 'not_contains'];

    public const FIELD_LENGTH = 64;

    private const VALUE = 'a string, a number, true, false or null';

    /**
     * @param  list<string>|null  $fields  the names a condition may be on; null where they are not known, as for an event
     * @param  list<string>|null  $on  a record's events; null for an event
     * @param  string  $fieldsAre  what a sentence calls $fields, after "is not among"
     * @return list<string>
     */
    public static function problems(mixed $when, ?array $fields, ?array $on, string $fieldsAre = "the record's registered fields"): array
    {
        if (! is_array($when) || ! array_is_list($when) || $when === [] || count($when) > self::MOST) {
            return ['when must list one to ten conditions, or be left out'];
        }

        $problems = [];
        foreach ($when as $index => $condition) {
            array_push($problems, ...self::problemsOf($condition, $index + 1, $fields, $on, $fieldsAre));
        }

        return $problems;
    }

    /** Whether every condition holds for a firing's input. Never throws: one that read() leaves out never holds. */
    public static function hold(array $when, #[\SensitiveParameter] array $input): bool
    {
        foreach ($when as $condition) {
            if (! self::sound($condition) || ! self::holds($condition, $input)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<array{field: string, is: string, value: mixed}> each sound condition as a page reads it */
    public static function read(mixed $when): array
    {
        if (! is_array($when)) {
            return [];
        }

        $read = [];
        foreach ($when as $condition) {
            if (! self::sound($condition)) {
                continue;
            }
            $operator = self::operatorsOf($condition)[0];
            $read[] = ['field' => $condition['field'], 'is' => $operator, 'value' => $operator === 'changed' ? null : $condition[$operator]];
        }

        return $read;
    }

    /** Whether a condition has no problem of its own, whatever record or event it is asked of. */
    private static function sound(mixed $condition): bool
    {
        return self::problemsOf($condition, 1, null, ['updated']) === [];
    }

    /**
     * @param  list<string>|null  $fields
     * @param  list<string>|null  $on
     * @return list<string>
     */
    private static function problemsOf(mixed $condition, int $number, ?array $fields, ?array $on, string $fieldsAre = ''): array
    {
        $label = "condition {$number}";
        if (! is_array($condition)) {
            return ["{$label} must be an object"];
        }

        $problems = [];
        $field = $condition['field'] ?? null;
        $named = is_string($field) && $field !== '' && mb_strlen($field) <= self::FIELD_LENGTH;
        if (! $named) {
            $problems[] = "{$label} needs a field";
        }
        foreach (array_keys($condition) as $key) {
            if ($key !== 'field' && ! in_array($key, self::OPERATORS, true)) {
                $problems[] = "{$label} has a key it does not know: \"{$key}\"";
            }
        }
        if ($named && $fields !== null && ! in_array($field, $fields, true)) {
            $problems[] = "{$label}: \"{$field}\" is not among {$fieldsAre}";
        }

        $given = self::operatorsOf($condition);
        if (count($given) !== 1) {
            $names = self::OPERATORS;
            $last = array_pop($names);
            $problems[] = "{$label} needs exactly one of ".implode(', ', $names)." and {$last}";

            return $problems;
        }

        $operator = $given[0];
        $value = $condition[$operator];
        if ($operator === 'changed') {
            if ($value !== true) {
                $problems[] = "{$label}: changed must be true";
            } elseif ($on === null || ! in_array('updated', $on, true)) {
                $problems[] = "{$label}: changed needs a record whose events list updated";
            }
        } elseif ($operator === 'in') {
            if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > self::MOST_IN || array_filter($value, fn (mixed $each) => ! self::isValue($each)) !== []) {
                $problems[] = "{$label}: in must list 1 to ".self::MOST_IN.' values, each '.self::VALUE;
            }
        } elseif ($operator === 'contains' || $operator === 'not_contains') {
            if (! is_string($value) || $value === '' || mb_strlen($value) > Lengths::LINE) {
                $problems[] = "{$label}: {$operator} must be a text of 1 to ".Lengths::LINE.' characters';
            }
        } elseif (! self::isValue($value)) {
            $problems[] = "{$label}: {$operator} must be ".self::VALUE;
        }

        return $problems;
    }

    /** @return list<string> */
    private static function operatorsOf(array $condition): array
    {
        return array_values(array_filter(self::OPERATORS, fn (string $name) => array_key_exists($name, $condition)));
    }

    private static function isValue(mixed $value): bool
    {
        return $value === null || is_string($value) || is_int($value) || is_float($value) || is_bool($value);
    }

    /** @param  array<string, mixed>  $condition  a sound one: a field and one operator */
    private static function holds(array $condition, #[\SensitiveParameter] array $input): bool
    {
        $field = $condition['field'];
        $fields = $input['fields'] ?? null;
        if (! is_array($fields) || ! array_key_exists($field, $fields)) {
            return false;
        }
        $stored = $fields[$field];

        return match (self::operatorsOf($condition)[0]) {
            'changed' => ($input['event'] ?? null) !== 'updated' || (is_array($input['changed'] ?? null) && in_array($field, $input['changed'], true)),
            'equals' => self::same($stored, $condition['equals']),
            'not_equals' => ! self::same($stored, $condition['not_equals']),
            'in' => self::among($stored, $condition['in']),
            'contains' => is_string($stored) && self::has($stored, $condition['contains']),
            'not_contains' => is_string($stored) && ! self::has($stored, $condition['not_contains']),
        };
    }

    /** Whether a text has the part in it, letter case ignored. */
    private static function has(#[\SensitiveParameter] string $text, string $part): bool
    {
        return mb_stripos($text, $part, 0, 'UTF-8') !== false;
    }

    /** @param  array<array-key, mixed>  $values */
    private static function among(#[\SensitiveParameter] mixed $stored, array $values): bool
    {
        foreach ($values as $value) {
            if (self::same($stored, $value)) {
                return true;
            }
        }

        return false;
    }

    /** Two numbers are the same when equal as numbers; anything else only when identical. */
    private static function same(#[\SensitiveParameter] mixed $stored, mixed $value): bool
    {
        if (is_int($stored) && is_int($value)) {
            return $stored === $value;
        }
        if ((is_int($stored) || is_float($stored)) && (is_int($value) || is_float($value))) {
            if (is_int($stored)) {
                return self::intEqualsFloat($stored, $value);
            }
            if (is_int($value)) {
                return self::intEqualsFloat($value, $stored);
            }

            return $stored == $value;
        }

        return $stored === $value;
    }

    /** An int and a float are the same only when the float is whole and names that very int. */
    private static function intEqualsFloat(#[\SensitiveParameter] int $whole, #[\SensitiveParameter] float $float): bool
    {
        if ($float < -9.2233720368547758E+18 || $float >= 9.2233720368547758E+18 || floor($float) !== $float) {
            return false;
        }

        return (int) $float === $whole;
    }
}
