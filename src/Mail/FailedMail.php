<?php

namespace NeuroMomentum\Plexus\Mail;

use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Redaction\Masked;
use NeuroMomentum\Plexus\Runs\LoopItems;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;

/**
 * The mail of a run that failed with no one watching. What the run wrote is escaped by the HTML view.
 *
 * @phpstan-import-type Item from LoopItems
 */
class FailedMail extends FailureNotice
{
    /** Under the button, where the run can go on. */
    public const string GO_ON = 'Nothing in this mail sends the run on. You press "Go on" on its page.';

    public function __construct(private Run $run) {}

    public function build(): static
    {
        $run = $this->run;
        $failed = FailedRun::of($run);
        /** @var Flow $flow */
        $flow = $run->flow;
        $about = self::about($flow);
        $data = [
            'run' => $run->getKey(),
            'again' => $failed->again,
            'failed_at' => self::failedAt($run)->format(LocalTime::FULL),
            'step' => $failed->step,
            'at_item' => self::atItem($failed->item),
            'ended_by_step' => $failed->endedByStep,
            'went_on_from' => $failed->wentOnFrom,
            'failure' => RunFailure::words($run->failure),
            'tried' => $failed->tried,
            'started_by' => $failed->startedBy,
            'can_go_on' => $failed->canGoOn,
            'link' => Pages::run($run->getKey()),
        ] + $this->error() + $about;

        return $this->subject(self::title($about['flow_name'], $failed))
            ->view('plexus::failed', $data)->text('plexus::failed_text');
    }

    public static function heading(string $flowName, bool $again): string
    {
        return "A run of {$flowName} failed".($again ? ' again' : '');
    }

    /** The line under the heading, $atItem as atItem() says it; null where no step is named. */
    public static function lead(?string $step, bool $endedByStep, ?string $wentOnFrom, string $atItem = ''): ?string
    {
        return match (true) {
            $step === null => null,
            $endedByStep => "The step {$step} ended it as failed{$atItem}.",
            $wentOnFrom !== null => "It went on from the step {$wentOnFrom} and failed at the step {$step}{$atItem}.",
            default => "It failed at the step {$step}{$atItem}, and the steps after it did not run.",
        };
    }

    /**
     * Where in a loop the step was played, as it stands after the step in lead(); empty outside a loop.
     *
     * @param  ?Item  $item
     */
    private static function atItem(?array $item): string
    {
        return $item === null ? '' : " at item {$item['number']} of {$item['of']} of the loop {$item['loop']}";
    }

    /** The label over the block that holds the run's error. */
    public static function label(bool $endedByStep): string
    {
        return $endedByStep ? 'What the step said' : 'The error';
    }

    /**
     * The facts both views list, by label, in order; one that does not apply is left out.
     *
     * @return array{Flow: string, 'Failed at': string, Step?: string, Failure: string, Tried?: string,
     *     'Started by': string, Run: mixed}
     */
    public static function facts(
        string $flowName,
        string $failedAt,
        ?string $step,
        string $failure,
        int $tried,
        string $startedBy,
        mixed $run,
    ): array {
        return array_filter(
            [
                'Flow' => $flowName, 'Failed at' => $failedAt, 'Step' => $step, 'Failure' => $failure,
                'Tried' => $tried > 1 ? "{$tried} times" : null, 'Started by' => $startedBy, 'Run' => $run,
            ],
            fn (mixed $value): bool => $value !== null,
        );
    }

    private static function title(string $flowName, FailedRun $failed): string
    {
        $at = match (true) {
            $failed->step === null => '',
            $failed->endedByStep => ", ended by the step {$failed->step}",
            default => ", at the step {$failed->step}",
        };

        return ($failed->again ? 'Run failed again: ' : 'Run failed: ').$flowName.$at;
    }

    /**
     * The run's error as the mail shows it, a recorded one masked first and cut after. Null where the masking failed.
     *
     * @return array{error: ?string, cut: array{shown: int, of: int}|null}
     */
    private function error(): array
    {
        $error = $this->run->errorSaid();
        if ($error !== null && $error !== Run::NO_ERROR && PlexusConfig::redactSteps()) {
            $error = Masked::text($error);
        }

        [$shown, $cut] = Cut::at($error, Lengths::MAILED);

        return ['error' => $shown, 'cut' => $cut];
    }
}
