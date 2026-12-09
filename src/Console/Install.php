<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Dashboard\Assets;
use RuntimeException;

class Install extends Command
{
    protected $signature = 'plexus:install';

    protected $description = "Publish the dashboard's files and the config file";

    public function handle(Assets $assets): int
    {
        if (! $assets->built()) {
            $this->error('The package has no built dashboard files to publish.');

            return self::FAILURE;
        }

        // Without force: a config file the host has edited stays as it is.
        $wrote = ! file_exists(config_path('plexus.php'));
        $this->callSilently('vendor:publish', ['--tag' => 'plexus-config']);

        // Said whatever happens to the files: the config is written either way.
        if ($wrote) {
            $this->info('The config file is at config/plexus.php.');
        }

        if ($assets->linked()) {
            $this->info("The dashboard's files are already the package's own: public/vendor/plexus points at them.");

            return self::SUCCESS;
        }

        try {
            $assets->publish();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("The dashboard's files are published to public/vendor/plexus.");

        return self::SUCCESS;
    }
}
