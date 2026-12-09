<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

class ImportFlow extends Command
{
    use PrintsUnreadableCases;

    protected $signature = 'plexus:import {file : A flow file}';

    protected $description = 'Import a flow file as a draft version';

    public function handle(Plexus $plexus): int
    {
        $path = $this->argument('file');
        if (! is_file($path)) {
            $this->error("The file {$path} does not exist.");

            return self::FAILURE;
        }

        $file = json_decode(file_get_contents($path), true);
        if (! is_array($file)) {
            $this->error("The file {$path} is not valid JSON.");

            return self::FAILURE;
        }

        try {
            $report = SettingsAuthor::as('console', null, fn () => $plexus->importReport($file));
            [$version, $evaluation] = $report;
            // A report of two items, as a host's own importer may still answer, has no notes.
            $notes = $report[2] ?? [];
        } catch (InvalidGraph $error) {
            foreach ($error->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        } catch (InvalidCases $error) {
            // The flow here holds cases that no longer validate (a check the host stopped registering): the file's are fine.
            return $this->unreadableCases($file['flow']['slug'], $error);
        }

        $this->line("{$version->flow->slug} version {$version->number} {$version->hash}");
        foreach ($notes as $note) {
            $this->line("Note: {$note}");
        }
        if ($evaluation !== null) {
            $this->line($evaluation);
        }

        return self::SUCCESS;
    }
}
