<?php

namespace NeuroMomentum\Plexus\Triggers;

use Closure;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use JsonException;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\Draft;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\ExactMatch;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\Reporting;
use Throwable;
use UnexpectedValueException;

/**
 * From an event of a registered source or the end of a run, after its commit, and from a mail handed over, to what each
 * listening trigger does with it. What an event or an end throws on the way is reported. Its constructor takes nothing:
 * made inside the host's save, no catch would hold what that throws.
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

    /** Whether a without() is running. */
    public function silenced(): bool
    {
        return $this->silent > 0;
    }

    /**
     * Runs $work, in which Plexus handles firings: what is raised meanwhile by the run being played as it begins, or by
     * none, is not heard. Answers what $work answers.
     */
    public function whileHandling(Closure $work): mixed
    {
        $outer = $this->handling;
        $this->handling = app(Playing::class)->origin()?->run ?? 0;
        try {
            return $work();
        } finally {
            $this->handling = $outer;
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

    /** A stored run that has ended done, failed or refused. $flow is the run's flow where the caller holds it. Never throws. */
    public function ofRun(Run $run, ?Flow $flow = null): void
    {
        try {
            // Heard while a firing is handled too: a refusal which that stores is an ending as any.
            if ($this->silent > 0 || ! $run->exists || $run->triggered_by === StartedBy::EVALUATION
                || ! in_array($run->status, FlowTrigger::ENDINGS, true) || app(Playing::class)->evaluating()) {
                return;
            }

            // The cache and the database it asks may raise events that are registered sources.
            $fired = $this->whileHandling(function () use ($run, $flow) {
                $caught = Listener::migrated() ? self::capturedRun($run, $flow) : null;

                return $caught === null || Draft::is($run) ? null : $caught;
            });
            if ($fired !== null) {
                $this->settle($fired, $run->getConnection()->getName());
            }
        } catch (Throwable $failure) {
            $this->report($failure);
        }
    }

    /**
     * A mail handed over for a registered mailbox. Answers the runs asked for, or found under the mail's key, as each
     * stands once every listening flow was asked. One gone by then is left out. A schema that cannot be asked throws.
     *
     * @param  array{from: string, to: string, subject: string, text: string}  $fields
     * @param  string  $key  the application's own, of any length
     * @return list<Run>
     */
    public function ofMail(string $mailbox, #[\SensitiveParameter] array $fields, #[\SensitiveParameter] string $key): array
    {
        $fired = new Fired(
            StartedBy::MAIL, $mailbox, null, null, ['mailbox' => $mailbox, 'fields' => $fields], app(Playing::class)->origin(),
            key: 'mail:'.hash('sha256', "{$mailbox}\n{$key}"),
        );

        return $this->whileHandling(function () use ($fired) {
            // migrated() answers no for a database it could not ask too: [] would then lose the mail.
            if (! Listener::migrated() && ! Listener::inSchema()) {
                return [];
            }

            return array_values(array_filter($this->handle($fired), self::readAgain(...)));
        });
    }

    /** What this trigger's run is given for the firing: a flow trigger's named fields are added to what was captured. */
    public function inputOf(#[\SensitiveParameter] Fired $fired, Trigger $trigger): array
    {
        if ($trigger->kind !== StartedBy::FLOW) {
            return $fired->input;
        }

        // A path before those under it. An output may hold a text `order` beside a key `order.id`: the text gives way
        // to the group of what is under it, where the other order would lose each of those.
        $paths = $trigger->paths;
        usort($paths, fn (string $one, string $other) => substr_count($one, '.') <=> substr_count($other, '.'));
        $fields = [];
        foreach ($paths as $path) {
            if (Arr::has($fired->output ?? [], $path)) {
                Arr::set($fields, $path, Arr::get($fired->output, $path));
            }
        }

        return $fired->input + ['fields' => $fields];
    }

    /**
     * What becomes of one firing once its event's change is committed: the mode of each listening trigger says. Answers
     * the runs asked for or found; a flow whose asking throws is reported and has none among them.
     *
     * @return list<Run>
     */
    public function handle(#[\SensitiveParameter] Fired $fired): array
    {
        $runs = [];
        foreach (Listeners::of($fired->kind, $fired->source) as $row) {
            try {
                $runs[] = $this->handleFor($row, $fired);
            } catch (Throwable $failure) {
                $this->report($failure);
            }
        }

        return array_values(array_filter($runs));
    }

    /** Reads the run again into the model given. Whether it is still there. */
    private static function readAgain(Run $run): bool
    {
        try {
            return $run->refresh()->exists;
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    /** The run this flow is asked for, or null where none is. */
    private function handleFor(Listener $row, #[\SensitiveParameter] Fired $fired): ?Run
    {
        $flow = Flow::query()->with('activeVersion')->find($row->flow_id);
        $version = $flow?->activeVersion;
        $trigger = $version === null ? null : Trigger::of($version);
        // The row may be behind the version: it is read before it, and a host may write active_version_id itself.
        if ($trigger === null || [$trigger->kind, $trigger->source] !== [$fired->kind, $fired->source]) {
            return null;
        }
        if (Trigger::lists($trigger->kind) && ! in_array($fired->event, $trigger->on, true)) {
            return null;
        }
        $fired = $fired->withInput($this->inputOf($fired, $trigger));
        if (! $trigger->holds($fired->input)) {
            return null;
        }

        return match (Mode::of($flow, $trigger, app(Registry::class))) {
            Mode::ON => $this->ask($flow, $version, $trigger, $fired),
            Mode::TRIAL => $this->record($row, $flow, $version, $trigger, $fired),
            Mode::OFF => null,
        };
    }

    /** Whether the trigger makes one run of this firing and the others of its subject within the window. */
    private static function gathers(Trigger $trigger, #[\SensitiveParameter] Fired $fired): bool
    {
        return $trigger->coalesce !== null && $fired->subject !== null;
    }

    /**
     * Keeps the firing to wait where the trigger gathers it, else asks for a run; of the starts refused for one reason
     * in a minute, the first is stored and its ending raised. One with a key is asked for as Plexus::queue() asks.
     */
    private function ask(Flow $flow, Version $version, Trigger $trigger, #[\SensitiveParameter] Fired $fired): ?Run
    {
        $keyed = $fired->key !== null;
        if (! $keyed && ! Worker::works(RunQueued::class)) {
            return null;
        }
        // A run too deep, or of a chain that spent its budget, is refused now, under the minute's key. Kept, it would
        // take the place of one that waits, and what a listener saves at its refusal's ending would wait and be refused
        // in turn, without end.
        if (self::gathers($trigger, $fired) && Chain::refusal($fired->origin) === null) {
            app(Pending::class)->keep($flow, $version, $trigger, $fired);

            return null;
        }

        return app(QueuedRuns::class)->ask(
            $flow, $fired->input, $fired->kind, $trigger->caller(), key: $fired->key, origin: $fired->origin,
            refusedKey: $trigger->refusedKey(...), atOnce: ! $keyed,
        );
    }

    /**
     * Keeps the firing as one that a trigger in trial would have started a run with, counts it and trims the kept. One
     * that falls within the window of a kept one is put in its place, uncounted; one whose key is kept is left out.
     */
    private function record(Listener $row, Flow $flow, Version $version, Trigger $trigger, #[\SensitiveParameter] Fired $fired): void
    {
        $firing = Firing::of($flow, $version, $fired)->fill(['state' => Firing::TRIAL] + ($fired->key === null ? [] : ['subject' => $fired->key]));
        // One with a key is kept once within a watch.
        if ($fired->key !== null && self::kept($row, $firing->subject) !== null) {
            return;
        }
        $within = self::gathers($trigger, $fired) ? self::kept($row, $firing->subject, $trigger->coalesce) : null;
        if ($within !== null) {
            Firing::query()->whereKey($within)->update(Arr::only($firing->getAttributes(), ['event', 'input']));

            return;
        }
        // The insert alone: a fault of the count or of the trim after it is reported, and the event stays kept.
        Listeners::holding($flow, fn () => $firing->save());
        Listeners::recorded($row);
    }

    /**
     * The id of the newest firing this watch recorded of $subject (as the column keeps it), less than $seconds ago where
     * they are given, or null. PHP decides ({@see ExactMatch}): Pending::key() holds ABC and abc apart.
     */
    private static function kept(Listener $row, #[\SensitiveParameter] string $subject, ?int $seconds = null): ?int
    {
        if ($row->watched_since === null) {
            return null;
        }

        $firings = Firing::query()->useWritePdo()->where('flow_id', $row->flow_id)->where('state', Firing::TRIAL)
            ->where('created_at', '>=', $row->watched_since)
            ->when($seconds !== null, fn ($firings) => $firings->where('created_at', '>', now()->subSeconds($seconds)))
            ->orderByDesc('id');

        return ExactMatch::first($firings, 'subject', $subject, ['id', 'subject'])?->getKey();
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

        // A pivot has no key yet as attach() makes it: without a subject it is not gathered with the others.
        return new Fired(StartedBy::RECORD, $source->name, $event, $key === '' ? null : $key, [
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

        return new Fired(StartedBy::EVENT, $source->name, null, self::subjectOf($source, $event), ['event' => $source->name, 'fields' => $fields], $origin);
    }

    /**
     * Null where the run's flow is gone. The run stays as the caller holds it: its relation is read where it was loaded
     * with the slug, and never loaded.
     */
    private static function capturedRun(Run $run, ?Flow $flow): ?Fired
    {
        $held = $run->relationLoaded('flow') ? $run->flow : null;
        $flow ??= $held?->hasAttribute('slug') ? $held : Flow::query()->find($run->flow_id);
        if ($flow === null) {
            return null;
        }
        app(NamedFlows::class)->seen($flow);
        $output = $run->output;

        return new Fired(StartedBy::FLOW, $flow->slug, $run->status, (string) $run->getKey(), [
            'flow' => $flow->slug,
            'run' => $run->getKey(),
            'status' => $run->status,
            'failure' => $run->failure,
        ], Origin::of($run), is_array($output) ? $output : null);
    }

    /** @throws UnexpectedValueException when the subject the application answers is none an event can be gathered by */
    private static function subjectOf(EventSource $source, object $event): ?string
    {
        $subject = $source->subject === null ? null : ($source->subject)($event);
        if ($subject === null) {
            return null;
        }
        if (is_int($subject)) {
            return (string) $subject;
        }

        $sentence = "The event {$source->name} must answer its subject as a string of 1 to ".Lengths::KEY.' characters, a whole number or null.';
        if (! is_string($subject) || $subject === '' || mb_strlen($subject) > Lengths::KEY) {
            throw new UnexpectedValueException($sentence);
        }
        try {
            return self::asJsonHolds($subject);
        } catch (JsonException $unreadable) {
            throw new UnexpectedValueException($sentence, previous: $unreadable);
        }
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
                // One that rolls back calls nothing: the firing is dropped.
                OpenTransactions::after($open, fn () => $this->settle($fired, $connection ?? self::plexusConnection()));

                return;
            }

            $this->whileHandling(fn () => Listener::migrated() ? $this->handle($fired) : []);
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
        if ($connection === null) {
            return OpenTransactions::all();
        }
        $innermost = OpenTransactions::innermostOn($connection) ?? OpenTransactions::innermostOn(self::plexusConnection());

        return $innermost === null ? [] : [$innermost];
    }

    /** The name of the connection Plexus stores on. */
    private static function plexusConnection(): string
    {
        return PlexusConfig::connection() ?: config('database.default');
    }
}
