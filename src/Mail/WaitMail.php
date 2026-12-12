<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Route;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Wait;

/** The mail of a run that waits for a person's answer. What the run wrote is escaped by the view. */
class WaitMail extends Mailable
{
    public function __construct(private Run $run, private Wait $wait) {}

    public function build(): static
    {
        $flow = $this->run->flow;

        return $this->subject("A run of {$flow->name} waits for your answer")->view('plexus::waiting', [
            'question' => $this->wait->question(),
            'shown' => $this->shown($this->wait->shown),
            'due' => $this->wait->due_at?->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i T'),
            'round' => $this->wait->round,
            'link' => Route::has('plexus.shell') ? route('plexus.shell', ['view' => 'runs/'.$this->run->getKey()]) : null,
            'run' => $this->run->getKey(),
            'flow' => $flow->slug,
        ]);
    }

    /** The text cut to Digest::CUT characters with the digest's mark, or null when there is none. */
    private function shown(mixed $text): ?string
    {
        if (! is_string($text) || $text === '') {
            return null;
        }

        $length = mb_strlen($text);

        return $length <= Digest::CUT
            ? $text
            : mb_substr($text, 0, Digest::CUT).' [cut: '.Digest::CUT." of {$length} characters shown]";
    }
}
