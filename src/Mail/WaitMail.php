<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Mail\Mailable;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Support\Options;

/** The mail of a run that waits for a person's answer. What the run wrote is escaped by the HTML view. */
class WaitMail extends Mailable
{
    public function __construct(private Run $run, private Wait $wait) {}

    public function build(): static
    {
        $flow = $this->run->flow;
        $due = $this->wait->due_at === null ? null : LocalTime::of($this->wait->due_at);

        $text = is_string($this->wait->shown) && trim($this->wait->shown) !== '' ? $this->wait->shown : null;
        [$shown, $cut] = Cut::at($text, app(Options::class)->shownCharacters());

        $subject = "Approval needed: {$flow->name}".($due === null ? '' : ', answer by '.$due->format('j M H:i T'));

        return $this->subject($subject)->view('plexus::waiting', [
            'question' => $this->wait->question(),
            'shown' => $shown,
            'cut' => $cut,
            'due' => $due?->format(LocalTime::FULL),
            'round' => $this->wait->round,
            'link' => Pages::run($this->run->getKey()),
            'run' => $this->run->getKey(),
            'flow' => $flow->slug,
            'flow_name' => $flow->name,
            'app_name' => config('app.name'),
        ])->text('plexus::waiting_text');
    }

    /**
     * The facts both of the mail's views list, by label; a fact that does not apply is left out.
     *
     * @return array{Flow: string, 'Answer by'?: string, Round?: int, Run: mixed}
     */
    public static function facts(string $flowName, ?string $due, int $round, mixed $run): array
    {
        return array_filter(
            ['Flow' => $flowName, 'Answer by' => $due, 'Round' => $round > 1 ? $round : null, 'Run' => $run],
            fn (mixed $value): bool => $value !== null,
        );
    }
}
