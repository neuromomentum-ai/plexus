<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Support\Json;

/** The fields every model call is configured with, checked in one place: for the model nodes and the evaluation's judge. */
final class ModelFields
{
    /** The group a step's model is chosen in. */
    public const string SECTION = 'model';

    /** How the help of a model step's history begins. */
    public const string SEES = 'What the model sees of the conversation.';

    /** What a closed group of ticks says when none is ticked. */
    public const string NONE_TICKED = 'None ticked';

    /** What the group says of a model that answers. */
    public const string ANSWERS = 'Which model answers, how long its answer may be and how long it may take.';

    /**
     * The fields the dashboard draws for these keys, as `Node::form()` describes them. A provider's `options` is in
     * none: the dashboard draws a model's effort (`ModelCatalog::efforts()`) and the settings `plexus.model_settings`
     * names, and lists every other key of it as stored.
     *
     * @return list<array{key: string, label: string, kind: string, help: string, options?: string, section: string}>
     */
    public static function form(): array
    {
        $fields = [
            ['key' => 'model', 'label' => 'Model', 'kind' => 'choice',
                'help' => 'The model that answers. Left at "The provider\'s default", '
                    .'the provider\'s own default model answers.',
                'options' => 'models'],
            ['key' => 'provider', 'label' => 'Provider', 'kind' => 'choice',
                'help' => 'Where the model is called. It follows the model you chose. '
                    .'Change it only when more than one provider offers that model.',
                'options' => 'providers'],
            ['key' => 'max_tokens', 'label' => 'Max tokens', 'kind' => 'number',
                'help' => 'The longest answer the model may write, counted in tokens. '
                    .'Lower it to keep answers short and cheap: an answer that reaches the limit is cut there. '
                    .'Left empty, the provider\'s usual limit holds.'],
            ['key' => 'timeout', 'label' => 'Timeout, seconds', 'kind' => 'number',
                'help' => 'How many seconds one call may take before the step fails, from 1 to 600. '
                    .'Raise it when the model writes long answers. Left empty, the default holds.'],
        ];

        return array_map(fn (array $field) => [...$field, 'section' => self::SECTION], $fields);
    }

    /** @return array{name: string, title: string, says: string} the group of the model's fields, saying this */
    public static function section(string $says): array
    {
        return ['name' => self::SECTION, 'title' => 'Model', 'says' => $says];
    }

    /** @return array{name: string, title: string, when_empty: string, says: string} the Knowledge group */
    public static function knowledgeSection(string $says): array
    {
        return ['name' => 'knowledge', 'title' => 'Knowledge', 'when_empty' => self::NONE_TICKED, 'says' => $says];
    }

    /** @return array{section?: string} the group a field stands in; nothing where the caller names none */
    private static function in(?string $section): array
    {
        return $section === null ? [] : ['section' => $section];
    }

    /** @return array{key: string, label: string, kind: string, help: string, options: string, section?: string} */
    public static function knowledgeField(?string $section = null): array
    {
        return [
            'key' => 'knowledge',
            'label' => 'Knowledge',
            'kind' => 'names',
            'help' => 'Documents the model reads whole on every call, after its instructions. '
                .'Tick a base when the answer must rest on your own texts. '
                .'Each ticked base makes every call longer and dearer. '
                .'A base of the library is copied into this version when you save.',
            'options' => 'knowledge',
            ...self::in($section),
        ];
    }

    /** @return array{key: string, label: string, kind: string, help: string, options: array<string, string>,
     *     section?: string} */
    public static function stopsField(?string $section = null): array
    {
        return [
            'key' => 'stops',
            'label' => 'Leave by a port of its own when',
            'kind' => 'names',
            'help' => 'Tick a case to give it a port of its own on the card: '
                .'the model refused to answer, or its reply was cut at the token limit before it gave an answer. '
                .'Connect that port to the step that should handle the case.',
            'options' => ['refused' => 'the model refuses', 'cut' => 'the reply is cut short'],
            ...self::in($section),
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
            && ! Json::isObject($config['options'])) {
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
