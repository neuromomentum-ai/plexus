<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Models\ToolLimit;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Tools\ToolLimits;

/** Saves what the page Tools sets of one tool, from the stamp of that tool's row, as a change of the settings. */
final class ToolLimitsWriting
{
    public const STALE = 'The limits of this tool have been changed since the page read them: read them again.';

    public const UNMIGRATED = 'The limits of tools need tables that are not in this database yet. Run php artisan migrate.';

    public const UNSOUND = 'The limits have problems.';

    /** Of a name the column `tool` cannot hold. */
    public const LONG_NAME = 'Limits cannot be set for a tool whose name is longer than '.Lengths::LINE.' characters.';

    private const WRONG = [
        'most_calls' => 'most_calls must be a whole number from 1 to '.self::MOST_CALLS.', or null.',
        'call_usd' => 'call_usd must be a number from 0 to '.self::MOST_USD.' with at most six decimals, or null.',
        'evaluated' => 'evaluated must be true or false.',
        'instead' => 'instead must be the text a step is given while the tool is not called, of at most '.self::MOST_CHARACTERS.' characters.',
        'stamp' => PageStamp::REFUSED.'.',
    ];

    private const MOST_CALLS = 1_000_000;

    private const MOST_USD = 1000;

    private const MOST_CHARACTERS = 20_000;

    /** Whether the limits can be read and a change of them written down. */
    public static function migrated(): bool
    {
        return ToolLimit::migrated() && app(Options::class)->migrated();
    }

    /** What a save of the tool is compared with: its row, or that it has none. */
    public static function stamp(string $tool, ?ToolLimit $row): string
    {
        $held = $row === null ? null : [$row->getKey(), ToolLimits::said($row), $row->updated_at?->getTimestamp()];

        return hash('sha256', Canonical::json(['tool' => $tool, 'row' => $held]));
    }

    /**
     * What is wrong with the body, by its field.
     *
     * @return array<string, list<string>>
     */
    public static function problems(array $body): array
    {
        $sound = [
            'most_calls' => self::isCount($body['most_calls'] ?? null),
            'call_usd' => self::isPrice($body['call_usd'] ?? null),
            'evaluated' => is_bool($body['evaluated'] ?? null),
            'instead' => ($body['evaluated'] ?? null) !== false || self::isText($body['instead'] ?? null),
            'stamp' => PageStamp::reads($body['stamp'] ?? null),
        ];

        $problems = [];
        foreach ($sound as $key => $is) {
            if ($key !== 'stamp' && ! array_key_exists($key, $body)) {
                $problems[$key] = ["{$key} must be given."];
            } elseif (! $is) {
                $problems[$key] = [self::WRONG[$key]];
            }
        }

        return $problems + SettingsTransaction::unknown($body, array_keys(self::WRONG));
    }

    private static function isCount(mixed $calls): bool
    {
        return $calls === null || (is_int($calls) && $calls >= 1 && $calls <= self::MOST_CALLS);
    }

    private static function isPrice(mixed $usd): bool
    {
        return $usd === null
            || ((is_int($usd) || is_float($usd)) && $usd >= 0 && $usd <= self::MOST_USD && round($usd, 6) === (float) $usd);
    }

    private static function isText(mixed $instead): bool
    {
        return is_string($instead) && trim($instead) !== '' && mb_strlen($instead) <= self::MOST_CHARACTERS;
    }

    /**
     * Saves a sound body: a row with nothing left set is removed, and limits saved as they stand are no change.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function save(string $tool, array $body): array
    {
        $locked = fn (): ?ToolLimit => ToolLimit::query()->where('tool', $tool)->lockForUpdate()->first();

        return SettingsTransaction::write('tools', $body['stamp'], fn () => self::stamp($tool, $locked()), self::STALE, function () use ($tool, $body, $locked): null {
            $row = $locked();
            $before = $row === null ? null : ToolLimits::said($row);
            $after = [
                'most_calls' => $body['most_calls'],
                'call_usd' => $body['call_usd'] === null ? null : (float) $body['call_usd'],
                'evaluated' => $body['evaluated'],
                'instead' => $body['evaluated'] ? null : $body['instead'],
            ];
            $after = $after === ToolLimits::NONE ? null : $after;
            if ($after === $before) {
                return null;
            }

            SettingsTransaction::recorded(mb_substr(OptionChange::TOOL.$tool, 0, 255), $before, $after);
            if ($after === null) {
                $row->delete();
            } else {
                ($row ?? new ToolLimit(['tool' => $tool]))->fill($after + SettingsAuthor::current())->save();
            }

            return null;
        }, fn () => [], [ToolLimits::class]);
    }
}
