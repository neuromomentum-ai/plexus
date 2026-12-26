<?php

namespace NeuroMomentum\Plexus\Triggers;

use NeuroMomentum\Plexus\Evaluation\Worker;
use NeuroMomentum\Plexus\Jobs\RunQueued;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** What a flow's trigger does at a firing: a setting of the flow that counts only for the trigger it was given to. */
final class Mode
{
    public const ON = 'on';

    public const OFF = 'off';

    public const TRIAL = 'trial';

    public const ALL = [self::ON, self::OFF, self::TRIAL];

    public const FIXED = 'What the application registers now is not what this version was made with, so its trigger cannot be turned on: make a new version.';

    public const GONE = 'The flow this trigger listens to is no longer here, so it cannot be turned on.';

    public const NO_RUNS = 'The trigger cannot start a run on this host: its queue would play the run inside the request that raised the event.';

    public const NO_RUNS_FLOW = 'The trigger cannot start a run on this host: its queue would play the run inside the process that ended the run it listens to.';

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

    /**
     * Whether making $version the flow's active one leaves its trigger off: off is the mode given to that very trigger.
     * A migration that has not run leaves none so.
     */
    public static function staysOff(Flow $flow, Version $version): bool
    {
        $trigger = (int) $flow->active_version_id === (int) $version->getKey() ? null : Trigger::of($version);

        return $trigger !== null && self::given($flow, $trigger) === self::OFF && Listener::migrated();
    }

    /** Why a trigger of this kind that is on starts no run on this host, or null. A mail's run is asked for on any queue. */
    public static function noRuns(string $kind): ?string
    {
        if ($kind === StartedBy::MAIL || Worker::works(RunQueued::class)) {
            return null;
        }

        return $kind === StartedBy::FLOW ? self::NO_RUNS_FLOW : self::NO_RUNS;
    }

    /** Why this mode cannot be set, or null. Only `on` while the source differs is refused, with GONE for a flow. */
    public static function whyNot(Trigger $trigger, string $mode, Registry $registry): ?string
    {
        if ($mode !== self::ON || ! $trigger->differs($registry)) {
            return null;
        }

        return $trigger->kind === StartedBy::FLOW ? self::GONE : self::FIXED;
    }

    /**
     * Gives the trigger this mode and saves the flow, whose save checks the settings and records the change. What waits
     * for a trigger that is on no more is settled after the commit, the outermost one where transactions are nested.
     */
    public static function set(Flow $flow, Trigger $trigger, string $mode): void
    {
        $settings = is_array($flow->settings) ? $flow->settings : [];
        $flow->settings = [...$settings, 'trigger' => ['listens' => $trigger->mark(), 'mode' => $mode]];
        $flow->save();
        if ($mode !== self::ON) {
            $flow->getConnection()->afterCommit(fn () => app(Pending::class)->settleAll($flow, $trigger, $mode));
        }
    }
}
