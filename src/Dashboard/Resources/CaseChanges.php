<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\UtcSeconds;

/**
 * The history of a flow's case set as the dashboard reads it: each change said as what was and what became, by comparing
 * the two sets stored with it. A set stored badly in the past (not an object, a list where an object belongs) reads as
 * what can be read of it, never as an error. A read: nothing is written.
 */
final class CaseChanges
{
    public const PER_PAGE = 50;

    /** More cases changed than this is a set replaced, said as one row. */
    private const WHOLE = 10;

    /** @return array{data: list<array<string, mixed>>, next_page: ?int} */
    public function page(Flow $flow, int $page): array
    {
        // One row past the page says whether another follows, without a count.
        $rows = $flow->caseChanges()->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE + 1)->get();

        return [
            'data' => $rows->take(self::PER_PAGE)->map(fn (CaseChange $change) => $this->row($change))->values()->all(),
            'next_page' => $rows->count() > self::PER_PAGE ? $page + 1 : null,
        ];
    }

    /** The set as it stood before the change, for "Show the case as it was"; null when there was none or it cannot be read. */
    public function before(CaseChange $change): array
    {
        $set = self::set($change->before);

        return [
            'id' => (int) $change->getKey(),
            'hash' => $change->hash_before,
            'set' => $set === null ? null : CaseSet::written($set),
        ];
    }

    /** @return array{id: int, at: ?string, actor: ?string, via: string, hash_before: ?string, hash_after: ?string, changes: list<array{what: string, was: string, became: string}>} */
    public function row(CaseChange $change): array
    {
        return [
            'id' => (int) $change->getKey(),
            'at' => UtcSeconds::of($change->created_at),
            'actor' => $change->actor,
            'via' => $change->via,
            'hash_before' => $change->hash_before,
            'hash_after' => $change->hash_after,
            'changes' => $this->compare(self::set($change->before), self::set($change->after)),
        ];
    }

    /** @return ?array<string, mixed> */
    private static function set(mixed $stored): ?array
    {
        return is_array($stored) ? $stored : null;
    }

    /**
     * In the spec's order: the runs, each group added, removed or changed, the judge, then each case by id.
     *
     * @return list<array{what: string, was: string, became: string}>
     */
    private function compare(?array $before, ?array $after): array
    {
        $cases = [];
        // The ids of the cases changed: a case changed in several ways is still one case.
        $changed = [];
        $rows = [];
        $was = self::cases($before);
        $became = self::cases($after);
        foreach (array_unique([...array_keys($was), ...array_keys($became)]) as $id) {
            $id = (string) $id;
            if (! isset($was[$id])) {
                $cases[] = $this->said("The case {$id}", 'none', 'added');
            } elseif (! isset($became[$id])) {
                $cases[] = $this->said("The case {$id}", 'present', 'removed');
            } else {
                $said = $this->changedCase($id, $was[$id], $became[$id]);
                if ($said === []) {
                    continue;
                }
                array_push($cases, ...$said);
            }
            $changed[$id] = true;
        }

        $runsWas = self::text($before['runs'] ?? null);
        $runsBecame = self::text($after['runs'] ?? null);
        if ($runsWas !== $runsBecame) {
            $rows[] = $this->said('The runs', $runsWas, $runsBecame);
        }

        $groupsWas = self::groups($before);
        $groupsBecame = self::groups($after);
        foreach (array_unique([...array_keys($groupsWas), ...array_keys($groupsBecame)]) as $name) {
            $name = (string) $name;
            $a = array_key_exists($name, $groupsWas) ? self::group($groupsWas[$name]) : 'none';
            $b = array_key_exists($name, $groupsBecame) ? self::group($groupsBecame[$name]) : 'none';
            if (self::canonical($groupsWas[$name] ?? null) !== self::canonical($groupsBecame[$name] ?? null)) {
                $rows[] = $this->said("The group {$name}", $a, $b);
            }
        }

        $judgeWas = $before['judge'] ?? null;
        $judgeBecame = $after['judge'] ?? null;
        if (self::canonical($judgeWas) !== self::canonical($judgeBecame)) {
            $judgeSaid = self::judge($judgeBecame);
            if (is_array($judgeWas) && is_array($judgeBecame) && ($judgeWas['instructions'] ?? null) !== ($judgeBecame['instructions'] ?? null)) {
                $judgeSaid .= ', its instructions worded otherwise';
            }
            $rows[] = $this->said('The judge', self::judge($judgeWas), $judgeSaid);
        }

        // A set made, taken away or replaced wholesale says its cases once.
        if (count($changed) > self::WHOLE || (($before === null) !== ($after === null))) {
            $cases = [$this->said('The whole set', self::plural(count($was)), self::plural(count($became)))];
        }

        return [...$rows, ...$cases];
    }

    /** @return list<array{what: string, was: string, became: string}> */
    private function changedCase(string $id, array $was, array $became): array
    {
        $rows = [];
        foreach (['turns' => 'its turns', 'checks' => 'its checks', 'approvals' => 'its approvals', 'subflows' => 'what its called flows answer', 'good' => 'its good examples', 'bad' => 'its bad examples'] as $key => $label) {
            $a = is_array($was[$key] ?? null) ? $was[$key] : [];
            $b = is_array($became[$key] ?? null) ? $became[$key] : [];
            if (self::canonical($a) === self::canonical($b)) {
                continue;
            }
            $rows[] = count($a) === count($b)
                ? $this->said("The case {$id}, {$label}", (string) count($a), count($b).', worded otherwise')
                : $this->said("The case {$id}, {$label}", (string) count($a), (string) count($b));
        }
        if (($was['group'] ?? null) !== ($became['group'] ?? null)) {
            $rows[] = $this->said("The case {$id}, its group", self::text($was['group'] ?? null), self::text($became['group'] ?? null));
        }

        return $rows;
    }

    /** The cases that can be told apart, by id. @return array<string, array<string, mixed>> */
    private static function cases(?array $set): array
    {
        $cases = [];
        foreach (is_array($set['cases'] ?? null) ? $set['cases'] : [] as $case) {
            if (is_array($case) && is_string($case['id'] ?? null)) {
                $cases[$case['id']] = $case;
            }
        }

        return $cases;
    }

    /** A count of cases in words: "1 case", "4 cases". */
    private static function plural(int $n): string
    {
        return $n.($n === 1 ? ' case' : ' cases');
    }

    /** @return array<string, mixed> the set's groups by name; none when they are not an object */
    private static function groups(?array $set): array
    {
        $groups = $set['groups'] ?? null;

        return Json::isObject($groups) ? $groups : [];
    }

    private static function group(mixed $group): string
    {
        if (! is_array($group)) {
            return self::text($group);
        }
        $parts = [is_string($group['kind'] ?? null) ? $group['kind'] : 'no kind'];
        if (array_key_exists('threshold', $group)) {
            $parts[] = 'threshold '.self::text($group['threshold']);
        }

        return implode(', ', $parts);
    }

    /** A judge in words: its model, then its keys other than the model and the instructions as JSON. */
    private static function judge(mixed $judge): string
    {
        if (! is_array($judge) || array_is_list($judge)) {
            return self::text($judge);
        }
        $said = 'model '.(is_string($judge['model'] ?? null) ? $judge['model'] : 'none');
        $others = array_diff_key($judge, ['model' => true, 'instructions' => true]);

        return $others === [] ? $said : $said.', '.self::text($others);
    }

    private static function text(mixed $value): string
    {
        if ($value === null) {
            return 'none';
        }

        return is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /** A value in one form whatever the order of an object's keys, so that only a real difference is told. */
    private static function canonical(mixed $value): string
    {
        $sort = function (mixed $v) use (&$sort) {
            if (! is_array($v)) {
                return $v;
            }
            $v = array_map($sort, $v);
            if (! array_is_list($v)) {
                ksort($v);
            }

            return $v;
        };

        return (string) json_encode($sort($value));
    }

    /** @return array{what: string, was: string, became: string} */
    private function said(string $what, string $was, string $became): array
    {
        return ['what' => $what, 'was' => $was, 'became' => $became];
    }
}
