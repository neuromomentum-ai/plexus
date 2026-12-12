<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Engine\ModelCatalog;
use NeuroMomentum\Plexus\Models\CatalogModel;
use NeuroMomentum\Plexus\Models\Option;
use NeuroMomentum\Plexus\Models\OptionChange;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

/**
 * Saves what the Settings page sets: in one transaction that reads both settings tables and the last change for update
 * (plexus_options first, as every write), compares the stamp the page read, writes the rows and one change row for each
 * thing changed, crediting who made it and how ({@see SettingsAuthor}). The values and models held for the request are
 * forgotten after it, so what is read next is what was saved.
 */
final class SettingsWriting
{
    public const STALE = 'These settings were saved after you opened them: read them again.';

    public const UNMIGRATED = "Run php artisan migrate: the settings' tables are missing.";

    public const UNSOUND = 'The settings have problems.';

    public const STAMP = 'stamp must be the stamp the page read.';

    /** Each value's label on the page; the part before its unit names it in the changes. */
    public const LABELS = [
        'max_prompt_bytes' => 'The most a model call may send, in bytes',
        'max_steps' => 'The most steps a run may take',
        'evaluations.monthly_limit_usd' => 'Evaluations may spend a month, USD',
        'retention_days' => 'Runs are kept, days',
        'abandoned_minutes' => 'A run is abandoned after, minutes',
        'digest.to' => 'The weekly digest goes to',
        'waits.to' => 'A wait for a person is mailed to',
    ];

    public const MODEL_UNSOUND = 'The model has problems.';

    private const ADDRESSED = ['digest.to', 'waits.to'];

    private const WHOLE = ['max_prompt_bytes', 'max_steps', 'retention_days', 'abandoned_minutes'];

    /** The four prices of a model, in USD per million tokens, in the order they are stored. */
    private const PRICES = ['input', 'output', 'cache_read', 'cache_write'];

    /** The keys of a model's add, and of its change, the stamp beside them. */
    private const ADDING = ['stamp', 'model', 'provider', 'prices', 'default'];

    private const CHANGING = ['stamp', 'provider', 'prices', 'off', 'default', 'back'];

    /** How many times a write is tried when the database refuses it for another's (a deadlock, SQLite's lock). */
    private const ATTEMPTS = 3;

    public static function turnedOff(string $key): string
    {
        // The label without its unit, as the changes name the value.
        return self::subject($key).' is changed here, never turned off: set a value, or go back to the value in config/plexus.php.';
    }

    public static function taken(string $model): string
    {
        return "{$model} is already in the catalog. Edit its prices there.";
    }

    public static function isDefault(string $model): string
    {
        return "{$model} is the default: make another model the default first.";
    }

    public static function offModel(string $model): string
    {
        return "{$model} is turned off: turn it on before making it the default.";
    }

    public static function unknownModel(string $model): string
    {
        return "There is no model {$model} in the catalog.";
    }

    public static function notAdded(string $model): string
    {
        return "{$model} was not added here: it can only be turned off.";
    }

    public static function nothingSet(string $model): string
    {
        return "{$model} has nothing set here.";
    }

    public static function addedHere(string $model): string
    {
        return "{$model} was added here: remove it instead.";
    }

    /**
     * The refusal of a remove: what names the model, as "decide v2 (answer)" for a node and "decide's case set" for a
     * judge, in the order {@see ModelUses} gives them.
     *
     * @param  array{nodes: list<array{flow: string, version: int, node: string}>, judges: list<string>}  $uses
     */
    public static function named(string $model, array $uses): string
    {
        $names = [
            ...array_map(fn (array $node) => "{$node['flow']} v{$node['version']} ({$node['node']})", $uses['nodes']),
            ...array_map(fn (string $flow) => "{$flow}'s case set", $uses['judges']),
        ];
        $last = array_pop($names);
        $list = $names === [] ? $last : implode(', ', $names).' and '.$last;

        return "{$model} is named by {$list}: it can only be turned off.";
    }

    /** The name of a value in the changes: its label without the unit after its comma. */
    public static function subject(string $key): string
    {
        return explode(', ', self::LABELS[$key])[0];
    }

    /**
     * What is wrong with the values sent, by key, each a list of sentences: a key that cannot be set here, an empty value
     * or zero (a value is changed here, never turned off), and a value the config's own comment would refuse. Null is
     * "back to config" and always sound.
     *
     * @return array<string, list<string>>
     */
    public static function valueProblems(mixed $values): array
    {
        if (! is_array($values) || ($values !== [] && array_is_list($values))) {
            return ['values' => ['values must be an object.']];
        }

        $problems = [];
        foreach ($values as $key => $value) {
            $key = (string) $key;
            if (! in_array($key, Options::OVERRIDABLE, true)) {
                $problems[$key] = ["{$key} is not a known key."];

                continue;
            }
            if ($value === null) {
                continue;
            }
            if ($value === 0 || $value === 0.0 || (is_string($value) && trim($value) === '')) {
                $problems[$key] = [self::turnedOff($key)];

                continue;
            }

            $label = self::LABELS[$key];
            $sound = match (true) {
                in_array($key, self::WHOLE, true) => is_int($value) && $value > 0,
                $key === 'evaluations.monthly_limit_usd' => (is_int($value) || is_float($value)) && $value > 0 && abs(round($value, 2) - $value) < 1e-9,
                default => self::addresses($value) !== null,
            };
            if (! $sound) {
                $problems[$key] = [match (true) {
                    in_array($key, self::WHOLE, true) => "{$label} must be a whole number above zero.",
                    $key === 'evaluations.monthly_limit_usd' => "{$label} must be a number above zero, with at most two decimals.",
                    default => "{$label} must be one or more e-mail addresses, parted by commas.",
                }];
            }
        }

        return $problems;
    }

    /**
     * What is wrong with a model's add ($adding) or change, by field, each a list of sentences: a key it does not take,
     * an id that is not 1 to 191 characters with no blank, a provider that is not 1 to 64, prices that are not an object
     * of the four prices each at or above zero, a flag that is not true or false, and a `back` sent with anything but the
     * stamp. An add needs its id, provider and its input and output prices; a cache price left out counts as zero. A
     * change's prices are merged over those the model has.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<string, list<string>>
     */
    public static function modelProblems(array $body, bool $adding): array
    {
        $problems = [];
        foreach (array_keys($body) as $key) {
            if (! in_array($key, $adding ? self::ADDING : self::CHANGING, true)) {
                $problems[(string) $key] = ["{$key} is not a known key."];
            }
        }

        if ($adding && (! is_string($body['model'] ?? null) || preg_match('/\A\S{1,191}\z/u', $body['model']) !== 1)) {
            $problems['model'] = ['model must be an id of 1 to 191 characters, with no blank.'];
        }
        if (($adding || array_key_exists('provider', $body)) && (! is_string($body['provider'] ?? null) || preg_match('/\A\S{1,64}\z/u', $body['provider']) !== 1)) {
            $problems['provider'] = ['provider must be a name of 1 to 64 characters, with no blank.'];
        }
        if ($adding || array_key_exists('prices', $body)) {
            $prices = $body['prices'] ?? null;
            if (! is_array($prices) || ($prices !== [] && array_is_list($prices))) {
                $problems['prices'] = ['prices must be an object.'];
            } else {
                // An added model needs its input and output prices; a cache price left out counts as zero, as Prices does.
                foreach (['input', 'output'] as $key) {
                    if ($adding && ! array_key_exists($key, $prices)) {
                        $problems["prices.{$key}"] = ["prices.{$key} must be given."];
                    }
                }
                foreach ($prices as $key => $price) {
                    if (! in_array($key, self::PRICES, true)) {
                        $problems["prices.{$key}"] = ["prices.{$key} is not a price."];
                    } elseif (! (is_int($price) || is_float($price)) || $price < 0) {
                        $problems["prices.{$key}"] = ["prices.{$key} must be a number at or above zero."];
                    }
                }
            }
        }
        foreach (['off', 'default'] as $flag) {
            if (array_key_exists($flag, $body) && ! is_bool($body[$flag]) && ! isset($problems[$flag])) {
                $problems[$flag] = ["{$flag} must be true or false."];
            }
        }
        if (! $adding && array_key_exists('back', $body)) {
            if ($body['back'] !== true) {
                $problems['back'][] = 'back must be true.';
            } elseif (array_diff(array_keys($body), ['stamp', 'back']) !== []) {
                $problems['back'][] = 'back is sent alone, with the stamp.';
            }
        }

        return $problems;
    }

    /**
     * Adds a model to the catalog, sound as {@see modelProblems()} found it: refused when any source already lists its
     * id. Made the default, it takes the default from the model that had it.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function addModel(array $body, string $stamp): array
    {
        return $this->write($stamp, function () use ($body) {
            $model = (string) $body['model'];
            if (in_array($model, array_column(self::catalog()->all(), 'model'), true)) {
                return self::refused(self::taken($model), 'model');
            }

            $default = ($body['default'] ?? false) === true;
            if ($default) {
                self::takeTheDefault($model);
            }
            $after = ['provider' => $body['provider'], 'prices' => self::prices($body['prices']), 'added' => true, 'off' => false, 'default' => $default];
            self::stored($model, null, $after);

            return null;
        });
    }

    /**
     * Changes a model of the catalog: its provider, its prices, turned off or on, made the default or not; or, with
     * `back`, removes what is set here of a model the catalog or the config brings. A row left with nothing set is
     * removed. The default is not turned off, made no default nor sent back, nor a model turned off made the default.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function changeModel(string $model, array $body, string $stamp): array
    {
        return $this->write($stamp, function () use ($model, $body) {
            $entry = collect(self::catalog()->all())->firstWhere('model', $model);
            if ($entry === null) {
                return [404, ['message' => self::unknownModel($model)]];
            }
            $row = CatalogModel::query()->where('model', $model)->lockForUpdate()->first();

            if (($body['back'] ?? false) === true) {
                if ($row === null) {
                    return self::refused(self::nothingSet($model), 'back');
                }
                if ($row->added) {
                    return self::refused(self::addedHere($model), 'back');
                }
                // Going back would take the default away and leave none: the default moves only to another model.
                if ($row->is_default) {
                    return self::refused(self::isDefault($model), 'back');
                }
                self::recorded("Model {$model}", self::state($row), null);
                $row->delete();

                return null;
            }

            $state = self::state($row) ?? ['provider' => null, 'prices' => null, 'added' => false, 'off' => false, 'default' => false];
            // The default is moved by making another model the default, never by leaving none.
            if ($state['default'] && ($body['default'] ?? true) === false) {
                return self::refused(self::isDefault($model), 'default');
            }
            $next = $state;
            if (array_key_exists('provider', $body)) {
                $next['provider'] = $body['provider'];
            }
            if (array_key_exists('prices', $body)) {
                // The prices sent over those the model has, so a price changed alone keeps the others.
                $next['prices'] = self::prices(array_merge($entry['prices'] ?? [], $body['prices']));
            }
            if (array_key_exists('off', $body)) {
                $next['off'] = $body['off'];
            }
            if (array_key_exists('default', $body)) {
                $next['default'] = $body['default'];
            }
            if ($next['off'] && $next['default']) {
                return ($body['off'] ?? false) === true
                    ? self::refused(self::isDefault($model), 'off')
                    : self::refused(self::offModel($model), 'default');
            }

            // Prices equal as numbers (2 and 2.0) are no change: the stored ones are kept as they are, and where none are
            // set here, prices equal to those beneath (the config's, else the catalog's) set none.
            if (self::samePrices($next['prices'], $state['prices'] ?? $entry['prices'])) {
                $next['prices'] = $state['prices'];
            }
            if ($next === $state) {
                return null;
            }

            if ($next['default'] && ! $state['default']) {
                self::takeTheDefault($model);
            }
            if ($next['prices'] !== $state['prices']) {
                self::recorded("Price of {$model}", $entry['prices'], $next['prices']);
            }
            self::stored($model, $row, $next, record: array_diff_key($next, ['prices' => true]) !== array_diff_key($state, ['prices' => true]));

            return null;
        });
    }

    /**
     * Removes a model added here, and so its price: refused for one the catalog or the config brings, which can only be
     * turned off, for the default, and while a node of any version of any flow or a case set's judge names it.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function removeModel(string $model, string $stamp): array
    {
        return $this->write($stamp, function () use ($model) {
            $row = CatalogModel::query()->where('model', $model)->lockForUpdate()->first();
            if (! $row?->added) {
                return in_array($model, array_column(self::catalog()->all(), 'model'), true)
                    ? self::refused(self::notAdded($model), 'model')
                    : [404, ['message' => self::unknownModel($model)]];
            }

            if ($row->is_default) {
                return self::refused(self::isDefault($model), 'model');
            }

            $uses = ModelUses::of($model);
            if ($uses['nodes'] !== [] || $uses['judges'] !== []) {
                $sentence = self::named($model, $uses);

                return [422, ['message' => $sentence, 'problems' => ['model' => [$sentence]], 'uses' => $uses]];
            }

            self::recorded("Model {$model}", self::state($row), null);
            $row->delete();

            return null;
        });
    }

    /**
     * Stores each value sent, sound as {@see valueProblems()} found it, and removes each sent as null. A value sent as it
     * is stored is left as it is, with no change row.
     *
     * @param  array<string, mixed>  $values
     * @return array{0: int, 1: array<string, mixed>} the status and the answer
     */
    public function saveValues(array $values, string $stamp): array
    {
        return $this->write($stamp, function () use ($values) {
            foreach ($values as $key => $value) {
                $key = (string) $key;
                $row = Option::query()->where('key', $key)->lockForUpdate()->first();
                $before = $row?->value;
                $after = $value === null ? null : (in_array($key, self::ADDRESSED, true) ? implode(', ', self::addresses($value)) : $value);
                if ($before === $after) {
                    continue;
                }

                ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
                if ($after === null) {
                    $row->delete();
                } else {
                    // The row read for update, or a new one: never a read that does not lock.
                    ($row ?? new Option(['key' => $key]))->fill(['value' => $after, 'actor' => $actor, 'via' => $via])->save();
                }
                self::recorded(self::subject($key), $before, $after);
            }

            return null;
        });
    }

    /**
     * The one transaction every write runs in: the stamp is read for update and compared, then $change writes, or gives
     * a refusal (a status and its answer) before writing anything. Tried again when the database refuses it for
     * another's write: read again, it finds the stamp moved, and is refused as stale, not as an error.
     *
     * Every write holds the lock `settings` from before its transaction opens to after it commits, so that writes are
     * made one after another even where the rows they lock are not there yet (on PostgreSQL under READ COMMITTED, the
     * first saves on empty tables). On PostgreSQL the transaction is then one inside the lock's own, which is not tried
     * again; holding the lock, no other write of the settings is there to refuse it.
     *
     * @param  \Closure(): (array{0: int, 1: array<string, mixed>}|null)  $change
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function write(string $stamp, \Closure $change): array
    {
        try {
            return app(Lock::class)->hold('settings', fn () => (new Option)->getConnection()->transaction(function () use ($stamp, $change) {
                if (! hash_equals((new Options)->stamp(locked: true), $stamp)) {
                    return [409, ['message' => self::STALE]];
                }

                return $change() ?? [200, ['saved' => true, 'stamp' => (new Options)->stamp(locked: true)]];
            }, self::ATTEMPTS));
        } finally {
            // What the request holds is forgotten, so what it reads next is what was saved.
            app()->forgetInstance(Options::class);
            app()->forgetInstance(ModelCatalog::class);
        }
    }

    /** The catalog over its rows read for update, as a write decides from them. */
    private static function catalog(): ModelCatalog
    {
        return app(ModelCatalog::class)->over(CatalogModel::query()->orderBy('id')->lockForUpdate()->get()->all());
    }

    /** @return array{0: int, 1: array{message: string, problems: array<string, list<string>>}} a refusal of a model's write, its sentence under the field it is of */
    private static function refused(string $sentence, string $field): array
    {
        return [422, ['message' => $sentence, 'problems' => [$field => [$sentence]]]];
    }

    /** The default is taken from each other model that has it, each a change; a row left with nothing set is removed. */
    private static function takeTheDefault(string $model): void
    {
        $others = CatalogModel::query()->where('is_default', true)->where('model', '!=', $model)->orderBy('id')->lockForUpdate()->get();
        foreach ($others as $other) {
            self::stored((string) $other->model, $other, ['default' => false] + self::state($other));
        }
    }

    /**
     * Writes a model's row as $after, or removes it when nothing is left set, and records the change of the model when
     * $record says so.
     *
     * @param  array{provider: ?string, prices: ?array, added: bool, off: bool, default: bool}  $after
     */
    private static function stored(string $model, ?CatalogModel $row, array $after, bool $record = true): void
    {
        $empty = ! $after['added'] && $after['provider'] === null && $after['prices'] === null && ! $after['off'] && ! $after['default'];
        if ($record) {
            self::recorded("Model {$model}", self::state($row), $empty ? null : $after);
        }
        if ($empty) {
            $row?->delete();

            return;
        }

        ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
        ($row ?? new CatalogModel(['model' => $model]))->fill([
            'provider' => $after['provider'],
            'prices' => $after['prices'],
            'added' => $after['added'],
            'off' => $after['off'],
            'is_default' => $after['default'],
            'actor' => $actor,
            'via' => $via,
        ])->save();
    }

    /** @return array{provider: ?string, prices: ?array, added: bool, off: bool, default: bool}|null what is set here of a model; null for no row */
    private static function state(?CatalogModel $row): ?array
    {
        return $row === null ? null : [
            'provider' => $row->provider,
            'prices' => $row->prices,
            'added' => (bool) $row->added,
            'off' => (bool) $row->off,
            'default' => (bool) $row->is_default,
        ];
    }

    /**
     * The four prices in their order, a price left out as zero.
     *
     * @param  array<string, int|float>  $prices
     * @return array{input: int|float, output: int|float, cache_read: int|float, cache_write: int|float}
     */
    private static function prices(array $prices): array
    {
        $all = [];
        foreach (self::PRICES as $key) {
            $all[$key] = $prices[$key] ?? 0;
        }

        return $all;
    }

    /**
     * Whether two sets of prices are the same numbers, a price left out being zero; null is only the same as null.
     *
     * @param  array<string, int|float>|null  $a
     * @param  array<string, int|float>|null  $b
     */
    private static function samePrices(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }
        foreach (self::PRICES as $key) {
            if ((float) ($a[$key] ?? 0) !== (float) ($b[$key] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /** One change row, inside the write's transaction: what it names, what it was and became, who made it and how. */
    private static function recorded(string $subject, mixed $before, mixed $after): void
    {
        ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
        OptionChange::query()->create(['subject' => $subject, 'before' => $before, 'after' => $after, 'actor' => $actor, 'via' => $via]);
    }

    /** @return list<string>|null the addresses parted by commas, trimmed; null when one is no e-mail address */
    private static function addresses(mixed $value): ?array
    {
        if (! is_string($value)) {
            return null;
        }
        $addresses = array_map('trim', explode(',', $value));
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                return null;
            }
        }

        return $addresses;
    }
}
