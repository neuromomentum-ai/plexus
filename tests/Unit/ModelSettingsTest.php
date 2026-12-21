<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Engine\ModelSettings;
use NeuroMomentum\Plexus\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ModelSettingsTest extends TestCase
{
    private const VERBOSITY = [
        'label' => 'Verbosity', 'kind' => 'choice', 'options' => ['low', 'medium', 'high'],
        'help' => 'How long the model\'s answers are.',
        'path' => ['text', 'verbosity'],
        'models' => ['gpt-5.2'],
    ];

    // Fails without: ModelSettings::listed() giving each entry of plexus.model_settings with its key, its bounds as numbers
    public function test_a_sound_setting_is_listed_by_its_key_with_what_its_kind_takes(): void
    {
        config(['plexus.model_settings' => [
            'verbosity' => self::VERBOSITY,
            'depth' => ['label' => 'Depth', 'kind' => 'number', 'min' => 0, 'max' => 10, 'path' => ['depth'], 'models' => ['gpt-5.2', 'o4']],
        ]]);

        $byKey = fn (array $entries): array => array_map(function (array $entry): array {
            ksort($entry);

            return $entry;
        }, $entries);

        $this->assertSame($byKey([
            ['key' => 'verbosity', 'label' => 'Verbosity', 'kind' => 'choice', 'help' => 'How long the model\'s answers are.', 'path' => ['text', 'verbosity'], 'models' => ['gpt-5.2'], 'options' => ['low', 'medium', 'high']],
            ['key' => 'depth', 'label' => 'Depth', 'kind' => 'number', 'path' => ['depth'], 'models' => ['gpt-5.2', 'o4'], 'min' => 0.0, 'max' => 10.0],
        ]), $byKey(ModelSettings::listed()));
    }

    // Fails without: a bound given only where it is a finite number, since the registry's answer is JSON
    public function test_a_bound_that_is_no_finite_number_is_not_given(): void
    {
        config(['plexus.model_settings' => [
            'depth' => ['label' => 'Depth', 'kind' => 'number', 'min' => '0', 'max' => INF, 'path' => ['depth'], 'models' => ['o4']],
        ]]);

        $this->assertSame([['key' => 'depth', 'label' => 'Depth', 'kind' => 'number', 'path' => ['depth'], 'models' => ['o4']]], ModelSettings::listed());
    }

    // Fails without: the two bounds left out where min is above max, since no number would fit them
    public function test_bounds_with_min_above_max_are_not_given(): void
    {
        config(['plexus.model_settings' => [
            'depth' => ['label' => 'Depth', 'kind' => 'number', 'min' => 10, 'max' => 1, 'path' => ['depth'], 'models' => ['o4']],
        ]]);

        $this->assertSame([['key' => 'depth', 'label' => 'Depth', 'kind' => 'number', 'path' => ['depth'], 'models' => ['o4']]], ModelSettings::listed());
    }

    /** @return array<string, array{mixed}> */
    public static function unsound(): array
    {
        return [
            // Fails without: an entry with no label left out
            'no label' => [array_diff_key(self::VERBOSITY, ['label' => true])],
            // Fails without: a label that is empty left out
            'an empty label' => [['label' => ' '] + self::VERBOSITY],
            // Fails without: a kind outside number, choice, toggle and text left out
            'an unknown kind' => [['kind' => 'json'] + self::VERBOSITY],
            // Fails without: a path that is no list left out
            'a path that is a text' => [['path' => 'text.verbosity'] + self::VERBOSITY],
            // Fails without: an empty path left out
            'an empty path' => [['path' => []] + self::VERBOSITY],
            // Fails without: a path with an empty key left out
            'a path with an empty key' => [['path' => ['text', '']] + self::VERBOSITY],
            // Fails without: a path with a key that is no string left out
            'a path with a number' => [['path' => ['text', 2]] + self::VERBOSITY],
            // Fails without: a path keyed by name left out
            'a path keyed by name' => [['path' => ['a' => 'text']] + self::VERBOSITY],
            // Fails without: an entry with no models left out
            'no models' => [array_diff_key(self::VERBOSITY, ['models' => true])],
            // Fails without: an empty list of models left out
            'an empty list of models' => [['models' => []] + self::VERBOSITY],
            // Fails without: ! is_array($entry), which leaves out an entry that is no array before its keys are read
            'an object' => [new \stdClass],
            // Fails without: a choice with no list of options left out
            'a choice with no options' => [array_diff_key(self::VERBOSITY, ['options' => true])],
            // Fails without: a choice with no list of options left out
            'a choice whose options are a text' => [['options' => 'low'] + self::VERBOSITY],
        ];
    }

    #[DataProvider('unsound')]
    public function test_an_entry_that_cannot_be_read_is_left_out_and_a_sound_one_beside_it_stays(mixed $entry): void
    {
        config(['plexus.model_settings' => ['odd' => $entry, 'verbosity' => self::VERBOSITY]]);

        $this->assertSame(['verbosity'], array_column(ModelSettings::listed(), 'key'));
    }
}
