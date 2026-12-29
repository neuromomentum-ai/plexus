<?php

namespace NeuroMomentum\Plexus\Mail;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Models\FailureMail;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Runs\Unwatched;
use NeuroMomentum\Plexus\Support\OpenTransactions;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\Reporting;
use Throwable;

/**
 * Mails the addresses of failures.to when a run that no one was watching fails. A mail that throws never fails, stops
 * or rolls back a run; a mail server that is slow holds the process that ended it.
 */
final class MailFailures
{
    /**
     * Told of a run that ended. Does its work once the writes that ended the run have committed and no run is being
     * played, so a mail about a called run takes none of its caller's time. Never throws.
     */
    public function ended(Run $run): void
    {
        self::attempt(function () use ($run) {
            // The run's own row first: a chat's failed run costs no query.
            if (! self::failed($run) || Unwatched::ruledOut($run) || ! FailureMail::migrated()) {
                return;
            }
            $to = self::addresses();
            if ($to === []) {
                return;
            }

            // Every transaction open on the run's connection: the note locks the flow's row, which one would hold.
            OpenTransactions::after(
                OpenTransactions::on($run->getConnection()->getName()),
                // The note too: written in a play whose worker then died, it would keep the flow's next mails back.
                fn () => self::attempt(fn () => app(Playing::class)->afterPlay(
                    fn () => app(Playing::class)->during($run, fn () => self::tell($run->getKey(), $to)),
                    $run,
                )),
            );
        });
    }

    /**
     * Sends the mail of each hour that has ended and still holds failed runs; with no address the runs stay held. `sent`
     * counts the mails, `fault` is the first throw, reported already. The caller asks FailureMail::migrated() first.
     *
     * @return array{sent: int, fault: ?Throwable}
     */
    public function sweep(): array
    {
        $to = self::addresses();
        if ($to === []) {
            return ['sent' => 0, 'fault' => null];
        }

        $sent = 0;
        $fault = FailureMail::takeDue(now(), function (array $hour) use ($to, &$sent) {
            $sent += self::sendHeld($to, $hour) ? 1 : 0;
        });

        return ['sent' => $sent, 'fault' => $fault];
    }

    /**
     * Notes the run, where it is failed still, and sends what is due: the mail of the hour before it, then its own.
     *
     * @param  list<string>  $to
     */
    private static function tell(int $id, array $to): void
    {
        $run = Run::query()->useWritePdo()->find($id);
        if ($run === null || ! self::failed($run) || ! Unwatched::is($run)) {
            return;
        }

        /** @var CarbonInterface $failedAt */
        $failedAt = $run->finished_at;
        ['first' => $first, 'due' => $due] = FailureMail::note($run->flow_id, $id, $failedAt, now());
        if ($due !== null) {
            self::attempt(fn () => self::sendHeld($to, $due));
        }
        if ($first) {
            Mail::to($to)->send(new FailedMail($run));
        }
    }

    /**
     * Sends the mail of an hour's held runs that are still failed; false where none is or the flow is gone.
     *
     * @param  list<string>  $to
     * @param  array{flow: int, run: int, held: list<int>}  $hour
     */
    private static function sendHeld(array $to, array $hour): bool
    {
        // Only what the mail reads: a run's row holds its input and output, and an hour may hold many.
        $runs = Run::query()->useWritePdo()->whereKey($hour['held'])
            ->orderBy('finished_at')->orderBy('id')->get(['id', 'status', 'failure', 'finished_at'])
            ->filter(self::failed(...))->values();
        $flow = Flow::query()->useWritePdo()->find($hour['flow']);
        if ($flow === null || $runs->isEmpty()) {
            return false;
        }

        Mail::to($to)->send(new FailuresMail($flow, $hour['run'], $runs));

        return true;
    }

    /** Whether the run is failed as it reads now, by no person's stop. */
    private static function failed(Run $run): bool
    {
        return $run->status === RunStatus::FAILED && $run->failure !== RunFailure::STOPPED;
    }

    /** @return list<string> */
    private static function addresses(): array
    {
        return app(Options::class)->addresses('failures.to');
    }

    /** Does $work; what it throws is reported and answered. */
    private static function attempt(Closure $work): ?Throwable
    {
        try {
            $work();
        } catch (Throwable $failure) {
            Reporting::quietly($failure);

            return $failure;
        }

        return null;
    }
}
