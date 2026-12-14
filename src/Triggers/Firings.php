<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use JsonException;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;
use Throwable;
use UnexpectedValueException;

/**
 * From an event of a registered source to its handling after the commit. What is thrown on the way is reported.
 * Its constructor takes nothing: it is made inside the host's save, where no catch would hold what that throws.
 */
class Firings
{
    /** How many without() are running, one inside another. */
    private int $silent = 0;

    /** While a firing is handled, the id of the run being played as that began, 0 for none; null while none is. */
    private ?int $handling = null;

    /** Runs $work; no firing raised inside it is heard. Answers what $work answers. */
    public function without(Closure $work): mixed
    {
        $this->silent++;
        try {
            return $work();
        } finally {
            $this->silent--;
        }
    }

    /** @param  string  $event  created, updated or deleted */
    public function ofRecord(string $event, Model $model): void
    {
        $this->hear(
            fn () => app(Registry::class)->recordsOf($model::class),
            fn (RecordSource $source, ?Origin $origin) => $this->capturedRecord($source, $event, $model, $origin),
            fn () => $model->getConnection()->getName(),
        );
    }

    /** @param  string  $class  the class the event was listened to under: its own, or an interface it implements */
    public function ofEvent(string $class, object $event): void
    {
        $this->hear(
            fn () => app(Registry::class)->eventsOf($class),
            fn (EventSource $source, ?Origin $origin) => $this->capturedEvent($source, $event, $origin),
            fn () => null,
        );
    }

    /** What becomes of one firing once its event's change is committed: the mode of each listening trigger says. */
    public function handle(#[\SensitiveParameter] Fired $fired): void
    {
        foreach (Listeners::of($fired->kind, $fired->source) as $row) {
            try {
                $this->handleFor($row, $fired);
            } catch (Throwable $failure) {
                $this->report($failure);
            }
        }
    }

    private function handleFor(Listener $row, #[\SensitiveParameter] Fired $fired): void
    {
        $flow = Flow::query()->with('activeVersion')->find($row->flow_id);
        $version = $flow?->activeVersion;
        $trigger = $version === null ? null : Trigger::of($version);
        // The row may be behind the version: it is read before it, and a host may write active_version_id itself.
        if ($trigger === null || [$trigger->kind, $trigger->source] !== [$fired->kind, $fired->source]) {
            return;
        }
        if ($fired->kind === StartedBy::RECORD && ! in_array($fired->event, $trigger->on, true)) {
            return;
        }

        match (Mode::of($flow, $trigger, app(Registry::class))) {
            Mode::ON => $this->ask($flow, $trigger, $fired),
            Mode::TRIAL => $this->record($row, $version, $fired),
            Mode::OFF => null,
        };
    }

    /** Asks for a run; of the starts refused for one reason in a minute, the first is stored and its ending raised. */
    private function ask(Flow $flow, Trigger $trigger, #[\SensitiveParameter] Fired $fired): void
    {
        if (! Worker::works(RunQueued::class)) {
            return;
        }

        app(QueuedRuns::class)->ask(
            $flow, $fired->input, $fired->kind, $trigger->caller(), origin: $fired->origin, atOnce: true,
            refusedKey: fn (Refusal $refusal) => "{$trigger->caller()}:refused:{$refusal->reason}:".now('UTC')->format('Y-m-d\TH:i'),
        );
    }

    /** Keeps the firing as one that a trigger in trial would have started a run with, counts it and trims the kept. */
    private function record(Listener $row, Version $version, #[\SensitiveParameter] Fired $fired): void
    {
        Firing::create([
            'flow_id' => $row->flow_id,
            'version_id' => $version->getKey(),
            'kind' => $fired->kind,
            'source' => $fired->source,
            'event' => $fired->event,
            'subject' => $fired->subject === null ? null : mb_substr($fired->subject, 0, Lengths::KEY),
            'input' => $fired->input,
            'state' => Firing::TRIAL,
        ] + ($fired->origin?->columns() ?? []));

        Listener::query()->whereKey($row->getKey())
            ->increment('watched', 1, $row->watched_since === null ? ['watched_since' => now()] : []);

        // Two statements: MySQL refuses a delete that reads its own table.
        $trials = Firing::query()->where('flow_id', $row->flow_id)->where('state', Firing::TRIAL);
        $past = $trials->clone()->useWritePdo()->orderByDesc('id')->skip(Firing::KEPT)->value('id');
        if ($past !== null) {
            $trials->where('id', '<=', $past)->delete();
        }
    }

    /**
     * @param  Closure(): list<RecordSource|EventSource>  $sources
     * @param  Closure(RecordSource|EventSource, ?Origin): Fired  $capture
     * @param  Closure(): ?string  $connection  the connection a record was saved on; null for an event
     */
    private function hear(Closure $sources, Closure $capture, Closure $connection): void
    {
        try {
            $playing = app(Playing::class);
            $origin = $playing->origin();
            // What Plexus does as it handles a firing starts nothing. What a listener does at the end of a run closed
            // meanwhile is that run's doing, and is heard: the run being played is then another one.
            if ($this->silent > 0 || $this->handling === ($origin?->run ?? 0) || $playing->evaluating()) {
                return;
            }

            $captured = [];
            foreach ($sources() as $source) {
                try {
                    // A reading that saves the record it reads would else be heard, and read, without end.
                    $captured[] = $this->without(fn () => $capture($source, $origin));
                } catch (Throwable $failure) {
                    $this->report($failure);
                }
            }

            foreach ($captured as $fired) {
                $this->settle($fired, $connection());
            }
        } catch (Throwable $failure) {
            $this->report($failure);
        }
    }

    private function capturedRecord(RecordSource $source, string $event, Model $model, ?Origin $origin): Fired
    {
        // The host goes on with its own model: what a reading loads, or keeps of a cast, stays on this copy. It has no
        // relation the host holds, nor the callback for autoloading, which would load onto the host's models, nor the
        // objects the host's casts made, which may hold the host's model.
        $copy = $model->withoutRelations()->autoloadRelationsUsing(static fn () => null);
        $copy->setRawAttributes($copy->getAttributes());
        $fields = [];
        foreach ($source->fields as $field) {
            // What getAttribute() would answer with a relation, which it loads where it is not loaded yet.
            $relation = ! $model->hasAttribute($field) && ($model->isRelation($field) || $model->relationLoaded($field));
            $value = $relation ? null : $copy->getAttribute($field);
            if ($relation || $value instanceof Model || $value instanceof Collection) {
                throw new UnexpectedValueException("The field {$field} of the record {$source->name} is a relation: only a value can go into a run.");
            }
            $fields[$field] = self::asJsonHolds($value);
        }

        // A deleted record still says what its last save changed.
        $changed = $event === 'updated' ? array_values(array_filter($source->fields, $model->wasChanged(...))) : [];
        $key = self::asJsonHolds((string) $copy->getKey());

        return new Fired(StartedBy::RECORD, $source->name, $event, $key, [
            'record' => $source->name,
            'event' => $event,
            'key' => $key,
            'fields' => $fields,
            'changed' => $changed,
        ], $origin);
    }

    private function capturedEvent(EventSource $source, object $event, ?Origin $origin): Fired
    {
        $sentence = "The event {$source->name} must answer its fields as an array.";
        $fields = ($source->fields)($event);
        if (! is_array($fields)) {
            throw new UnexpectedValueException($sentence);
        }
        try {
            $fields = self::asJsonHolds($fields);
        } catch (JsonException $unreadable) {
            throw new UnexpectedValueException($sentence, previous: $unreadable);
        }

        return new Fired(StartedBy::EVENT, $source->name, null, null, ['event' => $source->name, 'fields' => $fields], $origin);
    }

    /**
     * A value as it reads back from JSON, a whole float still a float, as a run's input keeps it. What json_encode()
     * throws holds the value in its trace, so it is thrown anew.
     *
     * @throws JsonException
     */
    private static function asJsonHolds(#[\SensitiveParameter] mixed $value): mixed
    {
        try {
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $unreadable) {
            throw new JsonException($unreadable->getMessage(), $unreadable->getCode());
        }
    }

    /**
     * Handles the firing once no transaction it waits for is open, and comes back when all that are have committed.
     * Called among the host's own callbacks of a commit, where a throw would keep the rest of them from being called.
     */
    private function settle(#[\SensitiveParameter] Fired $fired, ?string $connection): void
    {
        try {
            $open = self::awaited($connection);
            if ($open !== []) {
                $left = count($open);
                foreach ($open as $transaction) {
                    // One that rolls back calls nothing, so the last is never reached and the firing is dropped.
                    $transaction->addCallback(function () use (&$left, $fired, $connection) {
                        if (--$left === 0) {
                            $this->settle($fired, $connection ?? self::plexusConnection());
                        }
                    });
                }

                return;
            }

            $outer = $this->handling;
            $this->handling = app(Playing::class)->origin()?->run ?? 0;
            try {
                if (Listener::migrated()) {
                    $this->handle($fired);
                }
            } finally {
                $this->handling = $outer;
            }
        } catch (Throwable $failure) {
            $this->report($failure);
        }
    }

    /**
     * Reports unheard: the report may itself raise a registered source, a line written to the log being an event. What
     * a statement was given is left out, a record's fields being among it.
     */
    private function report(#[\SensitiveParameter] Throwable $failure): void
    {
        $this->without(fn () => Reporting::quietly(Reporting::withoutValues($failure)));
    }

    /**
     * The open transactions a firing waits for; the rollback of any drops it. An event, whose connection is null, waits
     * for all. A record waits for the innermost of its own connection, then for the innermost of Plexus's connection,
     * which would hold what handling it writes.
     *
     * @return list<DatabaseTransactionRecord>
     */
    private static function awaited(?string $connection): array
    {
        if (! app()->bound('db.transactions')) {
            return [];
        }

        $open = app('db.transactions')->callbackApplicableTransactions();
        if ($connection === null) {
            return $open->values()->all();
        }
        $on = fn (?string $name) => $open->last(fn (DatabaseTransactionRecord $transaction) => $transaction->connection === $name);
        $innermost = $on($connection) ?? $on(self::plexusConnection());

        return $innermost === null ? [] : [$innermost];
    }

    /** The name of the connection Plexus stores on. */
    private static function plexusConnection(): string
    {
        return PlexusConfig::connection() ?: config('database.default');
    }
}
