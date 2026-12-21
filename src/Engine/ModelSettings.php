<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The settings of a model the application names in config('plexus.model_settings'), drawn under the model's choice. */
final class ModelSettings
{
    /** The kinds a model's setting may be. */
    public const KINDS = ['number', 'choice', 'toggle', 'text'];

    /**
     * Each entry in the order written, by its key. One with no label, of another kind, with a path that is no list of
     * keys, with no models, or a choice with no options is left out; a number's bounds are given where they can be read
     * and a number fits them.
     *
     * @return list<array{key: string, label: string, kind: string, help?: string, path: list<string>, models: list<string>, min?: float, max?: float, options?: list<string>}>
     */
    public static function listed(): array
    {
        $listed = [];
        foreach (PlexusConfig::modelSettings() as $key => $entry) {
            if (! is_array($entry) || ! self::names($entry['path'] ?? null) || ! self::names($entry['models'] ?? null)) {
                continue;
            }
            $label = $entry['label'] ?? null;
            $kind = $entry['kind'] ?? null;
            if (! is_string($label) || trim($label) === '' || ! in_array($kind, self::KINDS, true) || ($kind === 'choice' && ! self::names($entry['options'] ?? null))) {
                continue;
            }

            $setting = ['key' => (string) $key, 'label' => $label, 'kind' => $kind];
            if (is_string($entry['help'] ?? null)) {
                $setting['help'] = $entry['help'];
            }
            $setting['path'] = $entry['path'];
            $setting['models'] = $entry['models'];
            if ($kind === 'number') {
                foreach (['min', 'max'] as $bound) {
                    $value = $entry[$bound] ?? null;
                    if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                        $setting[$bound] = (float) $value;
                    }
                }
                if (isset($setting['min'], $setting['max']) && $setting['min'] > $setting['max']) {
                    unset($setting['min'], $setting['max']);
                }
            }
            if ($kind === 'choice') {
                $setting['options'] = $entry['options'];
            }
            $listed[] = $setting;
        }

        return $listed;
    }

    /** Whether $value is a list of at least one string, none of them empty. */
    private static function names(mixed $value): bool
    {
        if (! is_array($value) || $value === [] || ! array_is_list($value)) {
            return false;
        }
        foreach ($value as $one) {
            if (! is_string($one) || $one === '') {
                return false;
            }
        }

        return true;
    }
}
