<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use NeuroMomentum\Plexus\Models\Firing;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\ManualTrigger;
use NeuroMomentum\Plexus\Nodes\ScheduleTrigger;
use NeuroMomentum\Plexus\Nodes\WebhookTrigger;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * What a flow's trigger caught, each start with its input whole, and the names and types of the fields of an event it
 * caught. A read: it sends selects alone.
 */
final class StartsResource
{
    /** How many starts one answer holds at most, the newest. */
    private const NEWEST = 20;

    /** The triggers whose flows answer the runs started by hand, at a time, by a webhook or by a call. */
    private const BY_HAND = [ManualTrigger::TYPE, ScheduleTrigger::TYPE, WebhookTrigger::TYPE];

    /** A value's PHP type to the type a field is given; a float is a number. */
    private const TYPES = ['string' => 'string', 'integer' => 'integer', 'double' => 'number', 'boolean' => 'boolean'];

    public function __construct(private readonly Registry $registry) {}

    /**
     * The newest starts of the flow by the trigger of its newest version: runs that one of Trigger::KINDS started and
     * the firings a trial kept, or runs started by hand, at a time, by a webhook or by a call. None for a chat or no
     * version.
     *
     * @return list<array<string, mixed>> each {at, by, version, source, event, subject, input}
     */
    public function of(Flow $flow): array
    {
        $type = $flow->versions()->orderByDesc('number')->first()?->startsAt($this->registry);
        if (in_array($type, self::BY_HAND, true)) {
            return $this->runs($flow, [StartedBy::MANUAL, StartedBy::SCHEDULE, StartedBy::WEBHOOK, StartedBy::SUBFLOW]);
        }
        if (! isset(Trigger::KINDS[$type ?? ''])) {
            return [];
        }

        $firings = Firing::query()->where('flow_id', $flow->getKey())->where('state', Firing::TRIAL)
            ->orderByDesc('id')->limit(self::NEWEST)->get()->map(self::fromFiring(...))->all();
        $starts = [...$this->runs($flow, Trigger::words()), ...$firings];
        // Stored dates hold whole seconds, and a tie keeps its order: a run goes before a firing of the same second.
        usort($starts, fn (array $one, array $other) => strcmp((string) $other['at'], (string) $one['at']));

        return array_slice($starts, 0, self::NEWEST);
    }

    /**
     * The names and types of the fields of the newest start the flow kept of the event: a run it started, or a firing
     * a trial kept. Sorted by name; none where it kept none.
     *
     * @return list<array{name: string, type: string, list: bool}>
     */
    public function eventFields(Flow $flow, string $name): array
    {
        $run = Run::query()->where('flow_id', $flow->getKey())->where('triggered_by', StartedBy::EVENT)
            ->where('input->event', $name)->orderByDesc('id')->first(['id', 'input', 'started_at']);
        $firing = Firing::query()->where('flow_id', $flow->getKey())->where('state', Firing::TRIAL)
            ->where('kind', StartedBy::EVENT)->where('source', $name)->orderByDesc('id')->first(['id', 'input', 'created_at']);
        $newest = $firing !== null && ($run === null || $firing->created_at->greaterThan($run->started_at)) ? $firing : $run;
        $input = $newest === null ? null : self::stored($newest);
        $fields = is_object($input) ? ($input->fields ?? null) : null;
        if (! is_object($fields)) {
            return [];
        }

        $answer = [];
        foreach (get_object_vars($fields) as $field => $value) {
            $answer[] = ['name' => (string) $field, ...self::typeOf($value)];
        }
        usort($answer, fn (array $one, array $other) => strcmp($one['name'], $other['name']));

        return $answer;
    }

    /**
     * The newest runs of the flow started so, those whose stored input is no JSON null. The flows that called some of
     * them are read in one statement, and none is made where no call started one.
     *
     * @param  list<string>  $by
     * @return list<array<string, mixed>>
     */
    private function runs(Flow $flow, array $by): array
    {
        $origin = in_array(StartedBy::SUBFLOW, $by, true) && Wait::migrated() ? ['origin_run_id'] : [];
        $runs = Run::query()->where('flow_id', $flow->getKey())->whereIn('triggered_by', $by)->whereNotNull('input')
            ->with('version:id,number')->select(['id', 'version_id', 'triggered_by', 'input', 'started_at', ...$origin])
            ->lazyByIdDesc(self::NEWEST)
            ->filter(fn (Run $run) => self::stored($run) !== null)
            ->take(self::NEWEST)->values()->collect();

        $called = $runs->where('triggered_by', StartedBy::SUBFLOW);
        $callers = $called->isEmpty() ? [] : Run::query()->join('plexus_flows', 'plexus_flows.id', '=', 'plexus_runs.flow_id')
            ->whereIn('plexus_runs.id', $called->pluck('origin_run_id')->filter()->unique()->values())->pluck('plexus_flows.slug', 'plexus_runs.id')->all();

        return $runs->map(fn (Run $run) => self::fromRun($run, $callers))->all();
    }

    /**
     * @param  array<int, string>  $callers  the slug of the flow of each run that called one, by that run's id
     * @return array<string, mixed>
     */
    private static function fromRun(Run $run, array $callers): array
    {
        $input = self::stored($run);

        return self::start($run->started_at, $run->triggered_by, $run->version === null ? null : (int) $run->version->number, $input, match ($run->triggered_by) {
            StartedBy::RECORD => [self::text($input, 'record'), self::text($input, 'event'), self::text($input, 'key')],
            StartedBy::EVENT => [self::text($input, 'event'), null, null],
            StartedBy::MAIL => [self::text($input, 'mailbox'), null, null],
            StartedBy::FLOW => [self::text($input, 'flow'), self::text($input, 'status'), self::text($input, 'run')],
            StartedBy::SUBFLOW => [$callers[$run->origin_run_id ?? 0] ?? null, null, null],
            default => [null, null, null],
        });
    }

    /** @return array<string, mixed> */
    private static function fromFiring(Firing $firing): array
    {
        return self::start($firing->created_at, $firing->kind, null, self::stored($firing), [
            $firing->source,
            $firing->event,
            $firing->kind === StartedBy::EVENT ? null : $firing->shownSubject(),
        ]);
    }

    /**
     * @param  array{?string, ?string, ?string}  $caught  the source, a mailbox or the flow that called, the record's event or the flow's ending, and the record's key or the ended run's id
     * @return array<string, mixed>
     */
    private static function start(?CarbonInterface $at, string $by, ?int $version, mixed $input, array $caught): array
    {
        return [
            'at' => EvaluationResource::date($at),
            'by' => $by,
            'version' => $version,
            'source' => $caught[0],
            'event' => $caught[1],
            'subject' => $caught[2],
            'input' => $input,
        ];
    }

    /** The stored input as its text decodes it, an object kept as an object. */
    private static function stored(Model $row): mixed
    {
        $text = $row->getAttributes()['input'] ?? null;

        return is_string($text) ? json_decode($text) : null;
    }

    /** A text the input holds, or a whole number as a text. */
    private static function text(mixed $input, string $key): ?string
    {
        $value = is_object($input) ? ($input->{$key} ?? null) : null;

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    /** @return array{type: string, list: bool} */
    private static function typeOf(mixed $value): array
    {
        $type = self::TYPES[gettype($value)] ?? null;
        if ($type !== null || ! is_array($value) || $value === []) {
            return ['type' => $type ?? 'any', 'list' => false];
        }

        $types = array_unique(array_map(fn (mixed $item) => self::TYPES[gettype($item)] ?? 'any', $value));

        return count($types) === 1 && reset($types) !== 'any' ? ['type' => reset($types), 'list' => true] : ['type' => 'any', 'list' => false];
    }
}
