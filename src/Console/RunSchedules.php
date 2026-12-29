<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Mail\MailFailures;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Tick;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Queued\Schedules;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\Reporting;
use NeuroMomentum\Plexus\Triggers\Pending;

class RunSchedules extends Command
{
    protected $signature = 'plexus:schedule';

    protected $description = 'Ask for the queued run of each schedule that is due in this minute and of the events a trigger has gathered, wake the runs whose wait has ended, and mail the failed runs that were held for an hour';

    public function handle(
        Schedules $schedules,
        Registry $registry,
        WaitingRuns $waitingRuns,
        Pending $pending,
        MailFailures $mails,
    ): int {
        // One instant for the whole tick, so every flow is asked about the same minute however long the tick takes.
        $now = now()->toDateTimeImmutable();

        // Before any flow is read, so the sign of the scheduler is true however the tick goes on. What it cannot write
        // is reported and changes neither a line nor the exit code.
        if (Tick::migrated()) {
            try {
                Tick::record(Tick::SCHEDULE, $now);
            } catch (\Throwable $error) {
                report($error);
            }
        }

        $any = false;
        $failed = false;
        $works = null;

        // One narrow statement: never `cases`, which may be large, and no flow that has no active version.
        $flows = Flow::query()->whereNotNull('active_version_id')->orderBy('id')->get(['id', 'slug', 'settings', 'active_version_id']);

        foreach ($flows as $listed) {
            try {
                $entries = $listed->setting('schedules', []);
                if (! is_array($entries)) {
                    throw new \UnexpectedValueException('The schedules are not a list.');
                }

                $flow = null;
                $awake = null;
                foreach ($entries as $place => $entry) {
                    $name = is_array($entry) && is_string($entry['name'] ?? null) && preg_match(Settings::SCHEDULE_NAME, $entry['name']) === 1 ? $entry['name'] : "#{$place}";

                    // One entry's reading and firing: whatever is thrown costs that entry alone.
                    try {
                        if (! is_array($entry)) {
                            throw new \UnexpectedValueException('The entry is not an object.');
                        }
                        if (! Schedules::due($entry, $now)) {
                            continue;
                        }
                        $any = true;

                        // Read whole, and its active version with it, only in a minute in which an entry of it is due.
                        $flow ??= Flow::query()->find($listed->getKey());
                        if ($flow === null || $flow->activeVersion === null) {
                            continue;
                        }

                        $awake ??= $flow->activeVersion->startsAt($registry) === Schedules::TRIGGER;
                        if (! $awake) {
                            $this->line("Left the schedule {$name} of {$flow->slug} asleep: its active version does not start at a schedule trigger.");

                            continue;
                        }

                        // Asked only now that an entry is due in a flow that is awake: a host that has the scheduler's
                        // line, no schedule due and nothing that waits to hand over is told nothing and is not failed
                        // (each sweep below says what it cannot hand over, and fails). Once refused, no later entry or
                        // flow is asked: the command fails, and what comes after the schedules is still done.
                        $works ??= Worker::works(RunQueued::class);
                        if (! $works) {
                            $this->line('Nothing was started: the queue would play a run inside the scheduler. Set a queue connection a worker plays.');
                            $failed = true;

                            break 2;
                        }

                        $run = $schedules->fire($flow, $entry, $now);
                        $this->line(match (true) {
                            ! $run->wasRecentlyCreated => "Run {$run->getKey()} of {$flow->slug} already holds this minute of the schedule {$name}.",
                            $run->status === RunStatus::REFUSED => "Stored run {$run->getKey()} of {$flow->slug} as refused ({$run->failure}) for the schedule {$name}.",
                            default => "Asked for run {$run->getKey()} of {$flow->slug} for the schedule {$name}.",
                        });
                    } catch (\Throwable $error) {
                        $failed = true;
                        $this->line("The schedule {$name} of {$listed->slug} failed: {$this->brief($error)}");
                        report($error);
                    }
                }
            } catch (\Throwable $error) {
                $failed = true;
                $this->line("The schedules of {$listed->slug} could not be read: {$this->brief($error)}");
                report($error);
            }
        }

        if (! $any && ! $failed) {
            $this->line('No schedule was due.');
        }

        $swept = [$this->wakeWaits($waitingRuns), $this->askForFirings($pending), $this->sendHeldMails($mails)];

        return $failed || in_array(false, $swept, true) ? self::FAILURE : self::SUCCESS;
    }

    /** The waits, after the schedules; a host that has not run their migration is told nothing more. */
    private function wakeWaits(WaitingRuns $waitingRuns): bool
    {
        return ! Wait::migrated() || $this->swept($waitingRuns->sweep(...), fn (array $swept) => [
            'closed' => "Closed {$swept['closed']} wait(s) whose time had passed.",
            'sent' => "Handed {$swept['sent']} wait(s) to the queue again.",
            'held' => "Left {$swept['held']} wait(s) unsent: the queue would play a run inside the scheduler. Set a queue connection a worker plays.",
        ], fn (\Throwable $error) => "The waits could not be swept: {$this->brief($error)}");
    }

    /** The firings that waited their window out, only on a database the triggers' migration has reached. */
    private function askForFirings(Pending $pending): bool
    {
        $sweep = function () use ($pending): array {
            try {
                return $pending->sweep();
            } catch (\Throwable $error) {
                throw Reporting::withoutValues($error);
            }
        };

        return ! Listener::migrated() || $this->swept($sweep, fn (array $asked) => [
            'started' => "Asked for {$asked['started']} run(s) whose events had waited their time.",
            'refused' => "Stored {$asked['refused']} run(s) as refused for events that had waited their time.",
            'recorded' => "Recorded {$asked['recorded']} firing(s) of a trigger that only watches.",
            'dropped' => "Dropped {$asked['dropped']} firing(s) whose trigger is off or no longer listens.",
            'held' => "Left {$asked['held']} firing(s) waiting: the queue would play a run inside the scheduler. Set a queue connection a worker plays.",
        ], fn (\Throwable $error) => "The waiting firings could not be swept: {$this->brief($error)}");
    }

    /** The mails of failures whose hour has ended, only on a database their migration has reached. */
    private function sendHeldMails(MailFailures $mails): bool
    {
        return ! FailureMail::migrated() || $this->swept($mails->sweep(...), fn (array $swept) => [
            'sent' => "Sent {$swept['sent']} mail(s) of failures held for an hour.",
        ], fn (\Throwable $error) => "The held mails of failures could not be sent: {$this->brief($error)}");
    }

    /**
     * Does a sweep and says what became of it: the line of each count above nothing, and its fault, which the sweep has
     * reported. False where it held something back or had a fault, which fails the command.
     *
     * @param  \Closure(): array<string, mixed>  $sweep
     * @param  \Closure(array<string, mixed>): array<string, string>  $lines  by the name of the count
     * @param  \Closure(\Throwable): string  $failed
     */
    private function swept(\Closure $sweep, \Closure $lines, \Closure $failed): bool
    {
        try {
            $swept = $sweep();
        } catch (\Throwable $error) {
            $this->line($failed($error));
            report($error);

            return false;
        }

        foreach ($lines($swept) as $count => $line) {
            if ($swept[$count] !== 0) {
                $this->line($line);
            }
        }
        if ($swept['fault'] !== null) {
            $this->line($failed($swept['fault']));
        }

        return ($swept['held'] ?? 0) === 0 && $swept['fault'] === null;
    }

    /** The class of an exception and the first line of its message, cut at 200 characters, as plexus:digest words one. */
    private function brief(\Throwable $error): string
    {
        $first = trim(strtok($error->getMessage(), "\r\n") ?: '');

        return $error::class.': '.mb_substr($first, 0, 200);
    }
}
