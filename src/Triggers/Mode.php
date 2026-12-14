<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;

/** What a flow's trigger does at a firing: a setting of the flow that counts only for the trigger it was given to. */
final class Mode
{
    public const ON = 'on';

    public const OFF = 'off';

    public const TRIAL = 'trial';

    public const ALL = [self::ON, self::OFF, self::TRIAL];

    public const FIXED = 'What the application registers now is not what this version was made with, so its trigger cannot be turned on: make a new version.';

    /**
     * The mode a person gave this very trigger, or null: none was given, it was given to another trigger, or what is
     * stored is not of the setting's shape.
     */
    public static function given(Flow $flow, Trigger $trigger): ?string
    {
        $mode = $flow->setting('trigger.mode');

        return in_array($mode, self::ALL, true) && $flow->setting('trigger.listens') === $trigger->mark() ? $mode : null;
    }

    /**
     * What a firing does now: the mode given to this very trigger, or trial when none was. While the source differs
     * from the version's, `on` reads as trial, and `off` stays off.
     */
    public static function of(Flow $flow, Trigger $trigger, Registry $registry): string
    {
        $given = self::given($flow, $trigger) ?? self::TRIAL;

        return $given === self::ON && $trigger->differs($registry) ? self::TRIAL : $given;
    }

    /**
     * Whether making $version the flow's active one turns its trigger on: it would be on, and the version active until
     * then has not the same trigger. A migration that has not run turns none on.
     */
    public static function comesOn(Flow $flow, Version $version, Registry $registry): bool
    {
        $trigger = (int) $flow->active_version_id === (int) $version->getKey() ? null : Trigger::of($version);
        if ($trigger === null || self::of($flow, $trigger, $registry) !== self::ON || ! Listener::migrated()) {
            return false;
        }
        $active = $flow->loadMissing('activeVersion')->activeVersion;

        return $active === null || Trigger::of($active)?->mark() !== $trigger->mark();
    }

    /** Why this mode cannot be set, or null. Only `on` while the source differs is refused, with FIXED. */
    public static function whyNot(Trigger $trigger, string $mode, Registry $registry): ?string
    {
        return $mode === self::ON && $trigger->differs($registry) ? self::FIXED : null;
    }

    /** Gives the trigger this mode and saves the flow, whose save checks the settings and records the change. */
    public static function set(Flow $flow, Trigger $trigger, string $mode): void
    {
        $settings = is_array($flow->settings) ? $flow->settings : [];
        $flow->settings = [...$settings, 'trigger' => ['listens' => $trigger->mark(), 'mode' => $mode]];
        $flow->save();
    }
}
