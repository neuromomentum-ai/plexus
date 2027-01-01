<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\Graph;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/**
 * What "Run now" asks of the queue and what the flow's page reads of it. A press asks for one run of the flow's active
 * version through {@see QueuedRuns::ask()} as `manual`, or of another version as `draft`, so the flow's fences stand
 * in front of it as they do for any queued run; it never plays the run inside the request.
 */
final class RunNow
{
    /** What is said where the queue would play a run inside the request. */
    public const string NO_QUEUE = "Nothing can be run from here: this host's queue would play the run inside the request.";

    /** The reason of an answer where the host says that nothing can be queued. */
    public const string HOST = 'host';

    /** What is said where asking for a run failed of a fault, whose own words are not the answer's. */
    public const string NOT_ASKED = 'The run could not be asked for.';

    /** The refusal where the flow has no version that runs; the address of a flow answers with it too. */
    public const string INACTIVE = 'The flow has no active version.';

    /** The refusal of a version whose graph this application cannot read or run. */
    public const string UNREADABLE = 'This application cannot run this version.';

    /** `plexus_runs.caller` is a varchar(191). */
    private const CALLER = 191;

    /** What the caller of a run a person asks for is, or begins with before a colon, by the run's kind of start. */
    private const array FROM = [StartedBy::MANUAL => 'dashboard', StartedBy::DRAFT => 'editor'];

    public function __construct(private readonly Registry $registry) {}

    /** Who a run is credited to: `dashboard:` or `editor:` and the name, cut to the column; the word alone for nobody. */
    public static function caller(?string $actor, bool $draft = false): string
    {
        $from = self::FROM[$draft ? StartedBy::DRAFT : StartedBy::MANUAL];

        return $actor === null ? $from : mb_substr($from.':'.$actor, 0, self::CALLER);
    }

    /** Whether caller() wrote $caller for a run of this kind, so that a person asked for it on the dashboard. */
    public static function askedBy(?string $kind, ?string $caller): bool
    {
        $from = self::FROM[$kind] ?? null;

        return $from !== null && ($caller === $from || str_starts_with((string) $caller, $from.':'));
    }

    /** The name in a caller that caller() wrote for a run of this kind, or null where it holds none. */
    public static function nameIn(?string $kind, ?string $caller): ?string
    {
        $name = self::askedBy($kind, $caller) ? mb_substr((string) $caller, mb_strlen(self::FROM[$kind].':')) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The first thing that stops a press, in the order it is asked: the host's own reason (asked first, and not
     * caught: a closure that throws is let out), the version, a queue that would play the run inside the request, the
     * input where one is given and the version takes fields it does not fit, then the flow's fences.
     *
     * @return array{message: string, reason: string, status: int, problems?: array<string, list<string>>}|null
     */
    public function refusal(Flow $flow, ?string $actor, ?array $input = null, ?Version $version = null): ?array
    {
        $why = $this->registry->whyUnableToQueue();
        if ($why !== null) {
            return ['message' => $why, 'reason' => self::HOST, 'status' => 503];
        }

        return $this->unlessHost($flow, $actor, $input, self::draft($flow, $version));
    }

    /**
     * What a press meets once the host has had its say: the version, the queue, the input, the fences.
     *
     * @return array{message: string, reason: string, status: int, problems?: array<string, list<string>>}|null
     */
    private function unlessHost(Flow $flow, ?string $actor, ?array $input = null, ?Version $draft = null): ?array
    {
        $version = $draft ?? $flow->activeVersion;
        $unrunnable = $this->unrunnable($version, $draft !== null);
        if ($unrunnable !== null) {
            return $unrunnable;
        }

        if (! Worker::works(RunQueued::class)) {
            return ['message' => self::NO_QUEUE, 'reason' => 'queue', 'status' => 503];
        }

        if ($input !== null) {
            try {
                InputFields::check($version, $input);
            } catch (InputDoesNotFit $misfit) {
                return self::misfit($misfit) + ['reason' => 'input'];
            }
        }

        $refusal = app(Fences::class)->check($flow, $version, null, self::caller($actor, $draft !== null), null);

        return $refusal === null ? null : Refusal::answer($refusal->reason, $refusal->text);
    }

    /**
     * The refusal of the version itself: a flow with no active one, or a draft this application cannot run.
     *
     * @return array{message: string, reason: string, status: int}|null
     */
    private function unrunnable(?Version $version, bool $draft): ?array
    {
        if ($version === null) {
            return ['message' => self::INACTIVE, 'reason' => 'inactive', 'status' => 409];
        }

        return $draft && $this->graphOf($version) === null
            ? ['message' => self::UNREADABLE, 'reason' => 'unreadable', 'status' => 409]
            : null;
    }

    /** Whether the version calls a model; null of a graph this application cannot read, which says nothing of it. */
    private function callsModel(Version $version): ?bool
    {
        $graph = $this->graphOf($version);

        return $graph === null ? null : $version->callsModelWith($graph);
    }

    /** The version's graph; null of one this application cannot read or run. */
    private function graphOf(Version $version): ?Graph
    {
        try {
            return $version->graph($this->registry);
        } catch (InvalidGraph) {
            return null;
        }
    }

    /** The version a press runs as a draft: the one named, unless it is the flow's active one. */
    private static function draft(Flow $flow, ?Version $version): ?Version
    {
        return $version === null || (int) $flow->active_version_id === (int) $version->getKey() ? null : $version;
    }

    /**
     * What the dashboard reads of a press for one who may make it: the version it would run, whether it calls a model,
     * what a press would meet (as {@see refusal()} says it), the day's spend and what the version takes. A host
     * closure that throws is reported and read as the reason `host`, any other fault as `fault`; a read is never refused.
     *
     * @return array{version: ?int, calls_model: ?bool, refusal: ?string, reason: ?string, spent: array{amount: string, currency: string, day: ?string, partial: bool}, takes: ?array<string, mixed>}
     */
    public function read(Flow $flow, ?string $actor, ?Version $version = null): array
    {
        $draft = self::draft($flow, $version);
        $why = $this->hostReason();
        if ($why !== null) {
            $refusal = ['message' => $why, 'reason' => self::HOST];
        } else {
            // What is not the host's to say (the version, the queue, the fences' reads) is not read as the host's.
            try {
                $refusal = $this->unlessHost($flow, $actor, draft: $draft);
            } catch (\Throwable $thrown) {
                report($thrown);
                $refusal = ['message' => 'Whether a run can be queued now could not be read here.', 'reason' => 'fault'];
            }
        }

        $version = $draft ?? $flow->activeVersion;

        return [
            'version' => $version?->number,
            'calls_model' => $version === null ? null : $this->callsModel($version),
            'refusal' => $refusal['message'] ?? null,
            'reason' => $refusal['reason'] ?? null,
            'spent' => $this->spent($flow),
            'takes' => $version === null ? null : InputFields::taken($version, $this->registry),
        ];
    }

    /**
     * The host's reason against queueing a run, as a page that only reads says it: a closure that throws is reported
     * and answered with a sentence of its own. A press asks the registry, and lets such a closure out.
     *
     * @internal
     */
    public function hostReason(): ?string
    {
        try {
            return $this->registry->whyUnableToQueue();
        } catch (\Throwable $thrown) {
            report($thrown);

            return 'This host could not say whether a run can be queued now.';
        }
    }

    /**
     * The UTC day's spend, the day the budget's fence counts: in the budget's currency beside the day's limit when the
     * flow sets a budget this can read, else in dollars with no limit. `partial` says the day holds a model call that
     * had no price, so that the amount is only the least spent.
     *
     * @return array{amount: string, currency: string, day: ?string, partial: bool}
     */
    private function spent(Flow $flow): array
    {
        $day = Spend::startOf('day', now('UTC'));
        $budget = $flow->setting('budget');
        $number = fn (mixed $value) => (is_int($value) || is_float($value)) && is_finite($value) && $value > 0;
        $readable = is_array($budget) && $number($budget['usd_rate'] ?? null) && $number($budget['day'] ?? null)
            && is_string($budget['currency'] ?? null) && $budget['currency'] !== '';
        $amount = $readable ? Spend::inCurrency($flow, $day, $budget['usd_rate']) : Spend::of($flow, $day);
        $partial = Spend::partial($flow, $day);

        if ($readable) {
            return [
                'amount' => number_format($amount, 2, '.', ''),
                'currency' => $budget['currency'],
                'day' => number_format($budget['day'], 2, '.', ''),
                'partial' => $partial,
            ];
        }

        return ['amount' => number_format($amount, 2, '.', ''), 'currency' => 'USD', 'day' => null, 'partial' => $partial];
    }

    /**
     * One run of a version asked for, the active one where none is named, as the dashboard's answer: the status and
     * the body.
     *
     * @return array{0: int, 1: array}
     */
    public function ask(Flow $flow, Request $request, array $input, ?string $key = null, ?Version $version = null): array
    {
        // A resolver that throws is let out, as on every write of the dashboard.
        $actor = Actor::of($request);
        $key = $key === null ? null : 'dashboard:'.$key;
        $held = $key === null ? null : $this->held($flow, $key);
        if ($held !== null) {
            return $held;
        }

        $draft = self::draft($flow, $version);
        $refusal = $this->refusal($flow, $actor, $input, $draft);
        if ($refusal !== null) {
            return [$refusal['status'], isset($refusal['problems'])
                ? ['message' => $refusal['message'], 'problems' => $refusal['problems']]
                : ['message' => $refusal['message'], 'reason' => $refusal['reason']]];
        }

        [$by, $caller] = self::startedAs($actor, $draft !== null);
        try {
            $run = app(QueuedRuns::class)->ask($flow, $input, $by, $caller, null, $key, version: $draft);
        } catch (InputDoesNotFit $misfit) {
            $refused = self::misfit($misfit);

            return [$refused['status'], ['message' => $refused['message'], 'problems' => $refused['problems']]];
        } catch (\Throwable $thrown) {
            // The queue's own words may name a host: the row says it was not handed over, and the answer says less.
            report($thrown);

            return [500, ['message' => self::NOT_ASKED]];
        }

        // A run that is not stored is a fence's refusal that came between the look and the asking.
        if (! $run->exists) {
            $refused = Refusal::answerFor($run);

            return [$refused['status'], ['message' => $refused['message'], 'reason' => $refused['reason']]];
        }

        // A key's holder that came between the look and the asking is told of as the first press is told of it again.
        return [$run->wasRecentlyCreated ? 202 : 200, ['run' => $run->getKey(), 'status' => $run->status]];
    }

    /**
     * A press sent again with its key is told of the run the first made, before the host's reason, the version, the
     * queue or the fences are asked. The prefix of the key keeps these keys apart from the hook's. This early look is
     * for the answer's order only: the one in QueuedRuns::ask(), with the unique index, holds two presses to one run.
     *
     * @return array{0: int, 1: array}|null
     */
    private function held(Flow $flow, string $key): ?array
    {
        try {
            $held = app(QueuedRuns::class)->holder($flow, $key);
        } catch (\Throwable $thrown) {
            report($thrown);

            return [500, ['message' => self::NOT_ASKED]];
        }

        return $held === null ? null : [200, ['run' => $held->getKey(), 'status' => $held->status]];
    }

    /** @return array{0: string, 1: string} the kind of start and the caller of a press */
    private static function startedAs(?string $actor, bool $draft): array
    {
        return [$draft ? StartedBy::DRAFT : StartedBy::MANUAL, self::caller($actor, $draft)];
    }

    /**
     * An input the version does not take: 422, the problems keyed by the dot path under `input`.
     *
     * @return array{message: string, problems: array<string, list<string>>, status: int}
     */
    private static function misfit(InputDoesNotFit $misfit): array
    {
        $problems = [];
        foreach ($misfit->problems() as $path => $sentences) {
            $problems['input.'.$path] = $sentences;
        }

        return ['message' => InputDoesNotFit::SENTENCE, 'problems' => $problems, 'status' => 422];
    }
}
