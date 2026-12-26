<?php

namespace NeuroMomentum\Plexus\Console;

use Illuminate\Console\Command;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

class FlowSettings extends Command
{
    protected $signature = 'plexus:settings {flow} {file? : A JSON file that replaces the settings} {--trigger= : Sets the active version\'s trigger on, off or trial}';

    protected $description = 'Print a flow\'s settings, replace them from a JSON file, or set its trigger\'s mode';

    public function handle(Plexus $plexus): int
    {
        try {
            $flow = $plexus->flow($this->argument('flow'));
        } catch (UnknownFlow $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $path = $this->argument('file');
        // Asked of the input: an option with no value reads as null, as one that was not given.
        if ($this->input->hasParameterOption('--trigger', true)) {
            return $path === null ? $this->setTrigger($flow, (string) $this->option('trigger')) : $this->refuse(['Give a file or --trigger, not both.']);
        }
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
            return $this->refuse($problems);
        }

        // Saved through the model, whose save asks the host's checks too: their sentences are printed as the rules' are.
        try {
            SettingsAuthor::as('console', null, fn () => $flow->update(['settings' => $settings]));
        } catch (InvalidSettings $refused) {
            return $this->refuse($refused->problems());
        }
        $this->line("{$flow->slug} settings replaced.");

        return self::SUCCESS;
    }

    private function setTrigger(Flow $flow, string $mode): int
    {
        if (! in_array($mode, Mode::ALL, true)) {
            return $this->refuse(['--trigger takes on, off or trial.']);
        }

        // The row as it is now, held until the save: what another save stored since the flow was read is kept.
        $refused = $flow->getConnection()->transaction(function () use ($flow, $mode) {
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            $trigger = $row?->activeVersion === null ? null : Trigger::of($row->activeVersion);
            if ($trigger === null) {
                return ["{$flow->slug} has no active version that starts at a record, an event, the end of a flow's run or a mail."];
            }
            $why = Mode::whyNot($trigger, $mode, app(Registry::class));
            if ($why !== null) {
                return [$why];
            }

            try {
                SettingsAuthor::as('console', null, fn () => Mode::set($row, $trigger, $mode));
            } catch (InvalidSettings $invalid) {
                return $invalid->problems();
            }

            return [];
        }, 3);
        if ($refused !== []) {
            return $this->refuse($refused);
        }
        $this->line("The trigger of {$flow->slug} is {$mode}.");

        return self::SUCCESS;
    }

    /** @param  list<string>  $sentences */
    private function refuse(array $sentences): int
    {
        foreach ($sentences as $sentence) {
            $this->error($sentence);
        }

        return self::FAILURE;
    }

    private function json(array $settings): string
    {
        return json_encode(Settings::written($settings), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
