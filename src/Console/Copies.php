<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\VersionCopies;

class Copies extends Command
{
    protected $signature = 'plexus:copies';

    protected $description = 'Write again, from the versions as stored, the table of the copies each version holds of a skill or a knowledge base';

    public function handle(): int
    {
        if (! VersionCopies::here()) {
            $this->error(VersionCopies::NO_TABLE);

            return self::FAILURE;
        }

        $written = VersionCopies::rebuild();
        $this->line(match ($written) {
            0 => 'No version holds a copy.',
            1 => 'The copies of 1 version are written again.',
            default => "The copies of {$written} versions are written again.",
        });

        return self::SUCCESS;
    }
}
