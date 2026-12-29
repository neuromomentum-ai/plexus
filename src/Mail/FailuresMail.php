<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/** The mail of a flow's runs that failed in the hour after a failure was mailed. */
class FailuresMail extends FailureNotice
{
    /** The names over the table's columns. */
    public const array COLUMNS = ['Run', 'Step', 'Failure', 'Failed at'];

    /** The most rows where the digest's `per_mail` gives none. */
    private const int ROWS = 50;

    /** A time where the day is said elsewhere. */
    private const string CLOCK = 'H:i';

    /** @param  EloquentCollection<int, Run>  $runs  the held runs that are still failed, by the time they failed */
    public function __construct(private Flow $flow, private int $firstRun, private EloquentCollection $runs) {}

    public function build(): static
    {
        $about = self::about($this->flow);
        $count = $this->runs->count();
        $perMail = PlexusConfig::digestPerMail();
        $listed = $this->runs->take($perMail < 1 ? self::ROWS : $perMail);
        $data = [
            'first_run' => $this->firstRun,
            'count' => $count,
            'lead' => $this->lead(),
            'rows' => $this->rows($listed),
            'shown' => $listed->count(),
            'more' => $count - $listed->count(),
            'link' => Pages::failedRuns($this->flow->slug),
        ] + $about;

        return $this->subject(self::title($count, $about['flow_name']))
            ->view('plexus::failures', $data)->text('plexus::failures_text');
    }

    /** The subject, which is the heading too. */
    public static function title(int $count, string $flowName): string
    {
        return self::more($count)." of {$flowName} failed";
    }

    /** The line under a capped table; `$linked` where a button stands below it. */
    public static function capped(int $shown, int $more, bool $linked): string
    {
        return "The table shows the first {$shown}. ".self::more($more).' failed in that hour'
            .($linked ? ', and the button below opens them all.' : '.');
    }

    private static function more(int $count): string
    {
        return $count.' more '.($count === 1 ? 'run' : 'runs');
    }

    private function lead(): string
    {
        [$first, $last] = [self::failedAt($this->runs->first()), self::failedAt($this->runs->last())];
        $since = "Since the mail about run {$this->firstRun}, ";
        [$zoned, $day] = [self::CLOCK.' T', $first->format('Y-m-d')];

        return $since.match (true) {
            $this->runs->count() === 1 => "at {$first->format($zoned)} on {$day}.",
            $this->twoDays() => "between {$first->format(LocalTime::MINUTE)} and {$last->format(LocalTime::FULL)}.",
            default => "between {$first->format(self::CLOCK)} and {$last->format($zoned)} on {$day}.",
        };
    }

    /**
     * @param  EloquentCollection<int, Run>  $runs
     * @return list<array{run: mixed, step: string, failure: string, failed_at: string, link: ?string}>
     */
    private function rows(EloquentCollection $runs): array
    {
        $steps = FailedRun::steps($runs);
        $format = $this->twoDays() ? LocalTime::MINUTE : self::CLOCK;

        return $runs->values()->map(fn (Run $run) => [
            'run' => $run->getKey(),
            'step' => $steps[$run->getKey()] ?? '',
            'failure' => RunFailure::words($run->failure),
            'failed_at' => self::failedAt($run)->format($format),
            'link' => Pages::run($run->getKey()),
        ])->all();
    }

    private function twoDays(): bool
    {
        return ! self::failedAt($this->runs->first())->isSameDay(self::failedAt($this->runs->last()));
    }
}
