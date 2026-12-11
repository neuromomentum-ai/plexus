<?php

namespace NeuroMomentum\Plexus\Engine;

use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\RememberedTables;
use Throwable;

/**
 * The models a node may name and their prices, from three sources: the models set in the dashboard (rows of
 * plexus_catalog_models), the host's config('plexus.prices'), and the catalog Plexus brings (resources/models). A price
 * is looked for by source in that order, and within a source by the ids in the order given, so a price set in the
 * config is never passed over for one the catalog brings.
 *
 * Bound scoped: a request and a queued job each read the rows once, at the first ask, with one select on
 * plexus_catalog_models, after one check that it is there until the cache remembers it seen (RememberedTables); no other
 * settings table is asked. Without the table they are not
 * read, and a check or a read that throws is reported and taken as no rows, so the config and the catalog still price.
 */
final class ModelCatalog
{
    /** The key path of a node's options that holds an effort, by provider; a provider not here has no choice. */
    private const PATHS = ['anthropic' => ['output_config', 'effort'], 'openai' => ['reasoning', 'effort']];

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
     * Every model of the three sources, sorted by id: its provider (null when only the config names it and no row sets
     * one), its prices (null when it has none; a config entry of [] is all zero) and where they come from, what lies
     * beneath what is set here (the config's entry, else Plexus's, whatever a row sets; null for a model only a row names,
     * as one added here), and what is set here.
     *
     * @return list<array{model: string, provider: ?string, prices: ?array, from: 'plexus'|'config'|'here', under: 'plexus'|'config'|null, added: bool, off: bool, default: bool, at: ?string, actor: ?string}>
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

        return array_values($all);
    }

    /** @return list<string> the ids a node may be given: every model but those turned off, sorted */
    public function choosable(): array
    {
        $models = array_column(array_filter($this->all(), fn (array $model) => ! $model['off']), 'model');
        sort($models, SORT_STRING);

        return $models;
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
     * The efforts each model a node may choose takes, sorted by id, with the key path of its options that holds one. The
     * values are those of the model's plexus.efforts entry when the config has one (an entry of null: none), else those
     * the catalog Plexus brings; only non-empty strings count, each once, in order. The provider is the catalog's, as
     * all() gives it, a row set here before the brought file; only a model the catalog gives none is read from its config
     * entry, which never overrules one the catalog has. A model with no values, or of a provider with no known path, has
     * no entry.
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
     * The prices of the first of the ids that has some, looked for by source: set here, then the config, then the
     * catalog Plexus brings. A row that sets no prices is no price; a config entry of null is no price, and the catalog
     * is then not asked for that id.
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
