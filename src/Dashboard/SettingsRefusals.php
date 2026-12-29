<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;

/** The answer to a save of a flow's settings that the model refused. */
final class SettingsRefusals
{
    /**
     * Runs $save and answers null, or the 422 of the host's own check (`$application`) or of another fault (`$others`).
     *
     * @return array{0: int, 1: array<string, mixed>}|null the status and the answer
     */
    public static function of(\Closure $save, string $application, string $others): ?array
    {
        try {
            $save();
        } catch (HostRefusedSettings $refused) {
            // The host's own check refused them: its sentences, told apart from the package's faults.
            return [422, ['message' => $application, 'problems' => ['application' => $refused->problems()]]];
        } catch (InvalidSettings $invalid) {
            // A fault of a value stored past the check: the model refuses the whole, and nothing is written.
            return [422, ['message' => $others, 'problems' => ['settings' => $invalid->problems()]]];
        }

        return null;
    }
}
