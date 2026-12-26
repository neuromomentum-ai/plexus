<?php

namespace NeuroMomentum\Plexus\Dashboard;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Fences\Fences;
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
    /** `plexus_runs.caller` is a varchar(191). */
    private const CALLER = 191;

    public function __construct(private readonly Registry $registry) {}

    /** Who a run is credited to: `dashboard:` and the name, cut to the column; `dashboard` alone for nobody. */
    public static function caller(?string $actor): string
    {
        return $actor === null ? 'dashboard' : mb_substr('dashboard:'.$actor, 0, self::CALLER);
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
            return ['message' => $why, 'reason' => 'host', 'status' => 503];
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
            return ['message' => 'The flow has no active version.', 'reason' => 'inactive', 'status' => 409];
        }

        if (! Worker::works(RunQueued::class)) {
            return ['message' => "Nothing can be run from here: this host's queue would play the run inside the request.", 'reason' => 'queue', 'status' => 503];
        }

        if ($input !== null) {
            try {
                InputFields::check($version, $input);
            } catch (InputDoesNotFit $misfit) {
                return self::misfit($misfit) + ['reason' => 'input'];
            }
        }

        $refusal = app(Fences::class)->check($flow, $version, null, self::caller($actor), null);

        return $refusal === null ? null : $this->fence($refusal->reason, $refusal->text);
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
        try {
            $why = $this->registry->whyUnableToQueue();
            $hosts = $why !== null;
        } catch (\Throwable $thrown) {
            report($thrown);
            $why = 'This host could not say whether a run can be queued now.';
            $hosts = true;
        }

        if ($hosts) {
            $refusal = ['message' => $why, 'reason' => 'host'];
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
     * The UTC day's spend, the day the budget's fence counts: in the budget's currency beside the day's limit when the
     * flow sets a budget this can read, else in dollars with no limit. `partial` says the day holds a model call that
     * had no price, so that the amount is only the least spent.
     *
     * @return array{amount: string, currency: string, day: ?string, partial: bool}
     */
    private function spent(Flow $flow): array
    {
        $day = now('UTC')->startOfDay();
        $usd = Spend::of($flow, $day);
        $partial = Spend::partial($flow, $day);
        $budget = $flow->setting('budget');
        $number = fn (mixed $value) => (is_int($value) || is_float($value)) && is_finite($value) && $value > 0;

        if (is_array($budget) && $number($budget['usd_rate'] ?? null) && $number($budget['day'] ?? null)
            && is_string($budget['currency'] ?? null) && $budget['currency'] !== '') {
            return [
                'amount' => number_format($usd * $budget['usd_rate'], 2, '.', ''),
                'currency' => $budget['currency'],
                'day' => number_format($budget['day'], 2, '.', ''),
                'partial' => $partial,
            ];
        }

        return ['amount' => number_format($usd, 2, '.', ''), 'currency' => 'USD', 'day' => null, 'partial' => $partial];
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

                return [500, ['message' => 'The run could not be asked for.']];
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

            return [500, ['message' => 'The run could not be asked for.']];
        }

        // A run that is not stored is a fence's refusal that came between the look and the asking.
        if (! $run->exists) {
            $text = is_array($run->output) ? ($run->output['text'] ?? '') : '';
            $refused = $this->fence((string) $run->failure, is_string($text) ? $text : '');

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

    /**
     * A fence's refusal: the flow's own words for the reason, else the hook's sentence; 429 for a limit, else 503.
     *
     * @return array{message: string, reason: string, status: int}
     */
    private function fence(string $reason, string $text): array
    {
        return [
            'message' => $text !== '' ? $text : match ($reason) {
                'rate' => 'Too many runs of this flow were asked for. Try again later.',
                'budget' => "The flow's budget is spent.",
                'resting' => 'The flow is resting after repeated failures of its provider.',
                'unpriced' => 'The flow cannot be run: a model it calls has no price.',
                default => 'The flow refused the run.',
            },
            'reason' => $reason,
            'status' => $reason === 'rate' ? 429 : 503,
        ];
    }
}
