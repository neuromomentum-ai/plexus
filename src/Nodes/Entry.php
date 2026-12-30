<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;
use NeuroMomentum\Plexus\Graph\InputFields;

/** One stored entry of a named value: a text, a path, a fixed value or a group of entries. */
final class Entry
{
    public const TEXT = 'text';

    public const PATH = 'path';

    public const VALUE = 'value';

    public const FIELDS = 'fields';

    /** Which of the four an entry is; null where it is none. All but a text are a map of that one key. */
    public static function form(mixed $entry): ?string
    {
        if (is_string($entry)) {
            return self::TEXT;
        }
        $form = is_array($entry) && count($entry) === 1 ? array_key_first($entry) : null;
        $sound = match ($form) {
            self::PATH => is_string($entry[self::PATH]) && $entry[self::PATH] !== '',
            self::VALUE => $entry[self::VALUE] !== null,
            self::FIELDS => InputFields::isGroup($entry[self::FIELDS]),
            default => false,
        };

        return $sound ? $form : null;
    }

    /** The sentence of a setting whose path is not chosen. */
    public static function unchosen(string $at): string
    {
        return "{$at} has no value chosen";
    }

    /**
     * The placeholders of a text, or the path of an entry that names one, whatever else it holds.
     *
     * @return list<string>
     */
    public static function reads(mixed $entry): array
    {
        if (is_string($entry)) {
            return Template::paths($entry);
        }
        $path = is_array($entry) ? ($entry[self::PATH] ?? null) : null;

        return is_string($path) ? [$path] : [];
    }

    /** What a text, a path or a value gives in a run. */
    public static function read(string|array $entry, RunContext $context): mixed
    {
        if (is_string($entry)) {
            return Template::render($entry, $context);
        }

        return $entry[self::VALUE] ?? $context->get($entry[self::PATH]);
    }
}
