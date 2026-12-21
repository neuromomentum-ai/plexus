<?php

namespace NeuroMomentum\Plexus\Nodes;

/** The fields every model call is configured with, checked in one place: for the model nodes and the evaluation's judge. */
final class ModelFields
{
    /**
     * The fields the dashboard draws for these keys, as `Node::form()` describes them. A provider's `options` is in
     * none: the dashboard draws a model's effort (`ModelCatalog::efforts()`) and the settings `plexus.model_settings`
     * names, and lists every other key of it as stored.
     *
     * @return list<array{key: string, label: string, kind: string, help: string, options?: string}>
     */
    public static function form(): array
    {
        return [
            ['key' => 'model', 'label' => 'Model', 'kind' => 'choice', 'help' => 'One of the models of Settings; the provider\'s default when left at "The provider\'s default".', 'options' => 'models'],
            ['key' => 'provider', 'label' => 'Provider', 'kind' => 'choice', 'help' => 'A provider of config/ai.php. It follows the model where the catalog names the model\'s provider; the SDK\'s default when left at "The SDK\'s default".', 'options' => 'providers'],
            ['key' => 'max_tokens', 'label' => 'Max tokens', 'kind' => 'number', 'help' => 'An upper bound on the answer\'s length, a positive whole number; the SDK\'s default when left empty.'],
            ['key' => 'timeout', 'label' => 'Timeout, seconds', 'kind' => 'number', 'help' => 'Seconds the call may take, from 1 to 600; the SDK\'s default when left empty.'],
        ];
    }

    /**
     * Checked for type, so a wrong one is named where it enters and is not a TypeError in the middle of a call.
     * Each problem starts with the key's name, so a caller may prefix where the fields sit.
     *
     * @return list<string>
     */
    public static function problems(array $config): array
    {
        $problems = [];

        foreach (['provider', 'model'] as $key) {
            if (array_key_exists($key, $config) && ! is_string($config[$key])) {
                $problems[] = "{$key} must be a string";
            }
        }
        if (array_key_exists('options', $config)
            && (! is_array($config['options']) || ($config['options'] !== [] && array_is_list($config['options'])))) {
            $problems[] = 'options must be an object';
        }
        if (array_key_exists('max_tokens', $config) && (! is_int($config['max_tokens']) || $config['max_tokens'] < 1)) {
            $problems[] = 'max_tokens must be a positive whole number';
        }
        if (array_key_exists('timeout', $config) && (! is_int($config['timeout']) || $config['timeout'] < 1 || $config['timeout'] > 600)) {
            $problems[] = 'timeout must be a whole number of seconds from 1 to 600';
        }

        return $problems;
    }
}
