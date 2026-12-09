<?php

namespace NeuroMomentum\Plexus\Dashboard;

use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Registry;

/**
 * Changes a flow's case set by one case (saved, added or deleted) or by its own fields (runs, groups and judge), and
 * nothing else of the flow: in one transaction that reads the flow's row again for update, compares the stamp the page
 * read with the stored `cases_hash`, refuses a stored set that no longer reads here, applies the one change, checks the
 * result as `CaseSet::fromArray()` reads it and saves through the model, which stores the set normalised with its hash
 * and records the change, as for `Plexus::cases()`.
 */
final class CaseWriting
{
    public const STALE = 'The cases of this flow have been changed since the page read them: read them again.';

    public const CASE_UNSOUND = 'The case has problems.';

    public const SET_UNSOUND = 'The set has problems.';

    public const NONE = 'This flow has no case set yet: give it runs and groups first.';

    public const LAST = 'A case set needs at least one case.';

    public const UNREADABLE = "The flow's stored cases no longer read here, so none can be saved from this page: register the checks they use again, or set them right with php artisan plexus:cases.";

    /** The keys a write of the set's own fields takes; `case` too, only for a flow that has no set yet. */
    public const FIELDS = ['runs', 'groups', 'judge', 'stamp'];

    public function __construct(private readonly Registry $registry) {}

    public static function unknown(string $id): string
    {
        return "There is no case {$id} in this flow's set.";
    }

    /**
     * Replaces the stored case of this id with $case, which may rename it.
     *
     * @return array{0: int, 1: array<string, mixed>} the status and the answer
     */
    public function save(Flow $flow, string $id, array $case, ?string $stamp): array
    {
        return $this->write($flow, $stamp, self::CASE_UNSOUND, function (?array $set) use ($id, $case) {
            $index = self::find($set, $id);
            if ($index === null) {
                return [404, ['message' => self::unknown($id)]];
            }
            $set['cases'][$index] = $case;

            return [$set, $index];
        });
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function add(Flow $flow, array $case, ?string $stamp): array
    {
        return $this->write($flow, $stamp, self::CASE_UNSOUND, function (?array $set) use ($case) {
            if ($set === null) {
                return [422, ['message' => self::NONE]];
            }
            $set['cases'][] = $case;

            return [$set, count($set['cases']) - 1];
        });
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    public function delete(Flow $flow, string $id, ?string $stamp): array
    {
        return $this->write($flow, $stamp, self::CASE_UNSOUND, function (?array $set) use ($id) {
            $index = self::find($set, $id);
            if ($index === null) {
                return [404, ['message' => self::unknown($id)]];
            }
            if (count($set['cases']) === 1) {
                return [422, ['message' => self::LAST]];
            }
            array_splice($set['cases'], $index, 1);

            return [$set, null];
        });
    }

    /**
     * Replaces the set's runs, groups and judge, and keeps its cases: a runs left out is the rules' default, and a judge
     * null or left out is none. A flow with no set is given one with $body's `case` as its first case; with a set
     * stored, `case` is refused as an unknown key, as any key but the set's fields and the stamp is.
     *
     * @param  array<array-key, mixed>  $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function setFields(Flow $flow, array $body, ?string $stamp): array
    {
        return $this->write($flow, $stamp, self::SET_UNSOUND, function (?array $set) use ($body) {
            $unknown = [];
            foreach (array_keys($body) as $key) {
                if (in_array($key, self::FIELDS, true) || ($key === 'case' && $set === null)) {
                    continue;
                }
                $unknown[] = $key === 'case' ? 'case is not a known key when the flow has a case set' : "{$key} is not a known key";
            }
            if ($unknown !== []) {
                return [422, ['message' => self::SET_UNSOUND, 'problems' => (object) ['set' => $unknown]]];
            }

            $changed = array_intersect_key($body, ['runs' => true, 'groups' => true]);
            if (($body['judge'] ?? null) !== null) {
                $changed['judge'] = $body['judge'];
            }
            if ($set === null) {
                // A set is never stored empty: its first case comes with it, and is faulted by its fields.
                $changed['cases'] = array_key_exists('case', $body) ? [$body['case']] : [];

                return [$changed, array_key_exists('case', $body) ? 0 : null];
            }
            $changed['cases'] = $set['cases'];

            return [$changed, null];
        });
    }

    /**
     * The one transaction every write runs in. $change is handed the stored set (null when there is none) and gives the
     * set as it would be with the change and the index of the case it wrote (null for none), or a refusal: a status and
     * its answer.
     *
     * @param  \Closure(?array): array{0: int|array, 1: int|array|null}  $change
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function write(Flow $flow, ?string $stamp, string $unsound, \Closure $change): array
    {
        return (new Flow)->getConnection()->transaction(function () use ($flow, $stamp, $unsound, $change) {
            $row = Flow::query()->whereKey($flow->getKey())->lockForUpdate()->first();
            if ($row === null) {
                return [404, ['message' => 'Not found.']];
            }

            $stored = $row->cases_hash;
            if ($stored === null ? $stamp !== null : ($stamp === null || ! hash_equals($stored, $stamp))) {
                return [409, ['message' => self::STALE]];
            }

            $set = is_array($row->cases) ? $row->cases : null;

            try {
                // A set that no longer reads here is never stored from a page, the change's or another: the console
                // is the way out.
                if ($set !== null && ($faults = CaseSet::faults($set, $this->registry)) !== []) {
                    return [422, ['message' => self::UNREADABLE, 'problems' => (object) ['set' => array_column($faults, 1)]]];
                }

                [$changed, $index] = $change($set);
                if (is_int($changed)) {
                    return [$changed, $index];
                }

                $faults = CaseSet::faults($changed, $this->registry);
            } catch (CheckThrew $threw) {
                report($threw->getPrevious());

                return [422, ['message' => $threw->getMessage()]];
            }
            if ($faults !== []) {
                return [422, ['message' => $unsound, 'problems' => CaseSet::grouped(self::ownId($faults, $changed, $index), $index)]];
            }

            // The model stores it normalised, with its hash, and records the change under the dashboard's mark.
            $row->cases = $changed;
            $row->save();

            return [200, ['saved' => true, 'stamp' => $row->cases_hash]];
        }, 3);
    }

    /**
     * The written case's id taken by a case after it is faulted at that later case; it is the written case's fault, as
     * a try says it: placed under its id, by its id. The stored set read here, so only the written case can collide.
     *
     * @param  list<array{0: list<int|string>, 1: string}>  $faults
     * @return list<array{0: list<int|string>, 1: string}>
     */
    private static function ownId(array $faults, array $set, ?int $index): array
    {
        $id = $index === null ? null : ($set['cases'][$index]['id'] ?? null);
        if (! is_string($id)) {
            return $faults;
        }

        return array_map(function (array $fault) use ($set, $index, $id) {
            [$at, $sentence] = $fault;
            $other = count($at) === 3 && $at[0] === 'cases' && $at[2] === 'id' && $at[1] !== $index ? ($set['cases'][$at[1]]['id'] ?? null) : null;

            return is_string($other) && mb_strtolower($other) === mb_strtolower($id) && $sentence === "{$other}: the id is used twice"
                ? [['cases', $index, 'id'], "{$id}: the id is used twice"]
                : $fault;
        }, $faults);
    }

    /** The place of the case of exactly this id in the stored set; null when it holds none, or there is no set. */
    private static function find(?array $set, string $id): ?int
    {
        foreach (is_array($set['cases'] ?? null) ? $set['cases'] : [] as $index => $case) {
            if (is_array($case) && ($case['id'] ?? null) === $id) {
                return $index;
            }
        }

        return null;
    }
}
