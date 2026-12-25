<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonInterface;
use NeuroMomentum\Plexus\Dashboard\FenceWriting;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\SettingsChange;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * A flow's fences as the dashboard reads them: their keys as stored with the stamp a save is made from, what the
 * flow has spent, the default chain budget, whether it rests, what is wrong with what is stored, and the changes of
 * its settings. A read: nothing is written, and a cache that fails reads as no rest.
 */
final class FenceResource
{
    private const PER_PAGE = 50;

    private const RECENT = 3;

    /** The keys a change tells of, in the order it lists them. */
    private const KEYS = ['limits', 'budget', 'chain_budget', 'breaker', 'time_limit', 'refused', 'schedules', 'trigger'];

    public function __construct(private readonly Breaker $breaker) {}

    /** @return array<string, mixed> */
    public function of(Flow $flow): array
    {
        $settings = is_array($flow->settings) ? $flow->settings : [];
        $fences = [];
        foreach (FenceWriting::KEYS as $key) {
            if (array_key_exists($key, $settings)) {
                $fences[$key] = $settings[$key];
            }
        }

        return [
            // An object even when empty, so that the page reads one shape.
            'settings' => (object) $fences,
            'stamp' => FenceWriting::stamp($flow),
            'spend' => $this->spend($flow),
            'chain_default' => PlexusConfig::chainBudget(),
            'resting_until' => $this->breaker->restingUntil($flow)?->utc()->format('Y-m-d\TH:i:s\Z'),
            'problems' => Settings::problems($settings),
            'changes' => $flow->settingsChanges()->limit(self::RECENT)->get()->map(fn (SettingsChange $change) => $this->change($change))->all(),
        ];
    }

    /** @return array{data: list<array<string, mixed>>, next_page: ?int} */
    public function page(Flow $flow, int $page): array
    {
        // One row past the page says whether another follows, without a count.
        $rows = $flow->settingsChanges()->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return [
            'data' => $rows->take(self::PER_PAGE)->map(fn (SettingsChange $change) => $this->change($change))->values()->all(),
            'next_page' => $rows->count() > self::PER_PAGE ? $page + 1 : null,
        ];
    }

    /**
     * The spend of the UTC day and month, in the budget's currency, and for each whether it holds a model call that had
     * no price, so that its sum is only the least spent.
     *
     * @return array{day: float, month: float, partial: array{day: bool, month: bool}}|null
     */
    private function spend(Flow $flow): ?array
    {
        $budget = $flow->setting('budget');
        if (! is_array($budget) || ! is_numeric($budget['usd_rate'] ?? null)) {
            return null;
        }

        $now = now('UTC');
        $day = $now->copy()->startOfDay();
        $month = $now->copy()->startOfMonth();

        return [
            'day' => round(Spend::of($flow, $day) * (float) $budget['usd_rate'], 2),
            'month' => round(Spend::of($flow, $month) * (float) $budget['usd_rate'], 2),
            'partial' => ['day' => Spend::partial($flow, $day), 'month' => Spend::partial($flow, $month)],
        ];
    }

    /** @return array<string, mixed> */
    private function change(SettingsChange $change): array
    {
        $before = is_array($change->before) ? $change->before : [];
        $after = is_array($change->after) ? $change->after : [];
        $changes = [];
        foreach (self::KEYS as $key) {
            $was = $before[$key] ?? null;
            $became = $after[$key] ?? null;
            if (self::canonical($was) !== self::canonical($became)) {
                $changes[] = ['key' => $key, 'was' => $was, 'became' => $became];
            }
        }

        return [
            'id' => (int) $change->getKey(),
            'at' => $change->created_at instanceof CarbonInterface ? $change->created_at->copy()->utc()->format('Y-m-d\TH:i:s\Z') : null,
            'actor' => $change->actor,
            'via' => $change->via,
            'changes' => $changes,
        ];
    }

    /** A value with the keys of every object in order, so that the same value written in another order is the same. */
    private static function canonical(mixed $value): mixed
    {
        return is_array($value) ? Canonical::sorted($value, SORT_STRING) : $value;
    }
}
