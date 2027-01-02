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

    /**
     * A problem for each entry that has none of the four forms, by its dot path under $at, in a group too.
     *
     * @return list<string>
     */
    public static function formless(array $entries, string $at): array
    {
        $problems = [];
        foreach ($entries as $name => $entry) {
            $form = self::form($entry);

            if ($form === null) {
                $problems[] = "{$at}{$name} must be a text, a path, a value or fields";
            } elseif ($form === self::FIELDS) {
                array_push($problems, ...self::formless($entry[self::FIELDS], "{$at}{$name}."));
            }
        }

        return $problems;
    }

    /**
     * What reads() answers of each entry, in a group too.
     *
     * @return list<string>
     */
    public static function readBy(mixed $entries): array
    {
        $paths = [];
        foreach (is_array($entries) ? $entries : [] as $entry) {
            array_push($paths, ...self::reads($entry));
            if (is_array($entry)) {
                array_push($paths, ...self::readBy($entry[self::FIELDS] ?? null));
            }
        }

        return $paths;
    }
}
