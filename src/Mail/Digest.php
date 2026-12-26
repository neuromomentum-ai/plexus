<?php

namespace NeuroMomentum\Plexus\Mail;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use NeuroMomentum\Plexus\Models\Run;

/** One mail of the digest. Every value in it came from a run's input or a model, so the HTML view escapes all of it. */
class Digest extends Mailable
{
    /** The most characters of one text that the mail shows. */
    public const CUT = 2000;

    /** @param  Collection<int, Run>  $runs  with their flow loaded */
    public function __construct(private Collection $runs, private int $part = 1, private int $of = 1) {}

    public function build(): static
    {
        $subject = "Plexus digest: {$this->runs->count()} ".($this->runs->count() === 1 ? 'exchange' : 'exchanges').($this->of > 1 ? " ({$this->part} of {$this->of})" : '');

        return $this->subject($subject)->view('plexus::digest', [
            'rows' => $this->runs->each(self::reportOddData(...))->map(fn (Run $run) => [
                'time' => $run->started_at->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s T'),
                'flow' => $run->flow->slug,
                'flow_name' => $run->flow->name,
                'input' => self::shown($run->input),
                'output' => self::shown($run->output),
                'fixed' => (is_array($run->output) && ($run->output['fixed'] ?? false) === true) ? 'yes' : 'no',
                'cost' => $run->cost_usd === null ? '-' : number_format((float) $run->cost_usd, 6, '.', '').' USD',
            ])->all(),
            'part' => $this->part,
            'of' => $this->of,
            'app_name' => config('app.name'),
        ])->text('plexus::digest_text');
    }

    /** A run whose stored input or output is not an array (a hand-written row) is shown as having none, and said once in the log. */
    private static function reportOddData(Run $run): void
    {
        foreach (['input', 'output'] as $field) {
            if ($run->{$field} !== null && ! is_array($run->{$field})) {
                Log::warning("Plexus digest: the {$field} of run {$run->getKey()} is not an array, so the digest shows it as empty.");
            }
        }
    }

    /** The `text` of an input or an output, cut to CUT characters with a mark, or a dash when it has none (or is no array). */
    private static function shown(mixed $data): string
    {
        $text = is_array($data) ? ($data['text'] ?? null) : null;
        if (! is_string($text) || $text === '') {
            return '-';
        }

        $length = mb_strlen($text);

        return $length <= self::CUT
            ? $text
            : mb_substr($text, 0, self::CUT).' [cut: '.self::CUT." of {$length} characters shown]";
    }
}
