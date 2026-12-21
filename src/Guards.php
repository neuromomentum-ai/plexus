<?php

namespace NeuroMomentum\Plexus;

use NeuroMomentum\Plexus\Engine\RunContext;

/** The guards every installation has; each takes the text and returns the text to pass on. */
final class Guards
{
    public const NOT_EMPTY_FIELDS = [
        ['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'long_text', 'help' => 'What is answered in the place of an empty text. Required.'],
    ];

    public const WITHHOLD_FIELDS = [
        ['key' => 'pattern', 'label' => 'Pattern', 'kind' => 'pattern', 'help' => 'A regular expression with its delimiters. A text that matches is held back. Required.'],
        ['key' => 'fallback', 'label' => 'Fallback', 'kind' => 'long_text', 'help' => 'What is answered in the place of a text held back. Required.'],
    ];

    public static function notEmpty(string $text, array $config, RunContext $context): string
    {
        return trim($text) === '' ? (string) $config['fallback'] : $text;
    }

    public static function withhold(string $text, array $config, RunContext $context): string
    {
        $found = @preg_match((string) $config['pattern'], $text);
        if ($found === false) {
            throw new \InvalidArgumentException('The withhold pattern does not compile.');
        }

        return $found === 1 ? (string) $config['fallback'] : $text;
    }

    /** @return list<string> */
    public static function notEmptyProblems(array $config): array
    {
        return is_string($config['fallback'] ?? null) ? [] : ['the not_empty fallback must be a string'];
    }

    /** @return list<string> */
    public static function withholdProblems(array $config): array
    {
        $problems = [];
        $pattern = $config['pattern'] ?? null;
        if (! is_string($pattern)) {
            $problems[] = 'the withhold pattern must be a string';
        } elseif (@preg_match($pattern, '') === false) {
            $problems[] = 'the withhold pattern does not compile';
        }
        if (! is_string($config['fallback'] ?? null)) {
            $problems[] = 'the withhold fallback must be a string';
        }

        return $problems;
    }
}
