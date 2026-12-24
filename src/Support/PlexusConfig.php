<?php

namespace NeuroMomentum\Plexus\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The readers of config('plexus.…'): each reads config() at its call and holds nothing, since a host may change a
 * setting at run time. Hooks\Config and Queued\Config read the keys that are their own; every other read is here.
 * Where two places read one key differently, each reading has its own reader.
 */
final class PlexusConfig
{
    /** The bound of a chain of runs when none is set. */
    public const CHAIN_DEPTH = 5;

    /** The deepest a chain may be bound to. */
    public const CHAIN_DEEPEST = 20;

    /** The connection Plexus's tables are on: plexus.connection as written; null names the application's default. */
    public static function connection(): ?string
    {
        return config('plexus.connection');
    }

    /** The database connection of Plexus's tables. */
    public static function db(): Connection
    {
        return DB::connection(self::connection());
    }

    /** The schema builder of that connection. */
    public static function schema(): Builder
    {
        return Schema::connection(self::connection());
    }

    /** plexus.path as written; Dashboard\Address reads it into a prefix. */
    public static function path(): mixed
    {
        return config('plexus.path');
    }

    /** plexus.domain as written. */
    public static function domain(): mixed
    {
        return config('plexus.domain');
    }

    /** plexus.middleware as written. */
    public static function middleware(): mixed
    {
        return config('plexus.middleware');
    }

    /** plexus.back as written; ShellController reads it into a way back. */
    public static function back(): mixed
    {
        return config('plexus.back');
    }

    /** plexus.queue.connection as written. */
    public static function queueConnection(): mixed
    {
        return config('plexus.queue.connection');
    }

    /**
     * plexus.queue.connection, else queue.default when it is null, '' or any other empty value: the connection a job
     * handed over on queueConnection() goes to, as Laravel's queue manager reads it (when the setting is null, unless a
     * queue route names the job's class), and the one Worker::works() asks of where no route names another.
     */
    public static function queueConnectionOrDefault(): mixed
    {
        return config('plexus.queue.connection') ?: config('queue.default');
    }

    /** plexus.queue.name as written. */
    public static function queueName(): mixed
    {
        return config('plexus.queue.name');
    }

    /** Whether a step's input and error are masked: plexus.redact_steps read as a boolean, false when absent. */
    public static function redactSteps(): bool
    {
        return filter_var(config('plexus.redact_steps', false), FILTER_VALIDATE_BOOL);
    }

    /** Whether the dashboard keeps a person's unsaved edits in their browser: plexus.unsaved_edits is not false. */
    public static function unsavedEdits(): bool
    {
        return config('plexus.unsaved_edits', true) !== false;
    }

    /** The host's prices by model, as an array whatever is written. */
    public static function prices(): array
    {
        return (array) config('plexus.prices', []);
    }

    /** The host's prices by model as written, [] when absent: what Prices::find() reads. */
    public static function pricesAsWritten(): mixed
    {
        return config('plexus.prices') ?? [];
    }

    /** The host's efforts, as an array whatever is written. */
    public static function efforts(): array
    {
        return (array) config('plexus.efforts', []);
    }

    /** The host's highest temperatures by model, as an array whatever is written. */
    public static function temperatures(): array
    {
        return (array) config('plexus.temperatures', []);
    }

    /** The settings of models the host names beyond effort and temperature, as an array whatever is written. */
    public static function modelSettings(): array
    {
        return (array) config('plexus.model_settings', []);
    }

    /** The directories of SKILL.md files, as an array whatever is written; each place keeps its own filter of what is a path. */
    public static function skillPaths(): array
    {
        return (array) config('plexus.skills.paths', []);
    }

    /** The seconds a source's answer is kept; null when it is not a positive whole number (then nothing is kept). */
    public static function sourceCacheSeconds(): ?int
    {
        return PositiveInt::of(config('plexus.source_cache_seconds'));
    }

    /** The feeds the host names, by name; [] when what is written is not an array. */
    public static function feeds(): array
    {
        $configured = config('plexus.feeds', []);

        return is_array($configured) ? $configured : [];
    }

    /** plexus.digest.per_mail as a whole number. */
    public static function digestPerMail(): int
    {
        return (int) config('plexus.digest.per_mail');
    }

    /** plexus.digest.mails as a whole number. */
    public static function digestMails(): int
    {
        return (int) config('plexus.digest.mails');
    }

    /** config('plexus.chain.max_depth') as a whole number from 1 to 20; 5 when it is absent or no whole number. */
    public static function chainMaxDepth(): int
    {
        $written = config('plexus.chain.max_depth');
        if (is_string($written) && preg_match('/^\s*-?\d+\s*$/', $written) === 1) {
            $written = (int) $written;
        }
        if (is_float($written) && is_finite($written) && floor($written) === $written) {
            $written = (int) max(-1.0, min(21.0, $written));
        }

        return is_int($written) ? max(1, min(self::CHAIN_DEEPEST, $written)) : self::CHAIN_DEPTH;
    }

    /** config('plexus.chain.budget') in US dollars: a number above 0, also written as a string; anything else is none. */
    public static function chainBudget(): ?float
    {
        $written = config('plexus.chain.budget');
        if (! is_numeric($written)) {
            return null;
        }
        $budget = (float) $written;

        return is_finite($budget) && $budget > 0 ? $budget : null;
    }

    /** config("plexus.{$key}") as written, for a key of Options::OVERRIDABLE: what Options falls back to and the settings page shows. */
    public static function configured(string $key): mixed
    {
        return config("plexus.{$key}");
    }
}
