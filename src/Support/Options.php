<?php

namespace NeuroMomentum\Plexus\Support;

use Carbon\CarbonInterface;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use Throwable;

/**
 * The values set in the dashboard over the host's config('plexus.…'): a key with a row in plexus_options is the row's
 * value, any other the config's. Scoped: the rows are read once per request or queued job. Without the migration, or
 * when a read throws (reported), every value is the config's, so settings never fail a run.
 */
final class Options
{
    /** The keys under config('plexus') that may be set here. */
    public const OVERRIDABLE = [
        'max_prompt_bytes', 'max_steps', 'evaluations.monthly_limit_usd', 'retention_days', 'abandoned_minutes',
        'digest.to', 'waits.to', 'waits.shown_characters', 'failures.to',
    ];

    /** The minutes after which a run, or an evaluation, with no ending is abandoned when the setting is not a positive whole number. */
    public const int ABANDONED_MINUTES = 15;

    /** The characters of a text the mail of a wait holds when the setting is not a positive whole number. */
    public const int SHOWN_CHARACTERS = 20000;

    private ?bool $migrated = null;

    private ?bool $optionsThere = null;

    /** @var array<string, Option>|null the rows of plexus_options, keyed by key */
    private ?array $rows = null;

    /** The value set here, else config("plexus.{$key}"); a stored null is no value set. */
    public function get(string $key): mixed
    {
        $row = $this->row($key);

        return $row === null || $row->value === null ? PlexusConfig::configured($key) : $row->value;
    }

    /** The most steps a run may take, as it is set now. */
    public function maxSteps(): int
    {
        return (int) $this->get('max_steps');
    }

    /**
     * The addresses of an address setting (digest.to, waits.to, failures.to) as get() reads it: a string parted by
     * commas or a list of strings, each trimmed, the empty dropped. Any other value is none.
     *
     * @return list<string>
     */
    public function addresses(string $key): array
    {
        $value = $this->get($key);
        $parts = match (true) {
            is_string($value) => explode(',', $value),
            is_array($value) => array_filter($value, is_string(...)),
            default => [],
        };

        return array_values(array_filter(array_map('trim', $parts), fn (string $address) => $address !== ''));
    }

    /**
     * The abandoned minutes: abandoned_minutes, or 15 when it is not a positive whole number. A run with no ending is
     * abandoned once the later of its start and its taking on after a wait was these minutes ago or more, an evaluation
     * with no ending only once it is older than them.
     */
    public function abandonedMinutes(): int
    {
        return PositiveInt::of($this->get('abandoned_minutes')) ?? self::ABANDONED_MINUTES;
    }

    /** A value of waits.shown_characters as it is read: a positive whole number, else 20000. */
    public static function shownFrom(mixed $value): int
    {
        return PositiveInt::of($value) ?? self::SHOWN_CHARACTERS;
    }

    /** The most characters of a text the mail of a wait holds: waits.shown_characters, or 20000 when it is not a positive whole number. */
    public function shownCharacters(): int
    {
        return self::shownFrom($this->get('waits.shown_characters'));
    }

    /**
     * Where the value comes from: set here, when and by whom (null from the console and from code), or the config.
     *
     * @return array{from: 'here'|'config', at: ?CarbonInterface, actor: ?string}
     */
    public function source(string $key): array
    {
        $row = $this->row($key);

        return $row === null
            ? ['from' => 'config', 'at' => null, 'actor' => null]
            : ['from' => 'here', 'at' => $row->updated_at, 'actor' => $row->actor];
    }

    /** Whether the three tables are there. A check that throws is reported and answers no. */
    public function migrated(): bool
    {
        return $this->migrated ??= $this->tablesThere();
    }

    /**
     * A sha256 of both tables' rows and the greatest plexus_option_changes id, read afresh at each ask. A write
     * compares its page's stamp with this one, asked with $locked in its transaction: every row is read for update,
     * plexus_options first. Each write adds a change, so the stamp moves even for a value set back within a second.
     */
    public function stamp(bool $locked = false): string
    {
        $read = function ($query) use ($locked) {
            return $locked ? $query->lockForUpdate() : $query;
        };

        [$options, $models, $last] = $this->migrated() ? [
            $read(Option::query()->orderBy('id'))->get()->all(),
            $read(CatalogModel::query()->orderBy('id'))->get()->all(),
            // The greatest id as the last row read, not as max(): PostgreSQL refuses FOR UPDATE with an aggregate.
            // A tool's limits are the page Tools' own, each under a stamp of its own.
            $read(OptionChange::query()->where('subject', 'not like', OptionChange::TOOL.'%')->orderByDesc('id')->limit(1))->value('id'),
        ] : [[], [], null];

        return hash('sha256', Canonical::json([
            'options' => array_map(fn (Option $row) => [$row->getKey(), $row->key, $row->value, $row->updated_at?->getTimestamp()], $options),
            'models' => array_map(fn (CatalogModel $row) => [$row->getKey(), $row->model, $row->provider, $row->prices, $row->added, $row->off, $row->is_default, $row->updated_at?->getTimestamp(), ...self::temperatureOf($row)], $models),
            'change' => $last === null ? null : (int) $last,
        ]));
    }

    /**
     * A model's temperature in its row's part of the stamp, given only where one is set, so a row with none is
     * stamped as one from before the column. Asked of the attributes, as the column may not be migrated yet.
     *
     * @return list<float>
     */
    private static function temperatureOf(CatalogModel $row): array
    {
        $temperature = $row->getAttributes()['temperature'] ?? null;

        return $temperature === null ? [] : [(float) $temperature];
    }

    private function row(string $key): ?Option
    {
        if (! in_array($key, self::OVERRIDABLE, true)) {
            throw new \InvalidArgumentException("{$key} is not a value that can be set here.");
        }

        return $this->rows()[$key] ?? null;
    }

    /** @return array<string, Option> */
    private function rows(): array
    {
        if ($this->rows !== null) {
            return $this->rows;
        }
        // The schema is asked first: a failed statement aborts PostgreSQL's transaction, and the run's may be open.
        if (! $this->optionsThere()) {
            return $this->rows = [];
        }

        try {
            return $this->rows = Option::query()->orderBy('id')->get()->keyBy('key')->all();
        } catch (Throwable $e) {
            report($e);

            return $this->rows = [];
        }
    }

    private function optionsThere(): bool
    {
        // A check that already answered no is not asked, nor reported, twice. A table seen once is remembered in the
        // cache, so later requests do not ask the schema.
        return $this->optionsThere ??= $this->migrated !== false
            && RememberedTables::tableThere('plexus:options-table', Option::class);
    }

    private function tablesThere(): bool
    {
        return $this->has(fn ($schema) => $schema->hasTable((new Option)->getTable())
            && $schema->hasTable((new CatalogModel)->getTable())
            && $schema->hasTable((new OptionChange)->getTable()));
    }

    private function has(callable $ask): bool
    {
        try {
            return $ask((new Option)->getConnection()->getSchemaBuilder());
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }
}
