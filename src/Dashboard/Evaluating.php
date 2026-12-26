<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\CallsResource;
use NeuroMomentum\Plexus\Dashboard\Resources\EvaluationResource;
use NeuroMomentum\Plexus\Evaluation\Estimate;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Evaluation\Evaluator;
use NeuroMomentum\Plexus\Evaluation\ReadCases;
use NeuroMomentum\Plexus\Evaluation\Spending;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\ComponentsChanged;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\NotReplayable;
use NeuroMomentum\Plexus\Exceptions\TurnsDoNotFit;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Jobs\PlayEvaluation;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Lock;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * What an evaluation started from the dashboard would play and cost, and why it may not be started: one reading for
 * the estimate a person is shown and for the start or replay that follows it, so the two never disagree. A reading
 * writes nothing: an abandoned evaluation is told, and closed only by the start or replay that goes on.
 */
final class Evaluating
{
    public function __construct(
        private readonly Evaluator $evaluator,
        private readonly Registry $registry,
    ) {}

    /**
     * A new evaluation of the version, at the case set's own runs.
     *
     * @return array<string, mixed>
     */
    public function ofVersion(Version $version): array
    {
        return $this->readVersion($version)[0];
    }

    /**
     * A replay of the evaluation: what it lacks, at its own runs, on top of what it has spent.
     *
     * @return array<string, mixed>
     */
    public function ofEvaluation(Evaluation $evaluation): array
    {
        return $this->readEvaluation($evaluation)[0];
    }

    /** @return array{0: array<string, mixed>, 1: ?ReadCases} ofVersion(), and the cases it was made of */
    private function readVersion(Version $version): array
    {
        $flow = $version->flow()->firstOrFail();
        $read = $this->read($version, $flow, false);
        $set = $read['cases']?->set;
        $refusal = $read['refusal'] ?? $this->playing($version->getKey());

        return [$this->shape(
            $flow,
            $set === null ? null : count($set->cases()) * $set->runs(),
            $set === null ? null : count($set->cases()),
            $set?->runs(),
            '0',
            "php artisan plexus:eval {$flow->slug} {$version->number}",
            $refusal,
            $read['unpriced'],
            self::calls($version),
        ), $read['cases']];
    }

    /** @return array{0: array<string, mixed>, 1: ?ReadCases} ofEvaluation(), and the cases it was made of */
    private function readEvaluation(Evaluation $evaluation): array
    {
        $version = $evaluation->version()->firstOrFail();
        $flow = $version->flow()->firstOrFail();
        $read = $this->read($version, $flow, true);
        $set = $read['cases']?->set;
        $refusal = $read['refusal'] ?? $this->playing($version->getKey(), $evaluation->getKey()) ?? $this->unreplayable($evaluation);

        return [$this->shape(
            $flow,
            $set === null ? null : $this->evaluator->missing($evaluation, $set),
            $set === null ? null : count($set->cases()),
            $evaluation->runs,
            (string) $evaluation->cost_usd,
            "php artisan plexus:eval {$flow->slug} --replay={$evaluation->getKey()}",
            $refusal,
            $read['unpriced'],
            self::calls($version),
        ), $read['cases']];
    }

    /**
     * Starts an evaluation when nothing stands against it. Opened in one transaction that holds the version's row, so
     * two starts wait for each other and the second finds the first running. The job is queued after the commit, so it
     * never looks for a row that is not there yet.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function start(Version $version, \stdClass $body): array
    {
        $limit = Estimate::limit($body->limit ?? null);
        if ($limit === null) {
            return self::noLimit();
        }
        [$shape, $cases] = $this->readVersion($version);
        $refused = $this->check($shape, $limit, $body, null);
        if ($refused !== null) {
            return $refused;
        }

        try {
            $opened = $this->underTheCeiling(fn () => $this->alone((int) $version->flow_id, $version->getKey(), null, $limit, '0.00', fn () => $this->evaluator->open($version, null, $limit, true, $cases)));
        } catch (CheckThrew $threw) {
            // A check that threw on this read and not on the reading above: told as the refusal it is, from the estimate shown.
            return $this->checkThrew($threw, $version->flow()->firstOrFail()->slug, $shape);
        } catch (\RuntimeException $error) {
            // What changed between the reading and the opening (a component, the graph, the cases) is answered as the
            // refusal it now is; anything else, a database's fault among them, is not this request's to answer.
            $shape = $this->ofVersion($version);
            if ($error instanceof \PDOException || $shape['refusal'] === null) {
                throw $error;
            }

            return [409, ['message' => $shape['refusal']] + $shape];
        }

        if (is_array($opened)) {
            return $opened;
        }

        return is_int($opened) ? $this->beingPlayed($opened, $this->ofVersion($version)) : $this->handOn($opened, 201);
    }

    /**
     * Replays what an evaluation that ended in an error lacks, when nothing stands against it. Like a start, it holds
     * the version's row and first closes every abandoned evaluation of the version, as plexus:prune would. Reopening
     * is the claim that keeps two replays apart. The job is queued after the commit.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function replay(Evaluation $evaluation, \stdClass $body): array
    {
        $limit = Estimate::limit($body->limit ?? null);
        if ($limit === null) {
            return self::noLimit();
        }
        [$shape, $cases] = $this->readEvaluation($evaluation);
        $refused = $this->check($shape, $limit, $body, $evaluation);
        if ($refused !== null) {
            return $refused;
        }

        try {
            $spent = self::cents(Spending::micros((string) $evaluation->cost_usd));
            $reopened = $this->underTheCeiling(fn () => $this->alone((int) $evaluation->flow_id, (int) $evaluation->version_id, $evaluation->getKey(), $limit, $spent, fn () => $this->evaluator->reopen($evaluation, $limit, true, $cases)));
        } catch (CheckThrew $threw) {
            // Nothing was changed: the transaction is rolled back.
            return $this->checkThrew($threw, $evaluation->version()->firstOrFail()->flow()->firstOrFail()->slug, $shape);
        } catch (\RuntimeException $error) {
            if ($error instanceof \PDOException) {
                throw $error;
            }
            // Another replay claimed it first, or something changed since the reading: the transaction is rolled
            // back, and nothing was changed.
            $shape = $this->ofEvaluation($evaluation);
            // The sentence is the reading's, or else Plexus's own, worded for the one who asked (the evaluator's
            // refusal, or the graph's or the cases' problems): any other exception is the host's or the database's,
            // and is thrown on, as a start does.
            if ($shape['refusal'] === null && ! $error instanceof NotReplayable && ! $error instanceof ComponentsChanged && ! $error instanceof InvalidCases && ! $error instanceof InvalidGraph) {
                throw $error;
            }

            return [409, ['message' => $shape['refusal'] ?? $error->getMessage()] + $shape];
        }

        if (is_array($reopened)) {
            return $reopened;
        }

        return is_int($reopened) ? $this->beingPlayed($reopened, $this->ofEvaluation($evaluation)) : $this->handOn($reopened, 200);
    }

    /**
     * One evaluation of a version at a time: its row is held, and abandoned ones are closed first. The flow's row is
     * held in share mode before it: the new row's foreign key checks it, and an activation locks flow, then versions,
     * so the other order could deadlock. An int is another evaluation being played, an array a refusal by the ceiling.
     *
     * @param  \Closure(): Evaluation  $then
     * @return Evaluation|int|array{0: int, 1: array<string, mixed>}
     */
    private function alone(int $flowId, int $versionId, ?int $except, string $limit, string $spent, \Closure $then): Evaluation|int|array
    {
        return PlexusConfig::db()->transaction(function () use ($flowId, $versionId, $except, $limit, $spent, $then) {
            Flow::query()->whereKey($flowId)->sharedLock()->first();
            Version::query()->whereKey($versionId)->lockForUpdate()->first();
            $running = Evaluation::where('version_id', $versionId)->where('status', EvaluationStatus::RUNNING);
            foreach ((clone $running)->get() as $evaluation) {
                $evaluation->closeAbandoned();
            }
            $playing = $except === null ? $running->orderBy('id')->first() : $running->whereKeyNot($except)->orderBy('id')->first();

            if ($playing !== null) {
                return $playing->getKey();
            }

            return self::passesTheCeiling($limit, $spent, Spending::left(), Spending::ceiling()) ?? $then();
        });
    }

    /**
     * With a ceiling, a start or a replay is opened under one lock for the whole installation, taken before its
     * transaction and let go after its commit, so that each reads what is left once the one before it is stored.
     */
    private function underTheCeiling(\Closure $then): mixed
    {
        return Spending::ceiling() === null ? $then() : app(Lock::class)->hold('evaluations', $then);
    }

    /**
     * The refusal of a start or replay whose opening met a check that throws: the host's exception is reported, and
     * the answer says the check's sentence with the estimate as it was shown. The reading is not made again.
     *
     * @param  array<string, mixed>  $shape
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function checkThrew(CheckThrew $threw, string $slug, array $shape): array
    {
        report($threw->getPrevious());
        $sentence = InvalidCases::unreadable($slug);

        return [409, ['message' => $sentence] + array_merge($shape, ['refusal' => $sentence, 'problems' => [$threw->getMessage()]])];
    }

    /**
     * The refusal of a start or replay while evaluation $id of the version is being played, with the estimate.
     *
     * @param  array<string, mixed>  $shape
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function beingPlayed(int $id, array $shape): array
    {
        $sentence = "Evaluation {$id} of this version is being played.";

        return [409, ['message' => $sentence] + array_merge($shape, ['refusal' => $sentence, 'running' => $id])];
    }

    /**
     * Stops an evaluation that is being played, crediting $by when there is a name: a stop is never refused for want
     * of one. The play in flight, if any, is the last; its results stay.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function stop(Evaluation $evaluation, ?string $by): array
    {
        if (! $this->evaluator->stop($evaluation, $by)) {
            $status = $evaluation->fresh()->status;

            return [409, ['message' => "Only an evaluation that is being played can be stopped; this one is {$status}."]];
        }

        return [200, ['evaluation' => [
            'id' => $evaluation->getKey(),
            'status' => $evaluation->status,
            'ended_because' => $evaluation->ended_because,
        ]]];
    }

    /**
     * The answer to a limit that is not one. It needs nothing read, so it comes before the cases are, and their checks.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private static function noLimit(): array
    {
        return [422, ['message' => 'Write the limit as a number of USD with a point, such as 2.50.']];
    }

    /**
     * The answer that refuses a start or replay under this limit, or null when it may go on, in the order a person can
     * act on: a refusal, no worker, a changed estimate, a replay's limit not above what is spent, the month's ceiling.
     * Money is compared in whole cents of what was shown.
     *
     * @param  array<string, mixed>  $shape  what the estimate says now
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private function check(array $shape, string $limit, \stdClass $body, ?Evaluation $replayed): ?array
    {
        if ($shape['refusal'] !== null) {
            return [409, ['message' => $shape['refusal']] + $shape];
        }
        if (! $shape['worker']) {
            return [409, ['message' => 'This application has no queue worker to play an evaluation. Run it from the console:'] + $shape];
        }
        // Compared as shown: a person agreed to the estimate they read, and a different one, or one where there was
        // none, is read again first. A body without one is one that was shown none.
        if (($body->estimate ?? null) !== ($shape['estimate']['usd'] ?? null)) {
            return [409, ['message' => 'The estimate has changed since it was shown: read it again.'] + $shape];
        }

        // In whole cents of the figures as shown, so the page can say exactly what this would: what the evaluation has
        // spent as `limit.spent` shows it (0.00 for a start), what is left as `month.left` shows it.
        $spent = $shape['limit']['spent'];
        if ($replayed !== null && self::inCents($limit) <= self::inCents($spent)) {
            return [422, ['message' => "The limit must be more than what the evaluation has spent, {$spent} USD."]];
        }

        return self::passesTheCeiling($limit, $spent, $shape['month']['left'], $shape['month']['ceiling']);
    }

    /**
     * The 422 that refuses a limit that would pass the month's ceiling, or null when there is no ceiling or the limit
     * less what is spent is within what is left. In whole cents of the figures as shown.
     *
     * @return array{0: int, 1: array<string, mixed>}|null
     */
    private static function passesTheCeiling(string $limit, string $spent, ?string $left, ?string $ceiling): ?array
    {
        if ($left !== null && self::inCents($limit) - self::inCents($spent) > self::inCents($left)) {
            return [422, ['message' => "A limit of {$limit} USD would pass the month's ceiling: {$left} USD is left of {$ceiling} USD."]];
        }

        return null;
    }

    /**
     * Queues the evaluation's next play. A queue that cannot take it closes the evaluation as an error at once:
     * nothing was played, and no one waits for plexus:prune to say so. The queue's message, which may name a host or
     * a table, is said only here, to the one who pressed, and to the log; the row keeps a sentence that names neither.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function handOn(Evaluation $evaluation, int $status): array
    {
        try {
            Worker::dispatch($evaluation, true);
        } catch (\Throwable $error) {
            $this->evaluator->failedToGoOn($evaluation, $error);
            // A check that threw while the job's time was worked out: its sentence is said, the host's exception reported.
            report($error instanceof CheckThrew ? $error->getPrevious() : $error);

            return [503, [
                'message' => "The evaluation could not be handed to the queue, so nothing was played: {$error->getMessage()}",
                'evaluation' => ['id' => $evaluation->getKey(), 'status' => $evaluation->fresh()->status],
            ]];
        }

        return [$status, ['evaluation' => ['id' => $evaluation->getKey(), 'status' => $evaluation->status]]];
    }

    /**
     * The flow's case set and the first refusal a start and a replay share: the host's own reason, a month's ceiling
     * that cannot be read, a graph this application cannot run, changed components, no cases, cases that do not
     * validate, models with no price. Nothing is thrown: what cannot be read is the refusal. A start's read also
     * refuses turns that do not fit the version's input; a replay's does not, as a replay is not checked again.
     *
     * @return array{cases: ?ReadCases, refusal: ?array<string, mixed>, unpriced: list<string>}
     */
    private function read(Version $version, Flow $flow, bool $replay): array
    {
        [$set, $problems] = $flow->caseSetOrProblems($this->registry);
        $unreadable = $problems === null ? null : new InvalidCases($problems);

        $graph = null;
        $changed = false;
        $unpriced = [];
        try {
            $changed = $version->componentsChanged();
            $unpriced = $set === null ? [] : Estimate::unpriced($version, $set, $this->registry);
        } catch (InvalidGraph $error) {
            $graph = $error;
        }

        $why = $this->registry->whyUnableToEvaluate();
        $ceiling = Spending::ceilingProblem();
        $misfits = $set === null || $replay ? [] : InputFields::turnsMisfit($version, $set);

        $refusal = match (true) {
            $why !== null => ['refusal' => $why],
            $ceiling !== null => ['refusal' => $ceiling],
            $graph !== null => [
                'refusal' => "This application cannot run version {$version->number}, so it cannot be evaluated here.",
                'problems' => $graph->problems(),
            ],
            $changed => ['refusal' => ComponentsChanged::SENTENCE],
            $set === null && $unreadable === null => ['refusal' => "The flow {$flow->slug} has no cases to play."],
            $unreadable !== null => ['refusal' => InvalidCases::unreadable($flow->slug), 'problems' => $unreadable->problems()],
            $misfits !== [] => ['refusal' => TurnsDoNotFit::sentence(count($misfits), $version->number), 'problems' => $misfits],
            $unpriced !== [] => ['refusal' => 'Give these models a price on the Settings page or in config/plexus.php first.'],
            default => null,
        };

        return ['cases' => $set === null ? null : new ReadCases($set, $flow), 'refusal' => $refusal, 'unpriced' => $unpriced];
    }

    /**
     * The version's evaluation that is being played, other than $except, as a refusal of a start or a replay: one
     * running and not abandoned. One that is abandoned is no refusal, since the start or replay closes it first.
     *
     * @return ?array{refusal: string, running: int}
     */
    private function playing(int $versionId, ?int $except = null): ?array
    {
        $running = Evaluation::where('version_id', $versionId)->where('status', EvaluationStatus::RUNNING)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except))
            ->orderBy('id')->get();
        foreach ($running as $evaluation) {
            if (! $evaluation->isAbandoned()) {
                return ['refusal' => "Evaluation {$evaluation->getKey()} of this version is being played.", 'running' => $evaluation->getKey()];
            }
        }

        return null;
    }

    /**
     * Why the evaluation may not be replayed, in the evaluator's own sentences; null when it may. One that is running
     * and abandoned may: the replay closes it first.
     *
     * @return ?array{refusal: string, problems?: list<string>}
     */
    private function unreplayable(Evaluation $evaluation): ?array
    {
        try {
            $this->evaluator->wouldReplay($evaluation);
        } catch (InvalidGraph|InvalidCases) {
            // Told by read() already, which comes first.
            return null;
        } catch (CheckThrew $threw) {
            // A check that threw on this read and not on read()'s: the sentence naming it, the host's exception reported.
            report($threw->getPrevious());

            return ['refusal' => InvalidCases::unreadable($evaluation->version()->firstOrFail()->flow()->firstOrFail()->slug), 'problems' => [$threw->getMessage()]];
        } catch (NotReplayable|ComponentsChanged $error) {
            // The evaluator's own sentence; what the host's code throws is not worded for anyone and is let out.
            return ['refusal' => $error->getMessage()];
        }

        return null;
    }

    /**
     * The one shape both estimates answer, and every refusal of a start or a replay carries. Money is a string of
     * two decimals; $spent is the evaluation's cost as stored.
     *
     * @param  ?array<string, mixed>  $refusal  the sentence as `refusal`, with what it names (`problems`, `running`)
     * @param  list<string>  $unpriced
     * @param  list<array<string, mixed>>  $calls  as CallsResource::played() answers them
     * @return array<string, mixed>
     */
    private function shape(Flow $flow, ?int $plays, ?int $cases, ?int $runs, string $spent, string $command, ?array $refusal, array $unpriced, array $calls): array
    {
        $estimate = $plays === null ? null : Estimate::of($flow, $plays);
        $month = Spending::thisMonth();

        return [
            'plays' => $plays,
            'cases' => $cases,
            'runs' => $runs,
            'estimate' => $estimate === null ? null : [
                'usd' => number_format($estimate['usd'], 2, '.', ''),
                'evaluation' => $estimate['evaluation'],
                'on' => EvaluationResource::date($estimate['on']),
            ],
            // A hint for a flow never played here; once one has been, the estimate speaks.
            'elsewhere' => $estimate === null && $plays !== null ? Estimate::elsewhere($flow, $plays) : null,
            'limit' => [
                'suggested' => Estimate::suggestedLimit($estimate, $spent),
                'spent' => self::cents(Spending::micros($spent)),
            ],
            'month' => [
                'usd' => $month['usd'],
                'evaluations' => $month['evaluations'],
                // True when an evaluation counted in the month had a call with no price: usd is then the least spent.
                'partial' => $month['partial'],
                // What the evaluations being played may still spend under their limits, held back from what is left.
                // An evaluation being replayed ended in an error, so it is not running while it is checked and holds
                // nothing back against itself: its new limit less what it has spent is compared with what is left. One
                // running but abandoned holds nothing back either: it is not being played.
                'reserved' => Spending::reserved(),
                'ceiling' => Spending::ceiling(),
                'left' => Spending::left(),
            ],
            'worker' => Worker::works(PlayEvaluation::class),
            'command' => $command,
            'refusal' => $refusal['refusal'] ?? null,
            'unpriced' => $unpriced,
            'calls' => $calls,
        ] + array_diff_key($refusal ?? [], ['refusal' => true]);
    }

    /**
     * The versions of other flows an evaluation of this version would call, as CallsResource::played() answers them.
     * Resolved here: a controller may be kept past its request, and what the resource reads is remembered for one.
     *
     * @return list<array<string, mixed>>
     */
    private static function calls(Version $version): array
    {
        return app(CallsResource::class)->played($version);
    }

    /** Whole cents of an amount of two decimals as shown. */
    private static function inCents(string $usd): int
    {
        return intdiv(Spending::micros($usd), 10_000);
    }

    /** Millionths of a USD as two decimals, to the nearest cent. */
    private static function cents(int $micros): string
    {
        $cents = intdiv($micros + 5_000, 10_000);

        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }
}
