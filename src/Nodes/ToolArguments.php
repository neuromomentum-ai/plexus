<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Skills\Library;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\Number;

/**
 * A tool step's arguments, each turned from its template into the type the tool declares. `$declared` is what
 * ToolDescriptions::declared() answers; an argument it does not name stays a text.
 */
final class ToolArguments
{
    /** What an argument of a declared type must be, as its sentence says it. */
    private const MUST_BE = InputFields::SINGULARS + ['array' => 'a list', 'object' => InputFields::SINGULARS['group']];

    /**
     * The arguments a call is given; an empty one of another type than a text is left out where it is not required, and
     * sent as null where it is and may be null.
     *
     * @param  array<string, array{type: string, one_of: list<string>, required: bool, nullable: bool}>  $declared
     * @param  array<string, string>  $templates
     * @param  array<string, string>  $texts  the templates as already rendered; one not given is rendered here
     * @return array<string, mixed>
     *
     * @throws \UnexpectedValueException with the sentence of the first argument that does not fit
     */
    public static function typed(array $declared, array $templates, RunContext $context, array $texts = []): array
    {
        $arguments = [];
        foreach ($templates as $name => $template) {
            $text = $texts[$name] ?? Template::render($template, $context);
            foreach (self::argument($name, $declared[$name] ?? null, $template, $text, $context) as $value) {
                $arguments[$name] = $value;
            }
        }

        return $arguments;
    }

    /**
     * The templates that are fixed values: those that hold no placeholder.
     *
     * @return array<string, string>
     */
    public static function fixed(array $templates): array
    {
        $fixed = fn (mixed $template) => is_string($template) && Template::paths($template) === [];

        return array_filter($templates, $fixed);
    }

    /**
     * The sentence of each fixed value that cannot fit, for a save.
     *
     * @param  array<string, array{type: string, one_of: list<string>, required: bool, nullable: bool}>  $declared
     * @return list<string>
     */
    public static function problems(array $declared, array $templates): array
    {
        $problems = [];
        foreach (self::fixed($templates) as $name => $template) {
            try {
                self::argument($name, $declared[$name] ?? null, $template, $template, new RunContext([]));
            } catch (\UnexpectedValueException $refused) {
                $problems[] = $refused->getMessage();
            }
        }

        return $problems;
    }

    /**
     * One argument as a list of the value it is sent as, empty where it is left out; `$text` is the template rendered.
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
        if ($empty && (! $required || $nullable)) {
            return $required ? [null] : [];
        }

        // With no placeholder to take it from, a text is no list and no group.
        $value = $whole && $path === null ? null : self::fitted($type, $given);
        $wrong = self::wrong("The argument {$name}", $said, $value);
        if ($wrong !== null) {
            throw new \UnexpectedValueException(Library::text($wrong.'.'));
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
