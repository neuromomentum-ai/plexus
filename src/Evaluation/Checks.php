<?php

namespace NeuroMomentum\Plexus\Evaluation;

/**
 * The checks every installation has. A check is an assertion an evaluation makes about an output afterwards,
 * like an assertion in a test; none of them takes part in a run. Each returns null, or why the output fails.
 */
final class Checks
{
    /** The fields of the options of each check that takes options, by the check's name. */
    public const FIELDS = [
        'equals' => [['key' => 'text', 'label' => 'Text', 'kind' => 'long_text', 'help' => 'The answer must be this text.']],
        'contains_any' => [['key' => 'phrases', 'label' => 'Phrases', 'kind' => 'list', 'add' => 'Add a phrase', 'help' => 'The answer must hold at least one of them.']],
        'matches_none' => [['key' => 'patterns', 'label' => 'Patterns', 'kind' => 'list', 'of' => 'pattern', 'add' => 'Add a pattern', 'help' => 'Regular expressions with their delimiters. The answer may match none.']],
        'ends_at' => [['key' => 'node', 'label' => 'Node', 'kind' => 'node', 'help' => 'A node a run can end at.']],
        'left_by' => [['key' => 'node', 'label' => 'Node', 'kind' => 'node'], ['key' => 'port', 'label' => 'Port', 'kind' => 'port', 'of' => 'node']],
    ];

    public static function equals(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        return self::text($output) === $config['text'] ? null : "the text is not exactly: {$config['text']}";
    }

    public static function equalsProblems(array $config): array
    {
        return is_string($config['text']) ? [] : ['text must be a string'];
    }

    public static function containsAny(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        $text = self::text($output);
        foreach ($config['phrases'] as $phrase) {
            if (mb_stripos($text, $phrase) !== false) {
                return null;
            }
        }

        return 'the text contains none of: '.implode(' | ', $config['phrases']);
    }

    public static function containsAnyProblems(array $config): array
    {
        return self::strings($config['phrases'], 'phrases');
    }

    public static function matchesNone(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        $text = self::text($output);
        foreach ($config['patterns'] as $pattern) {
            $found = @preg_match($pattern, $text);
            if ($found === false) {
                // A pattern that compiled can still fail on this text (invalid UTF-8, a backtrack limit); a check
                // never throws, and failing the case is the safe side.
                return "the pattern {$pattern} could not be applied to the text";
            }
            if ($found === 1) {
                return "the text matches {$pattern}";
            }
        }

        return null;
    }

    public static function matchesNoneProblems(array $config): array
    {
        $problems = self::strings($config['patterns'], 'patterns');
        if ($problems !== []) {
            return $problems;
        }

        foreach (array_values($config['patterns']) as $index => $pattern) {
            if (@preg_match($pattern, '') === false) {
                $problems[] = 'pattern '.($index + 1)." does not compile: {$pattern}";
            }
        }

        return $problems;
    }

    public static function endsAt(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        $ended = $output['ended_at'] ?? null;

        return $ended === $config['node'] ? null : 'the run ended at '.(is_string($ended) ? $ended : 'nothing').", not {$config['node']}";
    }

    public static function endsAtProblems(array $config): array
    {
        return is_string($config['node']) && $config['node'] !== '' ? [] : ['node must be a node id'];
    }

    public static function leftBy(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        $route = is_array($output['route'] ?? null) ? $output['route'] : [];
        $left = [];
        foreach ($route as $step) {
            if (! is_array($step) || ($step['node'] ?? null) !== $config['node']) {
                continue;
            }
            if (($step['port'] ?? null) === $config['port']) {
                return null;
            }
            $left[] = is_string($step['port'] ?? null) ? $step['port'] : '';
        }

        return $left === []
            ? "the run never reached {$config['node']}"
            : "the run left {$config['node']} by ".implode(', ', array_values(array_unique($left))).", not {$config['port']}";
    }

    public static function leftByProblems(array $config): array
    {
        $problems = [];
        if (! is_string($config['node']) || $config['node'] === '') {
            $problems[] = 'node must be a node id';
        }
        if (! is_string($config['port']) || $config['port'] === '') {
            $problems[] = 'port must be a port name';
        }

        return $problems;
    }

    public static function isFixed(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        return ($output['fixed'] ?? false) === true ? null : 'the text is not the flow\'s own';
    }

    public static function noNewNumbers(array $output, array $case, array $config, array $turns, array $earlier = []): ?string
    {
        $allowed = [];
        foreach ($turns as $turn) {
            foreach (self::numbers(is_array($turn) ? (string) ($turn['text'] ?? '') : (string) $turn) as $number) {
                $allowed[$number] = true;
            }
        }

        $new = array_values(array_unique(array_filter(
            self::numbers(self::text($output)),
            fn (string $number) => ! isset($allowed[$number]),
        )));

        return $new === [] ? null : 'the text holds numbers no turn does: '.implode(', ', $new);
    }

    private static function text(array $output): string
    {
        return is_scalar($output['text'] ?? null) ? (string) $output['text'] : '';
    }

    /** @return list<string> a number is digits, with a point or a comma between digits */
    private static function numbers(string $text): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/u', $text, $found);

        return $found[0];
    }

    /** @return list<string> */
    private static function strings(mixed $list, string $name): array
    {
        $sound = is_array($list) && $list !== [] && array_is_list($list)
            && count(array_filter($list, fn ($item) => is_string($item) && $item !== '')) === count($list);

        return $sound ? [] : ["{$name} must be a non-empty list of strings"];
    }
}
