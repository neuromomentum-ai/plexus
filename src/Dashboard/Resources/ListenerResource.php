<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Triggers\Conditions;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\NamedFlows;
use NeuroMomentum\Plexus\Triggers\Pending;
use NeuroMomentum\Plexus\Triggers\RecordSource;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * A flow's trigger at a record, an event, a flow's end or a mail, as the dashboard reads it: what it listens to, its
 * mode, why it watches again, what it recorded since its counter last started, how many of its firings wait, and when
 * the scheduler that asks for their runs last ran. A read: it sends selects alone.
 */
final class ListenerResource
{
    /** How many firings the flow's own answer holds, the newest. */
    private const NEWEST = 5;

    /** How many firings one answer of firings() holds at most. */
    private const PAGE = 20;

    /** How many versions before the active one are asked whether the stored mode was given to their trigger. */
    private const EARLIER = 20;

    /** The end of a value that was cut. */
    private const CUT = '…';

    public function __construct(private readonly Registry $registry) {}

    /** @return array<string, mixed>|null null for a flow that starts elsewhere, and where the migration has not run */
    public function of(Flow $flow): ?array
    {
        $trigger = self::trigger($flow);
        if ($trigger === null || ! Listener::migrated()) {
            return null;
        }

        $row = self::row($flow);
        $since = $this->watchedSince($flow, $trigger, $row);
        $newest = $since === null ? [] : $this->recorded($flow, $since)->limit(self::NEWEST)->get()->all();
        $kept = $since === null ? 0 : min(Firing::KEPT, $this->recorded($flow, $since)->count());

        return [
            ...$this->withoutRecorded($flow, $trigger, $row, fn () => Pending::waiting($flow), SchedulesResource::scheduler(...)),
            'firings' => array_map(self::firing(...), $newest),
            'more' => $kept > count($newest),
            'kept' => $kept,
        ];
    }

    /**
     * What of() answers, with nothing said of what was recorded, from what was read of the flow already. Each closure
     * is called only where its key is the trigger's: $waiting for `pending`, $scheduler for `scheduler`.
     *
     * @param  Closure(): int  $waiting
     * @param  Closure(): array<string, mixed>  $scheduler
     * @return array<string, mixed>
     */
    public function withoutRecorded(Flow $flow, Trigger $trigger, ?Listener $row, Closure $waiting, Closure $scheduler): array
    {
        $fixed = $trigger->differs($this->registry);
        $mode = Mode::of($flow, $trigger, $this->registry);

        return [
            'kind' => $trigger->kind,
            'source' => $trigger->source,
            'flow' => $trigger->kind === StartedBy::FLOW ? app(NamedFlows::class)->of($trigger->source) : null,
            'config' => $trigger->config,
            'events' => self::events($trigger),
            'fields' => $trigger->kind === StartedBy::EVENT ? null : self::fields($trigger),
            'when' => Conditions::read($trigger->when),
            'coalesce' => $trigger->coalesce === null ? null : ['seconds' => $trigger->coalesce, 'subject' => $this->givesSubject($trigger)],
            'mode' => $mode,
            'given' => Mode::given($flow, $trigger),
            'note' => $fixed ? $this->differs($trigger, $mode) : $this->watchesAgain($flow, $trigger),
            'fixed' => $fixed,
            'watched' => $fixed ? null : ($row->watched ?? 0),
            'watched_since' => $fixed ? null : EvaluationResource::date($row?->watched_since),
            'firings' => [],
            'more' => false,
            'kept' => 0,
            'pending' => $trigger->coalesce !== null && $mode === Mode::ON ? $waiting() : 0,
            // Who asks for the runs of a window: without it none starts.
            'scheduler' => $trigger->coalesce === null ? null : $scheduler(),
            'stamp' => self::stamp($flow, $trigger),
        ];
    }

    /**
     * The firings of this watch older than the one of the id $before, or the newest; none where of() answers none.
     *
     * @return array{firings: list<array<string, mixed>>, more: bool}
     */
    public function firings(Flow $flow, ?int $before): array
    {
        $trigger = self::trigger($flow);
        $since = $trigger === null || ! Listener::migrated() ? null : $this->watchedSince($flow, $trigger, self::row($flow));
        if ($since === null) {
            return ['firings' => [], 'more' => false];
        }

        // One past the page tells whether there are more.
        $rows = $this->recorded($flow, $since)
            ->when($before !== null, fn (Builder $firings) => $firings->where('id', '<', $before))
            ->limit(self::PAGE + 1)->get()->all();

        return ['firings' => array_map(self::firing(...), array_slice($rows, 0, self::PAGE)), 'more' => count($rows) > self::PAGE];
    }

    /** The trigger of the flow's active version, when it is a record's, an event's, a flow's end or a mail's. */
    public static function trigger(Flow $flow): ?Trigger
    {
        $version = $flow->active_version_id === null ? null : $flow->activeVersion;

        return $version === null ? null : Trigger::of($version);
    }

    /**
     * What a save of the mode is made from: a hash of the stored `settings.trigger`, of which version is active, and
     * of its trigger's mark, so that no other setting makes a save stale.
     */
    public static function stamp(Flow $flow, Trigger $trigger): string
    {
        return hash('sha256', serialize([$flow->settings['trigger'] ?? null, $flow->active_version_id, $trigger->mark()]));
    }

    private static function row(Flow $flow): ?Listener
    {
        return Listener::query()->where('flow_id', $flow->getKey())->first();
    }

    /** Since when the recorded firings are this watch's; null while it does not watch or the source differs. */
    private function watchedSince(Flow $flow, Trigger $trigger, ?Listener $row): ?CarbonInterface
    {
        // Asked for here and by the callers after: a flow that is gone is remembered so too.
        app(NamedFlows::class)->know($trigger->kind === StartedBy::FLOW ? [$trigger->source] : []);
        $watches = Mode::of($flow, $trigger, $this->registry) === Mode::TRIAL && ! $trigger->differs($this->registry);

        return $watches ? $row?->watched_since : null;
    }

    /**
     * The flow's firings in trial since then, the newest first. A date holds no part of a second, so the second the
     * counter started in is this watch's, with what an earlier one recorded in it.
     *
     * @return Builder<Firing>
     */
    private function recorded(Flow $flow, CarbonInterface $since): Builder
    {
        return Firing::query()->where('flow_id', $flow->getKey())->where('state', Firing::TRIAL)
            ->where('created_at', '>=', $since)->orderByDesc('id');
    }

    /** @return array<string, mixed> one kept firing; fields that are none are an empty object */
    private static function firing(Firing $firing): array
    {
        // Read once: the model decodes the whole text at each read.
        $input = $firing->input;
        $input = is_array($input) ? $input : [];
        $fields = $input['fields'] ?? [];
        [$fields, $cut] = self::bounded($fields, self::storedFields($firing, $fields));

        return [
            'id' => $firing->getKey(),
            'at' => EvaluationResource::date($firing->created_at),
            'event' => $firing->event,
            'subject' => $firing->shownSubject(),
            'changed' => $input['changed'] ?? [],
            'fields' => $fields === [] ? new \stdClass : $fields,
            'cut' => $cut,
        ];
    }

    /**
     * The fields as the stored text decodes them, an object kept as an object. Read only where a value is a list or an
     * object; null where it is not, and where that text holds none.
     *
     * @return object|list<mixed>|null
     */
    private static function storedFields(Firing $firing, mixed $fields): object|array|null
    {
        if (! is_array($fields) || ! in_array(true, array_map('is_array', $fields), true)) {
            return null;
        }

        $text = $firing->getAttributes()['input'] ?? null;
        $stored = is_string($text) ? json_decode($text) : null;
        $kept = is_object($stored) ? ($stored->fields ?? null) : null;

        return is_object($kept) || is_array($kept) ? $kept : null;
    }

    /**
     * Each value of the fields bounded by Lengths::LINE, and whether any was cut.
     *
     * @param  object|list<mixed>|null  $stored  the fields with their objects kept as objects
     * @return array{mixed, bool}
     */
    private static function bounded(mixed $fields, object|array|null $stored): array
    {
        if (! is_array($fields)) {
            return [$fields, false];
        }

        $cut = false;
        foreach ($fields as $name => $value) {
            $kept = is_object($stored) ? ($stored->{(string) $name} ?? $value) : ($stored[$name] ?? $value);
            [$fields[$name], $wasCut] = self::bound($value, $kept);
            $cut = $cut || $wasCut;
        }

        return [$fields, $cut];
    }

    /**
     * A string, a list or an object (as its JSON) of more than Lengths::LINE characters comes as its first characters and
     * CUT. One that cannot be written as JSON comes as CUT alone. Anything else comes as it is.
     *
     * @param  mixed  $stored  the value with its objects kept as objects
     * @return array{mixed, bool}
     */
    private static function bound(mixed $value, mixed $stored): array
    {
        $text = match (true) {
            is_string($value) => $value,
            is_array($value) => json_encode($stored, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            is_float($value) && ! is_finite($value) => false,
            default => null,
        };

        return match (true) {
            $text === null => [$value, false],
            $text === false => [self::CUT, true],
            mb_strlen($text) > Lengths::LINE => [mb_substr($text, 0, Lengths::LINE).self::CUT, true],
            default => [$value, false],
        };
    }

    /** @return list<string> a record's events, or a flow's endings, in their one order; [] for an event or a mail */
    private static function events(Trigger $trigger): array
    {
        return $trigger->kind === StartedBy::FLOW ? $trigger->on : array_values(array_intersect(RecordTrigger::EVENTS, $trigger->on));
    }

    /**
     * The record's fields as the version holds them, a mail's four, or the paths of a flow's output that may go; [] where
     * there is none that can be read.
     *
     * @return list<string>
     */
    private static function fields(Trigger $trigger): array
    {
        return match ($trigger->kind) {
            StartedBy::RECORD => $trigger->held === null ? [] : RecordSource::fieldsOf($trigger->held),
            StartedBy::MAIL => MailTrigger::FIELDS,
            default => $trigger->paths,
        };
    }

    /** Whether a window has what to gather the events by: a record's key, or the subject the application gives an event now. */
    private function givesSubject(Trigger $trigger): bool
    {
        return $trigger->kind === StartedBy::RECORD
            || ($trigger->kind === StartedBy::EVENT && $this->registry->hasEvent($trigger->source) && $this->registry->eventSource($trigger->source)->subject !== null);
    }

    /**
     * What the application gives now in the place of what the version was made with, or that no flow has the slug, and
     * what that does to the trigger.
     * `names` are the names in the words that the page sets apart, here and in every note.
     *
     * @return array{words: string, names: list<string>}
     */
    private function differs(Trigger $trigger, string $mode): array
    {
        if ($trigger->kind === StartedBy::FLOW) {
            return ['words' => "No flow is named {$trigger->source} here any more, so nothing starts this flow.", 'names' => [$trigger->source]];
        }
        if (! $trigger->registered($this->registry)) {
            return ['words' => "The application no longer registers {$trigger->source}, so nothing starts this flow.", 'names' => [$trigger->source]];
        }

        $ending = $mode === Mode::OFF
            ? 'The trigger is off, and can be turned on again once a new version is made and evaluated.'
            : 'The trigger watches until a new version is made, evaluated and turned on.';
        $held = self::fields($trigger);
        $changes = $held === [] ? null : self::changes([$this->registry->recordSource($trigger->source)->fields, $held]);
        if ($changes === null) {
            return ['words' => "The application's code for {$trigger->source} is not the one this version was made with. {$ending}", 'names' => [$trigger->source]];
        }

        $said = Arr::join($changes['clauses'], ', ', ' and ');

        return [
            'words' => "The application now gives other fields of {$trigger->source} than this version was made with: {$said}. {$ending}",
            'names' => [$trigger->source, ...$changes['names']],
        ];
    }

    /**
     * Why a trigger watches whose flow holds a mode given to another one; null where it holds none, or this one's.
     *
     * @return array{words: string, names: list<string>}|null
     */
    private function watchesAgain(Flow $flow, Trigger $trigger): ?array
    {
        $mark = $flow->setting('trigger.listens');
        if (! is_string($mark) || $mark === $trigger->mark()) {
            return null;
        }

        $number = $flow->activeVersion->number;
        $ending = 'The trigger watches again until you turn it on.';
        [$earlier, $then] = self::givenTo($flow, $mark) ?? [null, null];
        $changes = $then === null ? null : $this->changed($trigger, $then);
        if ($changes === null) {
            $set = $flow->setting('trigger.mode') === Mode::ON ? 'that was turned on' : 'whose mode was set';

            return ['words' => "Version {$number}'s trigger is not the one {$set}. {$ending}", 'names' => []];
        }

        // The clause of another source holds a comma of its own.
        $said = Arr::join($changes['clauses'], ', ', $trigger->source === $then->source ? ' and ' : ', and ');
        $listens = match ($changes['only']) {
            'added' => "listens to more than version {$earlier} did",
            'taken' => "listens to less than version {$earlier} did",
            default => "does not listen as version {$earlier} did",
        };

        return ['words' => "Version {$number} {$listens}: {$said}. {$ending}", 'names' => $changes['names']];
    }

    /** @return array{int, Trigger}|null number and trigger of the newest earlier version whose trigger has the mark */
    private static function givenTo(Flow $flow, string $mark): ?array
    {
        $earlier = $flow->versions()->where('number', '<', $flow->activeVersion->number)
            ->orderByDesc('number')->limit(self::EARLIER)->get(['id', 'number', 'graph', 'host']);
        foreach ($earlier as $version) {
            $trigger = Trigger::of($version);
            if ($trigger?->mark() === $mark) {
                return [$version->number, $trigger];
            }
        }

        return null;
    }

    /**
     * What a trigger listens to in the place of an earlier one, a clause for each change, as changes() gives them; null
     * where no event, ending, field, source, condition or window tells them apart.
     *
     * @return array{clauses: list<string>, names: list<string>, only: ?string}|null
     */
    private function changed(Trigger $now, Trigger $then): ?array
    {
        $changes = match (true) {
            $now->source !== $then->source => ['clauses' => ["it listens to {$now->source}, not {$then->source}"], 'names' => [$now->source, $then->source], 'only' => null],
            $now->kind !== $then->kind => null,
            default => self::changes([self::events($now), self::events($then)], [self::fields($now), self::fields($then)]),
        };
        $starts = $this->startsOtherwise($now, $then);

        return $starts === [] ? $changes : ['clauses' => [...$changes['clauses'] ?? [], ...$starts], 'names' => $changes['names'] ?? [], 'only' => null];
    }

    /**
     * A clause for other conditions, whatever the order of their keys, and one for another window. Where the source
     * gives nothing to gather events by, the second says only that the window is another.
     *
     * @return list<string>
     */
    private function startsOtherwise(Trigger $now, Trigger $then): array
    {
        $clauses = Canonical::json($now->when) === Canonical::json($then->when) ? [] : ['its conditions are not the same'];
        if ($now->coalesce !== $then->coalesce) {
            $seconds = $now->coalesce === 1 ? '1 second' : "{$now->coalesce} seconds";
            $clauses[] = match (true) {
                ! $this->givesSubject($now) => 'its window is not the same',
                $then->coalesce === null => "it makes one run of the events of {$seconds}",
                $now->coalesce === null => 'it makes a run of each event again',
                default => "it gathers events for {$seconds}, not {$then->coalesce}",
            };
        }

        return $clauses;
    }

    /**
     * The names added and then those taken away, a clause for each; `only` says it when all are of one kind. Null where
     * the names are the same.
     *
     * @param  array{list<string>, list<string>}  ...$lists  each the names of one kind as they are and as they were
     * @return array{clauses: list<string>, names: list<string>, only: ?string}|null
     */
    private static function changes(array ...$lists): ?array
    {
        $added = array_merge(...array_map(fn (array $two) => array_values(array_diff($two[0], $two[1])), $lists));
        $taken = array_merge(...array_map(fn (array $two) => array_values(array_diff($two[1], $two[0])), $lists));
        if ($added === [] && $taken === []) {
            return null;
        }

        return [
            'clauses' => [
                ...array_map(fn (string $name) => "{$name} was added", $added),
                ...array_map(fn (string $name) => "{$name} was taken away", $taken),
            ],
            'names' => [...$added, ...$taken],
            'only' => $taken === [] ? 'added' : ($added === [] ? 'taken' : null),
        ];
    }
}
