<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Offers\Offer;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\UtcSeconds;

/**
 * Saves a flow's offer to outside agents, and nothing else of the flow: in one transaction that holds the flow's row,
 * compares the stamp the page read and saves through the model, whose guard keeps one name to one flow.
 */
final class OfferWriting
{
    public const STALE = 'The tool of this flow has been changed since the page read it: read it again.';

    public const UNSAVED = 'The tool could not be saved.';

    /** The hash of the stored key alone, its keys in one order whatever the database gives back. */
    public static function stamp(Flow $flow): string
    {
        $tool = $flow->setting('tool');

        return hash('sha256', serialize(is_array($tool) ? Canonical::sorted($tool) : $tool));
    }

    /** @return array<string, list<string>> what is wrong with the tool sent, by field; null ends an offer */
    public static function problems(mixed $tool): array
    {
        return $tool === null ? [] : Offer::problems(is_array($tool) ? $tool : []);
    }

    /**
     * @param  mixed  $tool  the name and the text to offer the flow by, or null to stop offering it
     * @return array{0: int, 1: array<string, mixed>} the status and the answer
     */
    public function save(Flow $flow, mixed $tool, mixed $stamp, ?string $by): array
    {
        $given = is_array($tool) ? $tool : [];
        $problems = self::problems($tool);
        if (! PageStamp::reads($stamp)) {
            $problems['stamp'] = [PageStamp::REFUSED];
        }
        if ($problems !== []) {
            return [422, ['problems' => $problems]];
        }

        // Only a new name can meet another's. The lock of the offers is then taken before the flow's own row, so that
        // on PostgreSQL two saves queue; on MySQL they may deadlock, and the transaction is tried again.
        $renames = isset($given['name']) && $given['name'] !== $flow->setting('tool.name');

        $write = function (Flow $row) use ($tool, $given, $by) {
            $settings = Offer::without((array) $row->settings);
            if ($tool !== null) {
                $was = Offer::of($row);
                $settings['tool'] = [
                    'name' => $given['name'],
                    'text' => $given['text'],
                    'since' => $was->since ?? UtcSeconds::of(now()),
                    'by' => $was === null ? $by : $was->by,
                ];
            }
            $row->fill(['settings' => $settings]);

            $refused = SettingsRefusals::of(fn () => $row->save(), self::UNSAVED, self::UNSAVED);
            if ($refused !== null) {
                return $this->besideTheField($refused, $given['name'] ?? null);
            }

            return [200, ['saved' => true, 'stamp' => self::stamp($row->refresh())]];
        };

        $first = $renames ? Offer::hold(...) : null;

        return StampedRow::write($flow, $stamp, self::stamp(...), self::STALE, $write, $first);
    }

    /**
     * The guard's refusal of a taken name is answered beside the name, where the window shows it.
     *
     * @param  array{0: int, 1: array<string, mixed>}  $refused
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function besideTheField(array $refused, ?string $name): array
    {
        $taken = Offer::taken((string) $name);

        return in_array($taken, $refused[1]['problems']['settings'] ?? [], true)
            ? [422, ['problems' => ['name' => [$taken]]]]
            : $refused;
    }
}
