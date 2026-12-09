<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

class Cases extends Command
{
    protected $signature = 'plexus:cases {flow} {file? : A JSON file that replaces the flow\'s case set} {--out= : A file to write the flow\'s case set to}';

    protected $description = 'Print a flow\'s case set, write it to a file, or validate and store one from a JSON file';

    public function handle(Plexus $plexus): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $path = $this->argument('file');
        $out = $this->option('out');
        if ($path !== null && $out !== null) {
            $this->error('Give either a file to store or --out to write, not both.');

            return self::FAILURE;
        }

        if ($path === null) {
            if ($flow->cases === null) {
                $this->line('This flow has no cases.');

                return $out === null ? self::SUCCESS : self::FAILURE;
            }

            $json = json_encode(is_array($flow->cases) ? CaseSet::written($flow->cases) : $flow->cases, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if ($out === null) {
                $this->line($json);

                return self::SUCCESS;
            }

            if (@file_put_contents($out, $json."\n") === false) {
                $this->error("The file {$out} cannot be written.");

                return self::FAILURE;
            }
            $this->line("{$flow->slug}: ".count($flow->cases['cases'])." cases written to {$out}, {$flow->cases_hash}");

            return self::SUCCESS;
        }

        if (! is_file($path)) {
            $this->error("The file {$path} does not exist.");

            return self::FAILURE;
        }

        $set = json_decode(file_get_contents($path), true);
        if (! is_array($set) || array_is_list($set)) {
            $this->error("The file {$path} is not a JSON object.");

            return self::FAILURE;
        }

        try {
            SettingsAuthor::as('console', null, fn () => $plexus->cases($flow->slug, $set));
        } catch (InvalidCases $error) {
            foreach ($error->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        $flow->refresh();
        $this->line("{$flow->slug}: ".count($flow->cases['cases']).' cases in '.count($flow->cases['groups'])." groups, {$flow->cases_hash}");

        return self::SUCCESS;
    }
}
