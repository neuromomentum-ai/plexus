<?php

namespace NeuroMomentum\Plexus\Engine;

final class Template
{
    /** A path holds no brace and no space. */
    private const PATH = '[^{}\s]+';

    /** Two braces round one path; spaces beside the path are allowed. */
    private const BRACES = '\{\{\s*('.self::PATH.')\s*\}\}';

    /** A placeholder wherever it stands. */
    private const PLACEHOLDER = '/'.self::BRACES.'/';

    /** Whether a value is a bare path, as a placeholder holds between its braces. */
    public static function isPath(mixed $value): bool
    {
        return is_string($value) && preg_match('/^'.self::PATH.'$/D', $value) === 1;
    }

    /** The path of each placeholder in the template, in order, a repeated one each time: what render() would ask a context for. */
    public static function paths(string $template): array
    {
        preg_match_all(self::PLACEHOLDER, $template, $found);

        return $found[1];
    }

    /** The path of a template that is one placeholder and nothing else, else null. */
    public static function alone(string $template): ?string
    {
        return preg_match('/\A'.self::BRACES.'\z/', $template, $found) === 1 ? $found[1] : null;
    }

    /** Replaces each {{ path }} with the value at that path; an array becomes JSON, a missing value nothing. */
    public static function render(string $template, RunContext $context): string
    {
        return preg_replace_callback(
            self::PLACEHOLDER,
            fn (array $match): string => self::text($context->get($match[1])),
            $template,
        );
    }

    /** A value as a template writes it: nothing for null, `true` or `false`, a scalar as text, an array as JSON. */
    public static function text(#[\SensitiveParameter] mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        };
    }
}
