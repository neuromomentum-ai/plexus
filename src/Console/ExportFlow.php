<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Plexus;

class ExportFlow extends Command
{
    protected $signature = 'plexus:export {flow} {version? : A version number; the active one by default, else the latest} {--out= : A file to write instead of standard output}';

    protected $description = 'Export a version of a flow as a flow file';

    public function handle(Plexus $plexus): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $number = $this->argument('version');
        $version = $number !== null
            ? $flow->versions()->where('number', (int) $number)->first()
            : ($flow->activeVersion ?? $flow->versions()->orderByDesc('number')->first());

        if ($version === null) {
            $this->error($number !== null ? "The flow {$flow->slug} has no version {$number}." : "The flow {$flow->slug} has no version.");

            return self::FAILURE;
        }

        $json = json_encode($plexus->export($version), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        if ($this->option('out')) {
            if (@file_put_contents($this->option('out'), $json."\n") === false) {
                $this->error("Could not write {$this->option('out')}.");

                return self::FAILURE;
            }
        } else {
            $this->line($json);
        }

        return self::SUCCESS;
    }
}
