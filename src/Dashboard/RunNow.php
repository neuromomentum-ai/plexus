<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Fences\Spend;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/**
 * What "Run now" asks of the queue and what the flow's page reads of it. A press asks for one run of the flow's active
 * version through {@see QueuedRuns::ask()}, as `manual`, so the flow's fences stand in front of it as they do for any
 * queued run; it never plays the run inside the request.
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

    /** `plexus_runs.caller` is a varchar(191). */
    private const CALLER = 191;

    /** What the caller of every run asked for on the dashboard is, or begins with before a colon. */
    private const string DASHBOARD = 'dashboard';

    public function __construct(private readonly Registry $registry) {}

    /** Who a run is credited to: `dashboard:` and the name, cut to the column; `dashboard` alone for nobody. */
    public static function caller(?string $actor): string
    {
        return $actor === null ? self::DASHBOARD : mb_substr(self::DASHBOARD.':'.$actor, 0, self::CALLER);
    }

    /** Whether $caller is one caller() wrote, so that the run was asked for on the dashboard. */
    public static function askedBy(?string $caller): bool
    {
        return $caller === self::DASHBOARD || str_starts_with((string) $caller, self::DASHBOARD.':');
    }

    /** The name in a caller that caller() wrote, or null where it holds none. */
    public static function nameIn(?string $caller): ?string
    {
        $name = self::askedBy($caller) ? mb_substr((string) $caller, mb_strlen(self::DASHBOARD.':')) : '';

        return $name === '' ? null : $name;
    }

    /**
     * The first thing that stops a press, in the order it is asked: the host's own reason (asked first, and not
     * caught: a closure that throws is let out), the flow's having no active version, a queue that would play the run
     * inside the request, the input where one is given and the active version takes fields it does not fit, then the
     * flow's fences, in the words the hook's address says them in.
     *
     * @return array{message: string, reason: string, status: int, problems?: array<string, list<string>>}|null
     */
    public function refusal(Flow $flow, ?string $actor, ?array $input = null): ?array
    {
        $why = $this->registry->whyUnableToQueue();
        if ($why !== null) {
            return ['message' => $why, 'reason' => self::HOST, 'status' => 503];
        }

        return $this->unlessHost($flow, $actor, $input);
    }

    /**
     * What a press meets once the host has had its say: the flow's version, the queue, the input, the fences.
     *
     * @return array{message: string, reason: string, status: int, problems?: array<string, list<string>>}|null
     */
    private function unlessHost(Flow $flow, ?string $actor, ?array $input = null): ?array
    {
        $version = $flow->activeVersion;
        if ($version === null) {
            return ['message' => self::INACTIVE, 'reason' => 'inactive', 'status' => 409];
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

        $refusal = app(Fences::class)->check($flow, $version, null, self::caller($actor), null);

        return $refusal === null ? null : Refusal::answer($refusal->reason, $refusal->text);
    }

    /**
     * What the flow's page reads of "Run now" for one who may press it: the active version, whether it calls a model,
     * what a press would meet (as {@see refusal()} says it), the day's spend and what the version takes. A host
     * closure that throws is reported and read as the reason `host`, any other fault as `fault`; a read is never refused.
     *
     * @return array{version: ?int, calls_model: ?bool, refusal: ?string, reason: ?string, spent: array{amount: string, currency: string, day: ?string, partial: bool}, takes: ?array<string, mixed>}
     */
    public function read(Flow $flow, ?string $actor): array
    {
        $why = $this->hostReason();
        if ($why !== null) {
            $refusal = ['message' => $why, 'reason' => self::HOST];
        } else {
            // What is not the host's to say (the version, the queue, the fences' reads) is not read as the host's.
            try {
                $refusal = $this->unlessHost($flow, $actor);
            } catch (\Throwable $thrown) {
                report($thrown);
                $refusal = ['message' => 'Whether a run can be queued now could not be read here.', 'reason' => 'fault'];
            }
        }

        $version = $flow->activeVersion;
        $callsModel = null;
        if ($version !== null) {
            try {
                $callsModel = $version->callsModelWith($version->graph($this->registry));
            } catch (InvalidGraph) {
                // A graph this application cannot read says nothing of what it calls.
            }
        }

        return [
            'version' => $version?->number,
            'calls_model' => $callsModel,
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
     * One run of the active version asked for, as the dashboard's answer: the status and the body.
     *
     * @return array{0: int, 1: array}
     */
    public function ask(Flow $flow, Request $request, array $input, ?string $key = null): array
    {
        // A resolver that throws is let out, as on every write of the dashboard.
        $actor = Actor::of($request);

        // A press sent again with its key is told of the run the first made, before the host's reason, the version, the
        // queue or the fences are asked. The prefix keeps these keys apart from the hook's.
        // This early look is for the answer's order only; the look in QueuedRuns::ask(), with the unique index under
        // createOrFirst, is what holds two presses at once to one run, and must stay.
        $key = $key === null ? null : 'dashboard:'.$key;
        if ($key !== null) {
            try {
                $held = app(QueuedRuns::class)->holder($flow, $key);
            } catch (\Throwable $thrown) {
                report($thrown);

                return [500, ['message' => self::NOT_ASKED]];
            }
            if ($held !== null) {
                return [200, ['run' => $held->getKey(), 'status' => $held->status]];
            }
        }

        $refusal = $this->refusal($flow, $actor, $input);
        if ($refusal !== null) {
            return [$refusal['status'], isset($refusal['problems'])
                ? ['message' => $refusal['message'], 'problems' => $refusal['problems']]
                : ['message' => $refusal['message'], 'reason' => $refusal['reason']]];
        }

        try {
            $run = app(QueuedRuns::class)->ask($flow, $input, StartedBy::MANUAL, self::caller($actor), null, $key);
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
     * An input the active version does not take: 422, the problems keyed by the dot path under `input`.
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
