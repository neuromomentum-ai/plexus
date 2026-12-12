<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Events\RunWaiting;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\Reporting;
use Throwable;

/** Mails the addresses of waits.to when a run starts to wait for a person; a mail never fails, stops or rolls back a run. */
final class MailWaits
{
    public function handle(RunWaiting $event): void
    {
        try {
            if ($event->wait->kind !== WaitKind::PERSON) {
                return;
            }

            $to = app(Options::class)->addresses('waits.to');
            if ($to === []) {
                return;
            }

            Mail::to($to)->send(new WaitMail($event->run, $event->wait));
        } catch (Throwable $error) {
            Reporting::quietly($error);
        }
    }
}
