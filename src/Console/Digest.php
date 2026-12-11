<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use NeuroMomentum\Plexus\Mail\Digest as DigestMail;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Support\Options;
use NeuroMomentum\Plexus\Support\PlexusConfig;

class Digest extends Command
{
    protected $signature = 'plexus:digest {flow? : Only this flow\'s runs} {--dry-run : Say how many wait and send nothing}';

    protected $description = 'Mail digest.to every exchange with a model that was not mailed before';

    private const LOCK_SECONDS = 900;

    public function handle(): int
    {
        $to = array_values(array_filter(array_map('trim', explode(',', (string) app(Options::class)->get('digest.to')))));
        if ($to === []) {
            $this->line('No digest recipient is set: set plexus.digest.to (PLEXUS_DIGEST_TO).');

            return self::FAILURE;
        }

        $perMail = PlexusConfig::digestPerMail();
        $mails = PlexusConfig::digestMails();
        if ($perMail < 1 || $mails < 1) {
            $this->line('The digest settings per_mail and mails must each be at least 1.');

            return self::FAILURE;
        }

        // A dry run sends and marks nothing, so it needs no lock. A sending run holds it from its selection to its
        // last mark, so two runs (manual and scheduled, or a slow one and the next cron) never mail the same rows.
        if ($this->option('dry-run')) {
            return $this->digest($to, $perMail, $mails);
        }

        $result = Cache::lock('plexus:digest', self::LOCK_SECONDS)->get(fn () => $this->digest($to, $perMail, $mails));
        if ($result === false) {
            $this->line('A digest is already being sent.');

            return self::SUCCESS;
        }

        return $result;
    }

    /** @param  list<string>  $to */
    private function digest(array $to, int $perMail, int $mails): int
    {
        $waiting = Run::query()->undigested();

        if (($slug = $this->argument('flow')) !== null) {
            $flow = Flow::bySlug($slug);
            if ($flow === null) {
                $this->line("There is no flow called {$slug}.");

                return self::FAILURE;
            }
            $waiting->where('flow_id', $flow->getKey());
        }

        $total = (clone $waiting)->count();
        if ($total === 0) {
            $this->line('Nothing is waiting for the digest.');

            return self::SUCCESS;
        }

        $needed = (int) ceil($total / $perMail);
        $count = min($needed, $mails);
        $left = max(0, $total - $count * $perMail);

        if ($this->option('dry-run')) {
            $this->line("{$total} run(s) are waiting: {$count} mail(s) would go.");
            if ($left > 0) {
                $this->line("{$left} run(s) would still be waiting after that.");
            }

            return self::SUCCESS;
        }

        // The oldest first, so a backlog is worked off in order.
        $batches = $waiting->with('flow')->orderBy('started_at')->orderBy('id')->limit($count * $perMail)->get()->chunk($perMail);

        $sent = 0;
        $mailed = 0;
        foreach ($batches->values() as $index => $batch) {
            // The selection was read before the loop; if the lock expired meanwhile, another digest may have mailed and
            // marked some of this batch since. Only the runs still unmarked are mailed.
            $waitingNow = Run::query()->whereIn('id', $batch->modelKeys())->whereNull('digested_at')->pluck('id')->all();
            $batch = $batch->whereIn('id', $waitingNow)->values();
            if ($batch->isEmpty()) {
                continue;
            }

            try {
                Mail::to($to)->send(new DigestMail($batch, $index + 1, $count));
            } catch (\Throwable $error) {
                $this->line("{$sent} of {$count} mails were sent; {$this->brief($error)}");
                $this->line(($total - $mailed).' run(s) are still waiting.');

                return self::FAILURE;
            }

            // Marked only now that the mail has gone: a failed send loses nothing.
            try {
                Run::query()->whereIn('id', $batch->modelKeys())->update(['digested_at' => now()]);
            } catch (\Throwable $error) {
                $this->line("The mail was sent but its runs could not be marked, so they will be mailed again: {$this->brief($error)}");

                return self::FAILURE;
            }
            $sent++;
            $mailed += $batch->count();
        }

        $this->line("Mailed {$mailed} exchange(s) in {$sent} mail(s).");
        if ($left > 0) {
            $this->line("{$left} run(s) are still waiting; the next run of the command mails them.");
        }

        return self::SUCCESS;
    }

    /** The exception's class and the first line of its message, cut short: a transport may say a great deal. */
    private function brief(\Throwable $error): string
    {
        $first = trim(strtok($error->getMessage(), "\r\n") ?: '');

        return $error::class.': '.mb_substr($first, 0, 200);
    }
}
