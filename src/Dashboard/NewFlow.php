<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Support\Lengths;

/**
 * What makes a flow's slug and name fit to be stored: the one rule an import of a file and the making of a flow in
 * the dashboard share, so neither can accept what the other refuses.
 */
final class NewFlow
{
    /**
     * Each field's problem as a sentence without a full stop, or null when the field is sound.
     *
     * @return array{slug: ?string, name: ?string}
     */
    public static function problems(mixed $slug, mixed $name): array
    {
        $problems = ['slug' => null, 'name' => null];

        if (! is_string($slug) || $slug === '') {
            $problems['slug'] = 'slug must be a non-empty string';
        } elseif (! self::isSlug($slug)) {
            $problems['slug'] = 'slug must be lower-case letters and digits in words joined by single hyphens, at most 64 characters';
        }
        if (! is_string($name) || $name === '') {
            $problems['name'] = 'name must be a non-empty string';
        } elseif (mb_strlen($name) > Lengths::LINE) {
            // The column's length: named here, before any write, not left to the database.
            $problems['name'] = 'name must be at most '.Lengths::LINE.' characters';
        }

        return $problems;
    }

    /** Whether a value is a slug a flow can have. */
    public static function isSlug(mixed $slug): bool
    {
        return is_string($slug) && strlen($slug) <= 64 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $slug) === 1;
    }
}
