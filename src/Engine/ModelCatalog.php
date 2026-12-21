<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\RememberedTables;
use Throwable;

/**
 * The models a node may name and their prices: rows of plexus_catalog_models, then config('plexus.prices'), then the
 * catalog Plexus brings (resources/models), by source in that order and within a source by the ids given. Bound
 * scoped: rows are read once per request or job; without the table, or when a check or read throws, there are none.
 */
final class ModelCatalog
{
    /** The key path of a node's options that holds an effort, by provider; a provider not here has no choice. */
    private const PATHS = ['anthropic' => ['output_config', 'effort'], 'openai' => ['reasoning', 'effort']];

    /** The ids of Anthropic's models laravel/ai sends a temperature, as its supportsSamplingParameters() reads them. */
    public const SDK_SENDS = '/^claude-(3-|(opus|sonnet|haiku)-4(-[0-6])?(-\d{8})?$)/';

    /** @var array<string, array{provider: string, prices: array{input: float, output: float, cache_read: float, cache_write: float}, efforts: list<string>}>|null the files' models, read once a process */
    private static ?array $files = null;

    /** @var array<string, array{provider: string, prices: array{input: float, output: float, cache_read: float, cache_write: float}, efforts: list<string>}> */
    private array $listed;

    /** @var array<string, CatalogModel>|null the rows, keyed by model */
    private ?array $rows = null;

    /**
     * @param  list<array{model: string, provider: string, input: float, output: float, cache_read: float, cache_write: float, efforts?: list<string>}>|null  $listed
     *                                                                                                                                                                 the catalog to bring, in the files' shape; null brings the files'
     */
    public function __construct(?array $listed = null)
    {
        $this->listed = $listed === null ? self::files() : self::keyed($listed);
    }

    /**
     * This catalog over rows its caller read (a write reads them for update, as it decides from them), so the table is
     * not asked again.
     *
     * @param  list<CatalogModel>  $rows
     */
    public function over(array $rows): self
    {
        $copy = clone $this;
        $copy->rows = [];
        foreach ($rows as $row) {
            $copy->rows[(string) $row->model] = $row;
        }

        return $copy;
    }

    /**
     * Every model of the three sources, sorted by id. `provider` is null when neither Plexus's list nor a row gives
     * one, `prices` when it has none (a config entry of [] is all zero). `under` is what lies beneath what a row sets
     * here (the config's entry, else Plexus's), null for a model only a row names.
     *
     * @return list<array{model: string, provider: ?string, prices: ?array, from: 'plexus'|'config'|'here', under: 'plexus'|'config'|null, added: bool, off: bool, default: bool, at: ?string, actor: ?string, temperature: ?float, temperature_here: ?float, temperature_by_sdk: bool}>
     */
    public function all(): array
    {
        $all = [];
        foreach ($this->listed as $id => $entry) {
            $all[$id] = [...self::blank((string) $id, 'plexus'), 'provider' => $entry['provider'], 'prices' => $entry['prices']];
        }
        foreach (PlexusConfig::prices() as $id => $prices) {
            $id = (string) $id;
            // An entry of null is no price, even for a model the catalog prices: the host's word.
            $all[$id] = [...($all[$id] ?? self::blank($id, 'config')), 'prices' => $prices, 'from' => 'config', 'under' => 'config'];
        }
        foreach ($this->rows() as $id => $row) {
            $entry = $all[$id] ?? self::blank((string) $id, 'here');
            if ($row->prices !== null) {
                $entry['prices'] = $row->prices;
                $entry['from'] = 'here';
            }
            $all[$id] = [
                ...$entry,
                'provider' => $row->provider ?? $entry['provider'],
                'added' => (bool) $row->added,
                'off' => (bool) $row->off,
                'default' => (bool) $row->is_default,
                'at' => $row->updated_at?->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
                'actor' => $row->actor,
            ];
        }
        ksort($all, SORT_STRING);

        return array_map(fn (array $entry) => [...$entry, 'temperature' => $this->highest($entry['model']), 'temperature_here' => $this->setHere($entry['model']), 'temperature_by_sdk' => $this->byTheSdk($entry['model'], $entry['provider'])], array_values($all));
    }

    /** @return list<string> the ids a node may be given: every model but those turned off, sorted */
    public function choosable(): array
    {
        $models = array_column(array_filter($this->all(), fn (array $model) => ! $model['off']), 'model');
        sort($models, SORT_STRING);

        return $models;
    }

    /**
     * The highest temperature the model takes, null for none: for a model the SDK decides 1 or none by its rule, for
     * any other the value set here, else the config's. A model turned off is answered as any other.
     */
    public function highest(?string $model): ?float
    {
        if ($model === null) {
            return null;
        }
        if ($this->byTheSdk($model)) {
            return preg_match(self::SDK_SENDS, $model) === 1 ? 1.0 : null;
        }

        $set = $this->setHere($model);
        if ($set !== null) {
            return $set;
        }

        $config = PlexusConfig::temperatures();

        return array_key_exists($model, $config) && is_numeric($config[$model]) ? (float) $config[$model] : null;
    }

    /** The highest temperature the model's row sets here, to two decimals as the column keeps it; null for none. */
    private function setHere(string $model): ?float
    {
        // Asked of the attributes first: before the column's migration a host that refuses a missing attribute throws.
        $set = ($this->rows()[$model] ?? null)?->getAttributes()['temperature'] ?? null;

        return $set === null ? null : round((float) $set, 2);
    }

    /**
     * The temperature a call sends the model: a stored int or float from 0 to the highest it takes. Anything else, a
     * model that takes none and no model at all are sent none; so is a model the SDK decides for whose options hold a
     * thinking that is on (an array whose type is not disabled), which the provider refuses. A model turned off counts.
     */
    public function sent(mixed $stored, ?string $model, mixed $options = null): ?float
    {
        if ((! is_int($stored) && ! is_float($stored)) || $stored < 0) {
            return null;
        }
        $thinking = is_array($options) ? ($options['thinking'] ?? null) : null;
        if (is_array($thinking) && ($thinking['type'] ?? null) !== 'disabled' && $this->byTheSdk($model)) {
            return null;
        }
        $highest = $this->highest($model);

        return $highest !== null && $stored <= $highest ? (float) $stored : null;
    }

    /**
     * Whether the SDK's rule decides the temperature: the provider is anthropic, or none and the id is claude-. A
     * $provider given is the one the model's row will have, in the place of the catalog's.
     */
    public function byTheSdk(?string $model, ?string $provider = null): bool
    {
        if ($model === null) {
            return false;
        }
        $provider ??= $this->rows()[$model]->provider ?? $this->listed[$model]['provider'] ?? null;

        return $provider === 'anthropic' || ($provider === null && str_starts_with($model, 'claude-'));
    }

    /** The model set here as the default, unless it is turned off; null when none is. */
    public function default(): ?string
    {
        foreach ($this->rows() as $row) {
            if ($row->is_default && ! $row->off) {
                return (string) $row->model;
            }
        }

        return null;
    }

    /**
     * The efforts each model a node may choose takes, sorted by id, with the key path of its options that holds one.
     * Values come from the model's plexus.efforts config entry (null: none), else from the catalog Plexus brings.
     * A model with no values, or of a provider with no known path, has no entry.
     *
     * @return list<array{model: string, provider: string, path: list<string>, values: list<string>}>
     */
    public function efforts(): array
    {
        $config = PlexusConfig::efforts();

        $efforts = [];
        foreach ($this->all() as $model) {
            if ($model['off']) {
                continue;
            }
            $id = $model['model'];
            $entry = array_key_exists($id, $config) ? (is_array($config[$id]) ? $config[$id] : []) : null;
            $given = $entry === null ? ($this->listed[$id]['efforts'] ?? []) : (array) ($entry['values'] ?? []);

            $values = array_values(array_unique(array_filter($given, fn ($value) => is_string($value) && $value !== '')));
            $provider = $model['provider'] ?? (is_string($entry['provider'] ?? null) ? $entry['provider'] : null);
            if ($values === [] || $provider === null || ! isset(self::PATHS[$provider])) {
                continue;
            }

            $efforts[] = ['model' => $id, 'provider' => $provider, 'path' => self::PATHS[$provider], 'values' => $values];
        }

        return $efforts;
    }

    /**
     * The prices of the first of the ids that has some, by source: set here, then the config, then the catalog Plexus
     * brings. A config entry of null is no price and the catalog is then not asked for that id.
     *
     * @return array<string, int|float>|null
     */
    public function priceOf(?string ...$ids): ?array
    {
        $ids = array_values(array_filter($ids, fn (?string $id) => $id !== null));

        $rows = $this->rows();
        foreach ($ids as $id) {
            if (isset($rows[$id]) && $rows[$id]->prices !== null) {
                return $rows[$id]->prices;
            }
        }

        $prices = PlexusConfig::pricesAsWritten();
        foreach ($ids as $id) {
            if (isset($prices[$id])) {
                return $prices[$id];
            }
        }

        foreach ($ids as $id) {
            // An entry of null in the config is the host's word that the model has no price: the catalog is not asked.
            if (isset($this->listed[$id]) && ! array_key_exists($id, $prices)) {
                return $this->listed[$id]['prices'];
            }
        }

        return null;
    }

    /** @return array<string, CatalogModel> */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        // The schema is asked first: a failed statement aborts PostgreSQL's transaction, and the run's may be open.
        if (! $this->tableThere()) {
            return $this->rows = [];
        }

        try {
            return $this->rows = CatalogModel::query()->orderBy('id')->get()->keyBy('model')->all();
        } catch (Throwable $e) {
            report($e);

            return $this->rows = [];
        }
    }

    /** Whether plexus_catalog_models is there, or was seen once. A check that throws is reported and answers no. */
    private function tableThere(): bool
    {
        return RememberedTables::there('plexus:catalog-table', function () {
            try {
                $model = new CatalogModel;

                return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable());
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    /** Whether plexus_catalog_models has its column temperature, or was seen to once. A check that throws is no. */
    public static function temperatureThere(): bool
    {
        return RememberedTables::there('plexus:catalog-temperature', function () {
            try {
                $model = new CatalogModel;

                return $model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'temperature');
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    /** @return array{model: string, provider: ?string, prices: ?array, from: 'plexus'|'config'|'here', under: 'plexus'|'config'|null, added: bool, off: bool, default: bool, at: ?string, actor: ?string} */
    private static function blank(string $id, string $from): array
    {
        return ['model' => $id, 'provider' => null, 'prices' => null, 'from' => $from, 'under' => $from === 'here' ? null : $from, 'added' => false, 'off' => false, 'default' => false, 'at' => null, 'actor' => null];
    }

    /** @return array<string, array{provider: string, prices: array{input: float, output: float, cache_read: float, cache_write: float}, efforts: list<string>}> */
    private static function files(): array
    {
        if (self::$files !== null) {
            return self::$files;
        }

        $listed = [];
        foreach (glob(dirname(__DIR__, 2).'/resources/models/*.php') ?: [] as $file) {
            array_push($listed, ...(require $file));
        }

        return self::$files = self::keyed($listed);
    }

    /**
     * @param  list<array{model: string, provider: string, input: float, output: float, cache_read: float, cache_write: float, efforts?: list<string>}>  $listed
     * @return array<string, array{provider: string, prices: array{input: float, output: float, cache_read: float, cache_write: float}, efforts: list<string>}>
     */
    private static function keyed(array $listed): array
    {
        $keyed = [];
        foreach ($listed as $entry) {
            $keyed[$entry['model']] = [
                'provider' => $entry['provider'],
                'prices' => ['input' => $entry['input'], 'output' => $entry['output'], 'cache_read' => $entry['cache_read'], 'cache_write' => $entry['cache_write']],
                'efforts' => $entry['efforts'] ?? [],
            ];
        }

        return $keyed;
    }
}
