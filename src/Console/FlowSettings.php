<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Support\SettingsAuthor;

class FlowSettings extends Command
{
    protected $signature = 'plexus:settings {flow} {file? : A JSON file that replaces the settings}';

    protected $description = 'Print a flow\'s settings, or replace them from a JSON file';

    public function handle(Plexus $plexus): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $path = $this->argument('file');
        if ($path === null) {
            $this->line($this->json($flow->settings ?? []));

            return self::SUCCESS;
        }

        if (! is_file($path)) {
            $this->error("The file {$path} does not exist.");

            return self::FAILURE;
        }

        $settings = json_decode(file_get_contents($path), true);
        if (! is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            $this->error("The file {$path} is not a JSON object.");

            return self::FAILURE;
        }

        $problems = Flow::settingsProblems($settings);
        if ($problems !== []) {
            foreach ($problems as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }

        // Saved through the model, whose save asks the host's checks too: their sentences are printed as the rules' are.
        try {
            SettingsAuthor::as('console', null, fn () => $flow->update(['settings' => $settings]));
        } catch (InvalidSettings $refused) {
            foreach ($refused->problems() as $problem) {
                $this->error($problem);
            }

            return self::FAILURE;
        }
        $this->line("{$flow->slug} settings replaced.");

        return self::SUCCESS;
    }

    private function json(array $settings): string
    {
        return json_encode(Settings::written($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
