<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use NeuroMomentum\Plexus\Dashboard\SettingsRefusals;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use PHPUnit\Framework\TestCase;

class SettingsRefusalsTest extends TestCase
{
    // Fails without: the host's refusal answered as a 422 under application, with the caller's sentence.
    public function test_the_applications_refusal_is_a_422_under_application()
    {
        $this->assertSame(
            [422, ['message' => 'The app said no.', 'problems' => ['application' => ['not on Fridays']]]],
            SettingsRefusals::of(fn () => throw new HostRefusedSettings(['not on Fridays']), 'The app said no.', 'Others.'),
        );
    }

    // Fails without: a fault of the stored settings answered as a 422 under settings.
    public function test_a_fault_of_the_other_settings_is_a_422_under_settings()
    {
        $this->assertSame(
            [422, ['message' => 'Others.', 'problems' => ['settings' => ['limits must be a list']]]],
            SettingsRefusals::of(fn () => throw new InvalidSettings(['limits must be a list']), 'The app said no.', 'Others.'),
        );
    }

    // Fails without: a save that passes run, and answered with null.
    public function test_a_save_that_passes_answers_null()
    {
        $saved = false;

        $this->assertNull(SettingsRefusals::of(function () use (&$saved) {
            $saved = true;

            return true;
        }, 'The app said no.', 'Others.'));
        $this->assertTrue($saved);
    }
}
