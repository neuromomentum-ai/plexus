<?php

namespace NeuroMomentum\Plexus\Mail;

use Carbon\CarbonInterface;
use Illuminate\Mail\Mailable;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;

/** What the two mails about failed runs share. */
abstract class FailureNotice extends Mailable
{
    /** Why a person gets the mail, in its foot. */
    public const string WHY = 'You get this mail because your address is among those told about runs that fail.';

    /** When a failed run ended, in the application's timezone. */
    protected static function failedAt(Run $run): CarbonInterface
    {
        return LocalTime::of($run->finished_at);
    }

    /**
     * What both mails give their views of the flow and the application.
     *
     * @return array{flow: string, flow_name: string, app_name: mixed}
     */
    protected static function about(Flow $flow): array
    {
        return ['flow' => $flow->slug, 'flow_name' => $flow->name, 'app_name' => config('app.name')];
    }
}
