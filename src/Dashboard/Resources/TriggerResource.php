<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Dashboard\Finite;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Hooks\Config as Hooks;
use NeuroMomentum\Plexus\Hooks\Tokens;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\HookToken;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\ChatTrigger;
use NeuroMomentum\Plexus\Nodes\EventTrigger;
use NeuroMomentum\Plexus\Nodes\FlowTrigger;
use NeuroMomentum\Plexus\Nodes\MailTrigger;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\RecordTrigger;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Queued\CronWords;
use NeuroMomentum\Plexus\Queued\NextTimes;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PositiveInt;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * How a flow is started, as the dashboard reads it: its versions' trigger and input, schedules, hook's address and
 * tokens (never a token's hash), what of it sleeps, and its listener. Nothing is closed, expired or marked used, and the
 * statements do not grow with the times or the tokens.
 */
final class TriggerResource
{
    public const FORMAT = 'Y-m-d\TH:i:sP';

    /** The most characters of a stored value that a sentence quotes. */
    private const QUOTED = 64;

    private const BY = [
        ChatTrigger::TYPE => StartedBy::WORDS[StartedBy::CHAT],
        ManualTrigger::TYPE => StartedBy::WORDS[StartedBy::MANUAL],
        ScheduleTrigger::TYPE => StartedBy::WORDS[StartedBy::SCHEDULE],
        RecordTrigger::TYPE => StartedBy::WORDS[StartedBy::RECORD],
        EventTrigger::TYPE => StartedBy::WORDS[StartedBy::EVENT],
        FlowTrigger::TYPE => StartedBy::WORDS[StartedBy::FLOW],
        MailTrigger::TYPE => StartedBy::WORDS[StartedBy::MAIL],
    ];

    public function __construct(
        private readonly Registry $registry,
        private readonly Tokens $tokens,
        private readonly ListenerResource $listener,
    ) {}

    /** @return array<string, mixed> */
    public function of(Flow $flow): array
    {
        $times = $this->times($flow, $this->scheduleQueue() === null);
        $rows = $this->tokenRows($flow);

        return [
            'kind' => $times['kind'],
            'schedules' => $times['schedules'],
            'hooks' => $this->hooks($flow, $rows),
            'asleep' => $this->asleep($times['kind'], $this->activeVersion($flow)?->number, count($times['schedules']), count($rows)),
            'queue' => $this->queue($times['kind']),
            'stamp' => $times['stamp'],
            'takes' => $times['takes'],
            'runs_now' => $times['runs_now'],
            'listener' => $this->listener->of($flow),
        ];
    }

    /**
     * The flow's times as its own page has them, with why one of them sleeps; no token is read. $queued is whether the
     * queue plays a run elsewhere (scheduleQueue() is null), which one answer of many flows asks once. A time's form
     * draws what the newest version takes, and each time says where it does not fit that.
     *
     * @return array{kind: string|null, schedules: list<array<string, mixed>>, asleep: string|null, stamp: string, takes: ?array<string, mixed>, runs_now: ?int}
     */
    public function times(Flow $flow, bool $queued): array
    {
        $version = $this->activeVersion($flow);
        $kind = $version?->startsAt($this->registry);
        $entries = $this->entries($flow);
        $newest = InputFields::newest($flow);
        $takes = $newest === null ? null : InputFields::taken($newest, $this->registry);

        return [
            'kind' => $kind,
            'schedules' => $this->schedules($flow, $entries, $kind === Schedules::TRIGGER, $queued, $takes['fields'] ?? null),
            'asleep' => $this->timesAsleep($kind, $version?->number, min(1, count($entries))),
            'stamp' => self::stamp($flow),
            'takes' => $takes,
            'runs_now' => $version?->number,
        ];
    }

    /**
     * Where a time's stored input does not fit these fields: the sentences by the field's path, [] where it fits or
     * there are no fields. An input that is no object is read as an empty one.
     *
     * @param  ?list<array<string, mixed>>  $fields  as InputFields::of() reads them
     * @param  array{input: mixed, ...}  $entry  as asRead() gives it
     * @return array<string, list<string>>
     */
    public static function misfit(?array $fields, array $entry): array
    {
        $input = $entry['input'] instanceof \stdClass ? [] : $entry['input'];

        return $fields === null ? [] : InputFields::misfits($fields, is_array($input) ? $input : []);
    }

    /** Whether times() has any time of this flow; it makes no statement. */
    public function holdsTimes(Flow $flow): bool
    {
        return $this->entries($flow) !== [];
    }

    /** What keeps every time of this host from running, or null when its queue plays a run outside the scheduler. */
    public function scheduleQueue(): ?string
    {
        return Worker::works(RunQueued::class) ? null : 'The times cannot run on this host: its queue would play a run inside the scheduler.';
    }

    private function activeVersion(Flow $flow): ?Version
    {
        return $flow->active_version_id === null ? null : $flow->activeVersion;
    }

    /**
     * What a save of the times is made from: a hash of the stored `schedules` as the array cast reads it, and of nothing
     * else of the settings or the row, so that another setting, or an activation, does not make a save stale.
     * serialize() never throws, for a value written past every check (INF) as for any other.
     */
    public static function stamp(Flow $flow): string
    {
        return hash('sha256', serialize(($flow->settings ?? [])['schedules'] ?? null));
    }

    /**
     * The setting's entries as stored, in their order, each read as what it is and never trusted.
     *
     * @return list<array{name: string, cron: string, timezone: string, on: bool, input: mixed}>
     */
    private function entries(Flow $flow): array
    {
        $stored = is_array($flow->settings) ? ($flow->settings['schedules'] ?? null) : null;
        $entries = [];
        foreach (is_array($stored) ? $stored : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $entries[] = self::asRead($entry);
        }

        return $entries;
    }

    /**
     * A stored entry as the page is given it: its five keys, each read as what it is and never trusted. A save compares
     * what the page sends back with this, to keep an entry the page did not change as it is stored.
     *
     * @param  array<mixed>  $entry
     * @return array{name: string, cron: string, timezone: string, on: bool, input: mixed}
     */
    public static function asRead(array $entry): array
    {
        return [
            'name' => is_string($entry['name'] ?? null) ? $entry['name'] : '',
            'cron' => is_string($entry['cron'] ?? null) ? $entry['cron'] : '',
            'timezone' => is_string($entry['timezone'] ?? null) ? $entry['timezone'] : '',
            'on' => ($entry['on'] ?? null) === true,
            'input' => self::input($entry['input'] ?? null),
        ];
    }

    /** An input that is an object of finite numbers and texts, as one (an empty one is `{}`); null for any other value. */
    private static function input(mixed $input): array|\stdClass|null
    {
        if (! Json::isObject($input) || ! Finite::holds($input)) {
            return null;
        }

        return $input === [] ? new \stdClass : $input;
    }

    /**
     * @param  list<array{name: string, cron: string, timezone: string, on: bool, input: mixed}>  $entries
     * @param  bool  $awake  whether the flow starts at a schedule
     * @param  bool  $queued  whether the queue plays a run elsewhere, without which no entry would run
     * @param  ?list<array<string, mixed>>  $fields  what the newest version takes, each entry's `misfit` read by it
     * @return list<array<string, mixed>>
     */
    private function schedules(Flow $flow, array $entries, bool $awake, bool $queued, ?array $fields): array
    {
        $since = [];
        $last = $this->lastRuns($flow, $entries, $since);

        return array_map(function (array $entry) use ($flow, $last, $since, $awake, $queued, $fields) {
            $fault = null;
            $next = null;
            $runs = $entry['on'] && $awake && $queued;
            try {
                $found = NextTimes::after($entry, now(), 1);
                $next = $runs && $found !== [] ? $found[0]->format(self::FORMAT) : null;
            } catch (\Throwable) {
                // A stored value is never trusted: a zone with a NUL byte throws a ValueError, which is no Exception.
                $fault = $this->fault($entry, $awake);
            }

            return [
                'name' => $entry['name'], 'cron' => $entry['cron'], 'words' => CronWords::of($entry['cron']),
                'timezone' => $entry['timezone'], 'on' => $entry['on'],
                'last' => $last[strtolower($entry['name'])] ?? null,
                'next' => $next, 'fault' => $fault, 'input' => $entry['input'],
                'misfit' => (object) self::misfit($fields, $entry),
                'missed' => $runs && $fault === null ? $this->missed($flow, $entry, $since[strtolower($entry['name'])] ?? null) : null,
            ];
        }, $entries);
    }

    /**
     * Why an entry cannot be read here, its timezone tried first as the tick tries it, and what to do with it.
     *
     * @param  array{cron: string, timezone: string, on: bool, ...}  $entry
     */
    private function fault(array $entry, bool $awake): string
    {
        $zone = fn (string $value) => new \DateTimeZone($value);
        $cron = fn (string $value) => NextTimes::after(['cron' => $value, 'timezone' => 'UTC'], now());

        if (! self::reads($zone, $entry['timezone'])) {
            $value = self::quoted($entry['timezone'], $zone);
            $cause = $value === null ? 'it holds no timezone that can be read here' : "its timezone, {$value}, is not one PHP lists here";
        } else {
            $value = self::quoted($entry['cron'], $cron);
            $cause = $value === null ? 'it holds no cron expression that can be read here' : "its cron expression, {$value}, cannot be read here";
        }

        $act = $entry['on'] && $awake ? 'switch it off' : 'delete it';

        return "This time cannot be read on this host, so it starts nothing: {$cause}. Edit it or {$act}.";
    }

    private static function reads(\Closure $read, string $value): bool
    {
        try {
            $read($value);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * A stored value that cannot be read, as a sentence may quote it: valid UTF-8 without control, formatting or line
     * separator characters, cut short. Null when that leaves nothing, or makes of it a value that $read does read.
     */
    private static function quoted(string $stored, \Closure $read): ?string
    {
        $value = mb_substr(preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', '', mb_scrub($stored, 'UTF-8')) ?? '', 0, self::QUOTED, 'UTF-8');

        return trim($value) === '' || ($value !== $stored && self::reads($read, $value)) ? null : $value;
    }

    /**
     * The first time of an entry that came over two minutes ago and started no run, or null, by the tick's own rule
     * (NextTimes). Any run counts, refused too. Times are looked for after the later of its last run and the flow's
     * last change. With no run and a change older than retention_days nothing is told: a pruned run looks like none.
     *
     * @param  array{name: string, cron: string, timezone: string, on: bool, input: mixed}  $entry
     */
    private function missed(Flow $flow, array $entry, ?\DateTimeInterface $ran): ?string
    {
        $changed = $flow->updated_at;
        if ($changed === null) {
            return null;
        }

        $since = $ran !== null && $ran > $changed ? $ran : $changed;
        try {
            $found = NextTimes::after($entry, $since, 1);
        } catch (\Throwable) {
            return null;
        }
        if ($found === [] || $found[0]->getTimestamp() >= now()->getTimestamp() - 120) {
            return null;
        }

        if ($ran === null) {
            // As prune reads it: anything but a positive whole number keeps everything, so no run is pruned.
            $days = PositiveInt::of(app(Options::class)->get('retention_days'));
            if ($days !== null && $changed->lessThan(now()->subDays($days))) {
                return null;
            }
        }

        return $found[0]->format(self::FORMAT);
    }

    /**
     * Each entry's last run, by its name lowered: the greatest id of each caller, which MariaDB and MySQL find in an
     * index alone, then the runs of those ids (MySQL reads every run for `id in (select max(id) ...)`). Where a
     * caller's newest run is not a schedule's, the schedule's own are asked for, which may read every run.
     *
     * @param  list<array{name: string, cron: string, timezone: string, on: bool, input: mixed}>  $entries
     * @param  array<string, \DateTimeInterface>  $since  filled with each last run's time, by the same name lowered
     * @return array<string, array<string, mixed>>
     */
    private function lastRuns(Flow $flow, array $entries, array &$since = []): array
    {
        if ($entries === []) {
            return [];
        }

        $callers = array_map(fn (array $entry) => Schedules::caller($entry['name']), $entries);
        $newest = fn (Builder $runs): Collection => self::runsOf($runs->where('flow_id', $flow->getKey())->whereIn('caller', $callers)
            ->groupBy('caller')->selectRaw('max(id) as newest')->pluck('newest')->all());
        $rows = $newest(Run::query());
        if ($rows->contains(fn (Run $run) => $run->triggered_by !== StartedBy::SCHEDULE)) {
            $rows = $newest(Run::query()->where('triggered_by', StartedBy::SCHEDULE));
        }

        $zones = [];
        foreach ($entries as $entry) {
            $zones[strtolower(Schedules::caller($entry['name']))] = $entry['timezone'];
        }

        $last = [];
        foreach ($rows as $row) {
            $caller = strtolower((string) $row->caller);
            $name = substr($caller, strlen('schedule:'));
            // The greatest id of a name that two callers of different case both hold (a database that compares so).
            if (isset($last[$name]) && $last[$name]['id'] > $row->getKey()) {
                continue;
            }
            $at = $row->askedAt();
            if ($at === null) {
                unset($since[$name]);
            } else {
                $since[$name] = $at->toDateTimeImmutable();
            }
            $last[$name] = self::lastRun($row, $this->zone($zones[$caller] ?? 'UTC'));
        }

        return $last;
    }

    /**
     * The runs of these ids, read with what lastRun() says of one.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Run>
     */
    public static function runsOf(array $ids): Collection
    {
        return Run::query()
            ->whereIn('id', $ids)
            ->select(['id', 'triggered_by', 'status', 'failure', 'caller', 'queued_at', 'started_at', 'cost_usd', ...(Wait::migrated() ? ['resumed_at'] : [])])
            ->withCalledModel()
            ->get();
    }

    /** @return array<string, mixed> a run of runsOf() as the last one of a time or of a trigger, its moment in $zone */
    public static function lastRun(Run $run, \DateTimeZone $zone): array
    {
        return [
            'id' => $run->getKey(),
            'status' => $run->status,
            'failure' => $run->failure,
            'expired' => RunResource::readsExpired($run),
            'at' => $run->askedAt()?->copy()->setTimezone($zone)->format(self::FORMAT),
            'cost_usd' => $run->cost_usd,
            'called_model' => (bool) $run->getAttribute('called_model'),
        ];
    }

    private function zone(string $name): \DateTimeZone
    {
        try {
            return new \DateTimeZone($name);
        } catch (\Throwable) {
            return new \DateTimeZone('UTC');
        }
    }

    /** @return Collection<int, HookToken> */
    private function tokenRows(Flow $flow)
    {
        return $this->tokens->of($flow);
    }

    /**
     * @param  Collection<int, HookToken>  $rows
     * @return array{address: string|null, off: string|null, tokens: list<array<string, mixed>>}
     */
    private function hooks(Flow $flow, $rows): array
    {
        $on = Route::has('plexus-hook');

        return [
            'address' => $on ? route('plexus-hook', ['slug' => $flow->slug]) : null,
            'off' => $on ? null : 'No address answers on this host: '.(Hooks::fault() ?? (Hooks::path() === null
                ? 'its configuration names no path for hooks.'
                : 'its cached routes hold none; cache them again.')),
            'tokens' => $rows->map(fn (HookToken $token) => [
                'id' => $token->getKey(),
                'name' => $token->name,
                'last_four' => $token->last_four,
                'author' => $token->author,
                'created_at' => EvaluationResource::date($token->created_at),
                'last_used_at' => EvaluationResource::date($token->last_used_at),
            ])->all(),
        ];
    }

    /** The sentences of what is held and not used: the times first, then the tokens. */
    private function asleep(?string $kind, ?int $number, int $times, int $tokens): array
    {
        $sentence = $this->timesAsleep($kind, $number, $times);
        $asleep = $sentence === null ? [] : [$sentence];
        if ($tokens > 0 && $kind !== WebhookTrigger::TYPE) {
            $asleep[] = 'This flow holds '.$tokens.($tokens === 1 ? ' token' : ' tokens').', and its address answers nobody: '
                .$this->why($kind, $number);
        }

        return $asleep;
    }

    /** The sentence of times that start nothing where they are, or null when they are awake or there are none. */
    private function timesAsleep(?string $kind, ?int $number, int $times): ?string
    {
        if ($times === 0 || $kind === Schedules::TRIGGER) {
            return null;
        }

        return ($number === null ? 'This flow has no active version, so ' : "Version {$number} of this flow does not start at a schedule trigger, so ")
            .($times === 1 ? 'this time starts nothing.' : "these {$times} times start nothing.");
    }

    private function why(?string $kind, ?int $number): string
    {
        if ($number === null) {
            return 'it has no active version.';
        }

        return isset(self::BY[$kind])
            ? "its active version, {$number}, is started by ".self::BY[$kind].', not by a webhook.'
            : "its active version, {$number}, does not start at a webhook trigger.";
    }

    private function queue(?string $kind): ?string
    {
        return match (true) {
            $kind === Schedules::TRIGGER => $this->scheduleQueue(),
            $kind === WebhookTrigger::TYPE => Worker::works(RunQueued::class) ? null : 'The address cannot start a run on this host: its queue would play the run inside the request.',
            isset(Trigger::KINDS[$kind ?? '']) => Mode::noRuns(Trigger::KINDS[$kind]['word']),
            default => null,
        };
    }
}
