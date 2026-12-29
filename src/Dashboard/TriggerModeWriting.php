<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Dashboard\Resources\ListenerResource;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Triggers\Mode;

/**
 * Sets the mode of a flow's trigger at a record, an event, the end of a flow's run or a mail, and nothing else of the
 * flow: in one transaction that reads the flow's row again for update, compares the stamp the page read and saves
 * through the model.
 */
final class TriggerModeWriting
{
    public const STALE = 'The trigger of this flow has been changed since the page read it: read it again.';

    public const NONE = "This flow's active version does not start at a record, an event, the end of a flow's run or a mail.";

    public const APPLICATION = 'The application refused this mode.';

    public const OTHERS = "The flow's other settings have problems, so the mode cannot be set: set them right with php artisan plexus:settings.";

    public function __construct(private readonly Registry $registry) {}

    /** @return array{0: int, 1: array<string, mixed>} the status and the answer */
    public function save(Flow $flow, mixed $mode, mixed $stamp): array
    {
        $problems = [];
        if (! in_array($mode, Mode::ALL, true)) {
            $problems['mode'] = ['mode must be on, off or trial'];
        }
        if (! PageStamp::reads($stamp)) {
            $problems['stamp'] = [PageStamp::REFUSED];
        }
        if ($problems !== []) {
            return [422, ['problems' => $problems]];
        }
        // Asked here and held for the model's save: a check that fails in the transaction would abort it on PostgreSQL.
        Listener::migrated();

        return (new Flow)->getConnection()->transaction(function () use ($flow, $mode, $stamp) {
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return [404, ['message' => 'Not found.']];
            }

            $trigger = ListenerResource::trigger($row);
            if ($trigger === null) {
                return [409, ['message' => self::NONE]];
            }
            if (! hash_equals(ListenerResource::stamp($row, $trigger), $stamp)) {
                return [409, ['message' => self::STALE]];
            }

            $why = Mode::whyNot($trigger, $mode, $this->registry);
            if ($why !== null) {
                return [422, ['message' => $why]];
            }

            $refused = SettingsRefusals::of(fn () => Mode::set($row, $trigger, $mode), self::APPLICATION, self::OTHERS);
            if ($refused !== null) {
                return $refused;
            }

            return [200, ['saved' => true, 'mode' => $mode, 'stamp' => ListenerResource::stamp($row->refresh(), $trigger)]];
        }, 3);
    }
}
