<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Agents\ProviderKeys;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Dashboard\Address;
use NeuroMomentum\Plexus\Dashboard\ModelUses;
use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Evaluation\Spending;
use NeuroMomentum\Plexus\Hooks\Config as Hooks;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The Settings page's reading: the save stamp, whether the tables are there, what the reader may do, each settable
 * value with the config's beside it and its source, the models with how many nodes and judges name each, the
 * providers' keys (the last four characters only to one who may configure) and the wiring, read only.
 */
final class SettingsResource
{
    /** The changes a page of the history holds. */
    public const PER_PAGE = 50;

    public function __construct(
        private readonly Options $options,
        private readonly ModelCatalog $catalog,
        private readonly ProviderKeys $keys,
    ) {}

    /** @return array<string, mixed> */
    public function show(Request $request): array
    {
        // The stamp first, then the rows: a save between the two makes the page's next save stale, never lost.
        $stamp = $this->options->stamp();
        $configure = Abilities::allows($request, 'configurePlexus');
        $models = $this->models();

        return [
            'stamp' => $stamp,
            'migrated' => $this->options->migrated(),
            'can' => ['configure' => $configure],
            'values' => $this->values(),
            'models' => $models,
            'providers' => $this->providers($models, $configure),
            'wiring' => self::wiring(),
        ];
    }

    /**
     * A page of the changes, newest first: when, by whom and how, what it names, what it was and became. None while the
     * tables are missing.
     *
     * @return array{data: list<array{at: ?string, actor: ?string, via: string, subject: string, before: mixed, after: mixed}>, next_page: ?int}
     */
    public function changes(int $page): array
    {
        if (! $this->options->migrated()) {
            return ['data' => [], 'next_page' => null];
        }

        // One row past the page says whether another follows, without a count.
        $rows = OptionChange::query()->orderByDesc('id')->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return [
            'data' => $rows->take(self::PER_PAGE)->map(fn (OptionChange $change) => [
                'at' => $change->created_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'actor' => $change->actor,
                'via' => $change->via,
                'subject' => $change->subject,
                'before' => $change->before,
                'after' => $change->after,
            ])->values()->all(),
            'next_page' => $rows->count() > self::PER_PAGE ? $page + 1 : null,
        ];
    }

    /** @return array<string, array{value: mixed, config: mixed, from: string, at: ?string, actor: ?string, spent?: array{usd: string, partial: bool}}> */
    private function values(): array
    {
        $values = [];
        foreach (Options::OVERRIDABLE as $key) {
            $source = $this->options->source($key);
            $values[$key] = [
                'value' => $this->options->get($key),
                'config' => PlexusConfig::configured($key),
                'from' => $source['from'],
                'at' => $source['at']?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'actor' => $source['actor'],
            ];
        }
        // The ceiling is read beside what evaluations have spent this month, and whether a call had no price, so that
        // the sum is only the least spent.
        $month = Spending::thisMonth();
        $values['evaluations.monthly_limit_usd']['spent'] = ['usd' => $month['usd'], 'partial' => $month['partial']];
        // Where the file holds no positive whole number, config is the default, never null.
        $values['waits.shown_characters']['value'] = $this->options->shownCharacters();
        $values['waits.shown_characters']['config'] = Options::shownFrom($values['waits.shown_characters']['config']);

        return $values;
    }

    /** @return list<array<string, mixed>> the catalog's models, each with how many nodes and judges name it */
    private function models(): array
    {
        $counts = ModelUses::counts();

        return array_map(fn (array $model) => [...$model, 'used_by' => $counts[$model['model']] ?? 0], $this->catalog->all());
    }

    /**
     * Each provider named in config/ai.php, in its order: whether its key is set, its last four characters to one who may
     * configure (null to any other), whether it is the SDK's default, and how many of the catalog's models name it.
     *
     * @param  list<array<string, mixed>>  $models
     * @return list<array{name: string, set: bool, last4: ?string, default: bool, models: int}>
     */
    private function providers(array $models, bool $configure): array
    {
        $default = $this->keys->defaultProvider();

        return array_map(function (string $name) use ($models, $configure, $default) {
            $status = $this->keys->status($name);

            return [
                'name' => $name,
                'set' => (bool) $status['set'],
                // Cut here too, as a ProviderKeys the host binds may answer more than four characters.
                'last4' => $configure && $status['last4'] !== null ? mb_substr((string) $status['last4'], -4) : null,
                'default' => $name === $default,
                'models' => count(array_filter($models, fn (array $model) => $model['provider'] === $name)),
            ];
        }, $this->keys->providers());
    }

    /** @return array{path: ?string, connection: ?string, queue: array{connection: ?string, name: ?string}, hooks: array{path: ?string, max_bytes: int}} */
    private static function wiring(): array
    {
        return [
            'path' => Address::prefix(),
            // The connection Plexus's tables are on: its own, else the application's default.
            'connection' => PlexusConfig::connection() ?? config('database.default'),
            'queue' => ['connection' => PlexusConfig::queueConnection(), 'name' => PlexusConfig::queueName()],
            'hooks' => ['path' => Hooks::path(), 'max_bytes' => Hooks::maxBytes()],
        ];
    }
}
