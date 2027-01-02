<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\Number;

/**
 * A tool step's arguments, each turned from its template, or from its Entry for a list or a group, into the type the
 * tool declares. `$declared` is what ToolDescriptions::declared() answers; an argument it does not name is not turned.
 */
final class ToolArguments
{
    /** What an argument of a declared type must be, as its sentence says it. */
    private const MUST_BE = InputFields::SINGULARS + ['array' => 'a list', 'object' => InputFields::SINGULARS['group']];

    /**
     * The arguments a call is given; an empty one of another type than a text is left out where it is not required, and
     * sent as null where it is and may be null.
     *
     * @param  array<string, array{type: string, one_of: list<string>, required: bool, nullable: bool, field?: array<string, mixed>}>  $declared
     * @param  array<string, string|array<string, mixed>>  $templates
     * @param  array<string, mixed>  $texts  what rendered() gave of them; one not given is rendered here
     * @return array<string, mixed>
     *
     * @throws \UnexpectedValueException with the sentence of the first argument that does not fit
     */
    public static function typed(array $declared, array $templates, RunContext $context, array $texts = []): array
    {
        $arguments = [];
        foreach ($templates as $name => $template) {
            foreach (self::one($name, $declared[$name] ?? null, $template, $context, $texts[$name] ?? null) as $value) {
                $arguments[$name] = $value;
            }
        }

        return $arguments;
    }

    /**
     * The arguments as the step keeps them: each text rendered, and what each entry gives before it is turned.
     *
     * @param  array<string, string|array<string, mixed>>  $templates
     * @return array<string, mixed>
     */
    public static function rendered(array $templates, RunContext $context): array
    {
        $read = fn (string|array $entry) => is_array($entry) && isset($entry[Entry::FIELDS])
            ? self::rendered($entry[Entry::FIELDS], $context)
            : Entry::read($entry, $context);

        return array_map($read, $templates);
    }

    /**
     * The templates and the entries that are fixed values: those that read nothing of the run.
     *
     * @return array<string, string|array<string, mixed>>
     */
    public static function fixed(array $templates): array
    {
        $fixed = fn (mixed $entry) => Entry::formless([$entry], '') === [] && Entry::readBy([$entry]) === [];

        return array_filter($templates, $fixed);
    }

    /**
     * The sentence of each fixed value that cannot fit, for a save.
     *
     * @param  array<string, array{type: string, one_of: list<string>, required: bool, nullable: bool, field?: array<string, mixed>}>  $declared
     * @return list<string>
     */
    public static function problems(array $declared, array $templates): array
    {
        $problems = [];
        foreach (self::fixed($templates) as $name => $template) {
            try {
                self::one($name, $declared[$name] ?? null, $template, new RunContext([]));
            } catch (\UnexpectedValueException $refused) {
                $problems[] = $refused->getMessage();
            }
        }

        return $problems;
    }

    /**
     * One argument as a list of the value it is sent as, empty where it is left out.
     *
     * @param  ?array<string, mixed>  $said
     * @return list<mixed>
     */
    private static function one(int|string $name, ?array $said, string|array $entry, RunContext $context, mixed $text = null): array
    {
        if (is_string($entry)) {
            return self::argument($name, $said, $entry, $text ?? Template::render($entry, $context), $context);
        }
        $group = isset($entry[Entry::FIELDS]);
        if ($said !== null && ! in_array($said['type'], ['array', 'object'], true)) {
            if ($group) {
                self::refuse("The argument {$name} must be ".self::MUST_BE[$said['type']]);
            }

            return self::argument($name, $said, '', Template::text(Entry::read($entry, $context)), $context);
        }

        $value = $group
            ? self::group($name, $entry[Entry::FIELDS], $said['field']['fields'] ?? [], $context)
            : Entry::read($entry, $context);
        $needed = $said !== null && $said['required'];
        $absent = self::absent($needed, $needed && $said['nullable']);
        if (($value === null || $value === '' || ($group && $value === [])) && $absent !== null) {
            return $absent;
        }
        if ($said !== null) {
            self::judge($name, $said, $value);
        }

        return [$value];
    }

    /** The values of a group's entries, each text turned into the type of its field. */
    private static function group(int|string $name, array $entries, array $fields, RunContext $context): array
    {
        $fields = array_column($fields, null, 'name');
        $values = [];
        foreach ($entries as $key => $entry) {
            $field = $fields[$key] ?? null;
            $said = $field === null ? null : [
                'type' => $field['type'], 'one_of' => $field['one_of'] ?? [], 'required' => $field['required'], 'nullable' => false,
            ];
            foreach (self::one("{$name}.{$key}", $said, $entry, $context) as $value) {
                $values[$key] = $value;
            }
        }

        return $values;
    }

    /** Refuses a list or a group that its schema does not take, by the first thing wrong in it. */
    private static function judge(int|string $name, array $said, mixed $value): void
    {
        $field = $said['field'];
        if (isset($field['from_run'])) {
            $wrong = self::wrong("The argument {$name}", $said, self::fitted($said['type'], $value));
        } else {
            $misfits = InputFields::misfits([$field], [$field['name'] => $value], 1);
            $wrong = $misfits === [] ? null : 'The argument '.InputFields::sentences($misfits);
        }
        if ($wrong !== null) {
            self::refuse($wrong);
        }
    }

    /**
     * What an argument given nothing is sent as: left out, null where it is required and may be null, and null here
     * where it may be neither, so that it is judged.
     *
     * @return ?list<null>
     */
    private static function absent(bool $required, bool $nullable): ?array
    {
        return $required ? ($nullable ? [null] : null) : [];
    }

    private static function refuse(string $sentence): never
    {
        throw new \UnexpectedValueException(Library::text($sentence.'.'));
    }

    /**
     * One argument of a template as a list of the value it is sent as, empty where it is left out; `$text` is the template rendered.
     *
     * @param  ?array{type: string, one_of: list<string>, required: bool, nullable: bool}  $said
     * @return list<mixed>
     */
    private static function argument(
        int|string $name,
        ?array $said,
        string $template,
        string $text,
        RunContext $context,
    ): array {
        if ($said === null || ($said['type'] === 'string' && $said['one_of'] === [])) {
            return [$text];
        }

        ['type' => $type, 'one_of' => $oneOf, 'required' => $required, 'nullable' => $nullable] = $said;
        $whole = $type === 'array' || $type === 'object';
        // A list or a group is not read from its text: a lone placeholder hands on the value at its path.
        $path = $whole ? Template::alone($template) : null;
        $given = match (true) {
            $path !== null => $context->get($path),
            $type === 'integer', $type === 'number' => trim($text),
            default => $text,
        };

        $empty = ($given === null || $given === '') && ! in_array('', $oneOf, true);
        $absent = self::absent($required, $nullable);
        if ($empty && $absent !== null) {
            return $absent;
        }

        // With no placeholder to take it from, a text is no list and no group.
        $value = $whole && $path === null ? null : self::fitted($type, $given);
        $wrong = self::wrong("The argument {$name}", $said, $value);
        if ($wrong !== null) {
            self::refuse($wrong);
        }

        return [$value];
    }

    /**
     * What is wrong with a value read as the declared type, which is null where it cannot be that type.
     *
     * @param  array{type: string, one_of: list<string>, required: bool, nullable: bool}  $said
     */
    private static function wrong(string $argument, array $said, mixed $value): ?string
    {
        ['type' => $type, 'one_of' => $oneOf] = $said;
        if ($value === null && isset(self::MUST_BE[$type])) {
            return "{$argument} must be ".self::MUST_BE[$type];
        }
        $named = is_array($value) || $oneOf === [] || in_array(Template::text($value), $oneOf, true);

        return $named ? null : InputFields::oneOf($argument, $said);
    }

    /** The text, or for a list or a group the value, as the declared type; null where it cannot be that type. */
    private static function fitted(string $type, mixed $given): mixed
    {
        return match ($type) {
            'integer' => preg_match('/\A-?\d+\z/', $given) === 1 && is_int($whole = Number::finite($given)) ? $whole : null,
            'number' => Number::finite($given),
            'boolean' => match (strtolower($given)) {
                'true', '1', 'yes' => true,
                'false', '0', 'no' => false,
                default => null,
            },
            'array' => is_array($given) && array_is_list($given) ? $given : null,
            'object' => Json::isObject($given) ? $given : null,
            default => $given,
        };
    }
}
