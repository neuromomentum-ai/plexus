<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Jobs\PlayEvaluation;
use NeuroMomentum\Plexus\Models\Evaluation;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Queued\Config;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * What Plexus knows of the queue it plays evaluations on: whether one will do the work, and how long a play may take.
 */
final class Worker
{
    /** A turn's time when the flow sets no time_limit, in seconds. */
    private const TURN_SECONDS = 60;

    /** The judge's time when it names no timeout of its own, in seconds. */
    private const JUDGE_SECONDS = 60;

    /** What a play may take beyond its turns and its judge: storing the result, the next dispatch. */
    private const SLACK_SECONDS = 30;

    /**
     * Whether the queue a job of the class $job goes to runs it later, elsewhere: not the sync driver, which would play
     * a whole evaluation or run inside the request, nor the null one, which drops every job, nor deferred or background,
     * which run it in the web process after the response or in a process that one spawns, on no worker; nor a
     * connection that is not configured. Each caller names the job it is about to hand over (see connection()).
     *
     * @param  class-string  $job
     */
    public static function works(string $job): bool
    {
        $name = self::connection($job);
        $driver = config("queue.connections.{$name}.driver");

        return $driver !== null && ! in_array($driver, ['sync', 'null', 'deferred', 'background'], true);
    }

    /**
     * The connection a job of the class $job, handed over on PlexusConfig::queueConnection(), goes to: when that setting
     * is null, the one a host's queue route names for the class or for the queue the job goes to (Queue::route() and
     * Queue::forward(), Laravel 13's), read by Laravel's own routes as its dispatcher reads them; otherwise, and with
     * no route or on Laravel 12, which has none, PlexusConfig::queueConnectionOrDefault().
     *
     * @param  class-string  $job
     */
    private static function connection(string $job): mixed
    {
        $routed = null;
        if (PlexusConfig::queueConnection() === null && app()->bound('queue.routes')) {
            // The routes read a job's class and the queue it is set to, so one built without its constructor will do.
            $probe = (new \ReflectionClass($job))->newInstanceWithoutConstructor();
            $probe->onQueue($job === PlayEvaluation::class ? PlexusConfig::queueName() : Config::queue());
            $routed = app('queue.routes')->getConnection($probe);
        }

        return $routed ?: PlexusConfig::queueConnectionOrDefault();
    }

    /**
     * The seconds one play may take: the case with the most turns, each at the flow's time limit, then the judge's
     * turn when the set has one, and some slack. A queue worker kills a job that takes longer.
     */
    public static function timeout(Flow $flow, CaseSet $set): int
    {
        $turns = max(array_map(fn (array $case) => count($case['turns']), $set->cases()));
        $limit = (int) ceil($flow->setting('time_limit') ?? self::TURN_SECONDS);
        $judge = $set->judge() === null ? 0 : (int) ($set->judge()['timeout'] ?? self::JUDGE_SECONDS);

        return self::seconds($turns, $limit, $judge);
    }

    /**
     * The same figure as timeout(), read from the cases as stored, with no validation and so none of the host's checks
     * run: the most turns of any case, and the judge's timeout. 0 when the stored cases cannot be read that way.
     */
    public static function storedTimeout(Flow $flow): int
    {
        $stored = $flow->cases;
        if (! is_array($stored) || ! is_array($stored['cases'] ?? null) || $stored['cases'] === []) {
            return 0;
        }

        $turns = 0;
        foreach ($stored['cases'] as $case) {
            if (! is_array($case) || ! is_array($case['turns'] ?? null)) {
                return 0;
            }
            $turns = max($turns, count($case['turns']));
        }

        $judge = 0;
        if (array_key_exists('judge', $stored) && $stored['judge'] !== null) {
            if (! is_array($stored['judge'])) {
                return 0;
            }
            $judge = (int) ($stored['judge']['timeout'] ?? self::JUDGE_SECONDS);
        }
        $limit = $flow->setting('time_limit');

        return self::seconds($turns, (int) ceil(is_numeric($limit) ? $limit : self::TURN_SECONDS), $judge);
    }

    private static function seconds(int $turns, int $limit, int $judge): int
    {
        return $turns * $limit + $judge + self::SLACK_SECONDS;
    }

    /**
     * Queues the job that plays the evaluation's next play, on the connection and queue Plexus is set to use (null
     * or empty names the application's default). Every exception of the queue is let out, and so is a check's, as it
     * is, unless $naming.
     *
     * @throws CheckThrew with $naming, when a check of the stored set, or its validator, throws
     */
    public static function dispatch(Evaluation $evaluation, bool $naming = false): void
    {
        $flow = $evaluation->flow()->firstOrFail();
        $set = $flow->caseSet(app(Registry::class), $naming) ?? throw new \RuntimeException("The flow {$flow->slug} has no cases to play.");

        PlayEvaluation::dispatch($evaluation->getKey(), $evaluation->turn, self::timeout($flow, $set))
            ->onConnection(PlexusConfig::queueConnection())
            ->onQueue(PlexusConfig::queueName());
    }
}
