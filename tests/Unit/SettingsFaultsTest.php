<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Fences\Settings;
use PHPUnit\Framework\TestCase;

class SettingsFaultsTest extends TestCase
{
    // Fails without: the place beside each sentence in Settings::faults()
    public function test_each_fault_names_its_place(): void
    {
        $time = ['name' => 'a', 'cron' => '0 8 * * 1', 'timezone' => 'UTC', 'input' => [], 'on' => true];

        $faults = Settings::faults([
            'colour' => 'red',
            'limits' => [['name' => 'x', 'max' => 0, 'per_hours' => 1, 'by' => 'caller'], 'text'],
            'budget' => ['day' => 0, 'month' => 5, 'usd_rate' => 1, 'currency' => 'EUR'],
            'chain_budget' => 0,
            'breaker' => ['failures' => 0, 'window_minutes' => 1, 'rest_minutes' => 1],
            'time_limit' => 0,
            'schedules' => ['text', ['a.b' => 1, 'cron' => '0 8 * *'] + $time, ['name' => 'b', 'timezone' => 7, 'on' => false] + $time],
            'refused' => ['7' => '', 'rate' => 5],
            'trigger' => ['when' => 1, 'listens' => 'x', 'mode' => 'loud'],
        ]);

        $this->assertSame([
            ['at' => ['colour'], 'sentence' => 'settings.colour is not a known key'],
            ['at' => ['limits', 0, 'max'], 'sentence' => 'settings.limits.0.max must be an integer of at least 1'],
            ['at' => ['limits', 1], 'sentence' => 'settings.limits.1 must be an object'],
            ['at' => ['budget', 'day'], 'sentence' => 'settings.budget.day must be a number above 0'],
            ['at' => ['chain_budget'], 'sentence' => 'settings.chain_budget must be a number above 0'],
            ['at' => ['breaker', 'failures'], 'sentence' => 'settings.breaker.failures must be an integer of at least 1'],
            ['at' => ['time_limit'], 'sentence' => 'settings.time_limit must be an integer from 1 to 600'],
            ['at' => ['schedules', 0], 'sentence' => 'settings.schedules.0 must be an object'],
            ['at' => ['schedules', 1, 'a.b'], 'sentence' => 'settings.schedules.1.a.b is not a known key'],
            ['at' => ['schedules', 1, 'cron'], 'sentence' => 'settings.schedules.1.cron must be five fields with one space between them, at most 100 characters'],
            ['at' => ['schedules', 2, 'timezone'], 'sentence' => 'settings.schedules.2.timezone must be a UTF-8 string of at most 100 characters'],
            ['at' => ['refused', 7], 'sentence' => 'settings.refused.7 is not a known reason'],
            ['at' => ['refused', 'rate'], 'sentence' => 'settings.refused.rate must be a string'],
            ['at' => ['trigger', 'when'], 'sentence' => 'settings.trigger.when is not a known key'],
            ['at' => ['trigger', 'listens'], 'sentence' => 'settings.trigger.listens must be 64 hexadecimal characters'],
            ['at' => ['trigger', 'mode'], 'sentence' => 'settings.trigger.mode must be on, off or trial'],
        ], $faults);

        $whole = ['limits', 'budget', 'breaker', 'schedules', 'refused', 'trigger'];
        $this->assertSame(array_map(fn (string $key) => [$key], $whole), array_column(Settings::faults(array_fill_keys($whole, 'x')), 'at'));
    }
}
