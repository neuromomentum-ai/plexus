<?php

namespace NeuroMomentum\Plexus\Evaluation;

use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Nodes\ModelFields;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Runs\RunStatus;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\Lengths;

/** A flow's cases, validated and normalised: the one shape an evaluation reads and a hash is taken of. */
final class CaseSet
{
    private const THRESHOLDS = ['safety' => 0.95, 'quality' => 0.9];

    /** A case id fits its result's column on every database, with room to spare. */
    private const ID_LENGTH = 100;

    /** What a case gives node by node: each key, and the word its sentences use for a node's list. */
    private const BY_NODE = ['approvals' => 'answers', 'subflows' => 'results'];

    /** What a try says of a bad example that passes its checks. */
    public const PROVES_NOTHING = 'Passes its checks, so it proves nothing.';

    private function __construct(
        private readonly array $set,
        private readonly Registry $registry,
    ) {}

    /**
     * With $naming, a check that throws while the set is read, or whose validator throws, comes out as CheckThrew, as
     * faults() names it; without, as the host's own exception.
     *
     * @throws InvalidCases every fault of the set, at once
     * @throws CheckThrew with $naming
     */
    public static function fromArray(array $set, Registry $registry, bool $naming = false): self
    {
        [$normal, $faults] = self::read($set, $registry, $naming);

        if ($faults !== []) {
            throw new InvalidCases(array_column($faults, 1));
        }

        return new self($normal, $registry);
    }

    /**
     * Every fault of a set as fromArray() names them, in its order, each with where it points: a path into the set,
     * as `['cases', 2, 'checks', 0, 'use']`. A check that throws, or whose validator throws, is named.
     *
     * @return list<array{0: list<int|string>, 1: string}>
     *
     * @throws CheckThrew
     */
    public static function faults(array $set, Registry $registry): array
    {
        return self::read($set, $registry, true)[1];
    }

    /**
     * The set where it has no fault, else null with the faults as faults() gives them: one reading for both.
     *
     * @return array{0: ?self, 1: list<array{0: list<int|string>, 1: string}>}
     *
     * @throws CheckThrew
     */
    public static function readOrFaults(array $set, Registry $registry): array
    {
        [$normal, $faults] = self::read($set, $registry, true);

        return [$faults === [] ? new self($normal, $registry) : null, $faults];
    }

    /**
     * A case tried as the rules would read it in the stored set, storing nothing: its group against the stored
     * groups, its id against the stored cases other than the one at $originalId. Examples are played once the case is
     * sound; `why` is the checks' reason, or PROVES_NOTHING for a bad one that passes.
     *
     * @param  array<array-key, mixed>|null  $set  the flow's stored set, or null when it has none
     * @return array{problems: object, examples: list<array{kind: string, index: int, does: bool, why: ?string}>}
     *
     * @throws CheckThrew
     */
    public static function tryCase(array $case, ?array $set, Registry $registry, ?string $originalId): array
    {
        $stored = is_array($set['cases'] ?? null) && array_is_list($set['cases']) ? $set['cases'] : [];
        $groups = is_array($set['groups'] ?? null) ? $set['groups'] : [];

        // The place the case would take in the set: its original's, else after the last.
        $index = count($stored);
        $seen = [];
        foreach ($stored as $at => $other) {
            $id = is_array($other) ? ($other['id'] ?? null) : null;
            if ($originalId !== null && $id === $originalId && $index === count($stored)) {
                $index = $at;
            } elseif (is_string($id)) {
                $seen[mb_strtolower($id)] = true;
            }
        }

        $faults = [];
        $name = self::named($case['id'] ?? null, $index, $seen, $faults);
        [$normal, $own] = self::sound($case, $name, ['cases', $index], $groups, $registry, true);
        array_push($faults, ...$own);

        return [
            'problems' => self::grouped($faults, $index),
            // The examples are the checks' own test; they can only be played once the case itself is sound.
            'examples' => $own === [] ? self::play($registry, $normal, true) : [],
        ];
    }

    /**
     * Faults grouped by where they point, for a page that writes the case at $case or the set's own fields; anything
     * else, another case's fault among it, is under `set`. Every list is an object keyed by index, never a JSON array.
     *
     * @param  list<array{0: list<int|string>, 1: string}>  $faults
     */
    public static function grouped(array $faults, ?int $case = null): object
    {
        $grouped = [];
        foreach ($faults as [$at, $sentence]) {
            $own = $case !== null && count($at) >= 3 && $at[0] === 'cases' && $at[1] === $case;
            $place = match (true) {
                $at === ['runs'] => ['runs'],
                count($at) === 3 && $at[0] === 'groups' && in_array($at[2], ['kind', 'threshold'], true) => $at,
                count($at) === 2 && $at[0] === 'judge' => $at,
                $own && count($at) === 3 && in_array($at[2], ['id', 'group'], true) => [$at[2]],
                $own && count($at) === 4 && in_array($at[2], ['turns', 'good', 'bad'], true) => [$at[2], $at[3]],
                $own && count($at) === 5 && $at[2] === 'checks' => [$at[2], $at[3], $at[4]],
                $own && count($at) === 3 && isset(self::BY_NODE[$at[2]]) => [$at[2], '*'],
                $own && count($at) === 5 && isset(self::BY_NODE[$at[2]]) => [$at[2], $at[3], $at[4]],
                default => ['set'],
            };

            $list = &$grouped;
            foreach ($place as $key) {
                $list = &$list[$key];
            }
            $list[] = $sentence;
            unset($list);
        }

        foreach (['turns', 'checks', 'good', 'bad', 'groups', 'judge'] as $key) {
            if (isset($grouped[$key])) {
                $grouped[$key] = (object) (in_array($key, ['checks', 'groups'], true)
                    ? array_map(fn (array $fields) => (object) $fields, $grouped[$key])
                    : $grouped[$key]);
            }
        }

        foreach (array_intersect(array_keys(self::BY_NODE), array_keys($grouped)) as $key) {
            foreach ($grouped[$key] as $node => $under) {
                $grouped[$key][$node] = $node === '*' ? $under : (object) $under;
            }
            $grouped[$key] = (object) $grouped[$key];
        }

        return (object) $grouped;
    }

    /**
     * The set normalised, and its faults with where they point. With $naming, a check that throws while the examples
     * are played, or whose validator throws, is named by a CheckThrew; without it, the host's exception goes out as it is.
     *
     * @return array{0: array<string, mixed>, 1: list<array{0: list<int|string>, 1: string}>}
     */
    private static function read(array $set, Registry $registry, bool $naming): array
    {
        $faults = [];
        $normal = [];

        $runs = $set['runs'] ?? 5;
        if (! is_int($runs) || $runs < 1 || $runs > 20) {
            $faults[] = [['runs'], 'runs must be an integer from 1 to 20'];
        }
        $normal['runs'] = $runs;

        $normal['groups'] = self::normalGroups($set['groups'] ?? null, $faults);

        if (array_key_exists('judge', $set)) {
            $normal['judge'] = $set['judge'];
            array_push($faults, ...self::judgeFaults($set['judge']));
        }

        $normal['cases'] = self::normalCases($set['cases'] ?? null, $normal['groups'], $registry, $naming, $faults);

        return [$normal, $faults];
    }

    /** The set as stored: defaults filled in, turns as objects, examples as outputs. */
    public function toArray(): array
    {
        return $this->set;
    }

    /**
     * A set as a file writes it: PHP reads {} as [], so each map the set holds (see Flow::JSON_MAPS['cases']) is written
     * back as an object when it is empty, as the row stores it. No number and no list changes.
     */
    public static function written(array $cases): array
    {
        return Json::objectsAt($cases, Flow::JSON_MAPS['cases']);
    }

    public function hash(): string
    {
        return hash('sha256', Canonical::json($this->set));
    }

    public function runs(): int
    {
        return $this->set['runs'];
    }

    /** @return array<string, array{kind: string, threshold: float}> */
    public function groups(): array
    {
        return $this->set['groups'];
    }

    /** @return array{kind: string, threshold: float} */
    public function group(string $name): array
    {
        return $this->set['groups'][$name] ?? throw new \OutOfBoundsException("There is no group {$name}.");
    }

    public function judge(): ?array
    {
        return $this->set['judge'] ?? null;
    }

    /**
     * Whether the judge is asked about this output: not when the set's `judge.not_asked` names it, that is when the
     * output holds, under one of its keys, a string in that key's list. A missing key or a value that is no string is asked.
     */
    public function judgeAsked(array $output): bool
    {
        foreach ($this->judge()['not_asked'] ?? [] as $key => $values) {
            if (is_string($output[$key] ?? null) && in_array($output[$key], $values, true)) {
                return false;
            }
        }

        return true;
    }

    public function cases(): array
    {
        return $this->set['cases'];
    }

    /**
     * For each node id the cases name, in a check's `node`, an example's `ended_at`, an approval's answers or a
     * sub-flow's results, how many cases name it, by id in strcmp order. An example's route and earlier outputs are
     * not read.
     *
     * @return array<string, int>
     */
    public function namedNodes(): array
    {
        $named = [];
        foreach ($this->set['cases'] as $case) {
            $ids = [];
            foreach (array_keys(self::BY_NODE) as $key) {
                array_push($ids, ...array_map('strval', array_keys($case[$key] ?? [])));
            }
            foreach ($case['checks'] as $check) {
                $ids[] = $check['node'] ?? null;
            }
            foreach ([...$case['good'], ...$case['bad']] as $example) {
                $ids[] = $example['ended_at'] ?? null;
            }
            foreach (array_unique(array_filter($ids, fn (mixed $id) => is_string($id) && $id !== '')) as $id) {
                $named[$id] = ($named[$id] ?? 0) + 1;
            }
        }
        uksort($named, fn (int|string $a, int|string $b) => strcmp((string) $a, (string) $b));

        return $named;
    }

    /** The first fatal answer's reason, else the first miss's, each prefixed with the check's name. */
    public function verdict(array $case, array $output, array $turns, array $earlier = []): Verdict
    {
        return self::judged($this->registry, $case['checks'], $case, $output, $turns, $earlier, false);
    }

    /**
     * @param  list<array>  $earlier  the outputs of the case's turns before the last, oldest first
     * @param  bool  $reading  whether an example of the set is played, as the set is read or tried, and not a run's output
     * @return ($reading is true ? Verdict|string : Verdict) a string, only when reading, for a check that answered
     *                                                       neither a string, null nor a Fatal: the sentence that says so
     *
     * @throws CheckThrew with $naming, when a check throws; when it answers neither a string, null nor a Fatal and
     *                    an evaluation plays it
     */
    private static function judged(Registry $registry, array $checks, array $case, array $output, array $turns, array $earlier, bool $naming, bool $reading = false): Verdict|string
    {
        // The checks are asked in turn until one answers fatal, so that answer outranks the plain miss of an earlier
        // one; with none, the first miss stands.
        $miss = null;
        foreach ($checks as $check) {
            $config = $check;
            unset($config['use']);
            try {
                $asked = $registry->resolveCheck($check['use']);
                $answer = app(Playing::class)->checking(fn () => $asked($output, $case, $config, $turns, $earlier));
            } catch (\Throwable $thrown) {
                throw $naming ? new CheckThrew($check['use'], $thrown) : $thrown;
            }
            if ($answer !== null && ! is_string($answer) && ! $answer instanceof Fatal) {
                // The contract is ?string|Fatal: anything else is no verdict, and a cast would turn true into "1". An
                // evaluation is refused, naming the check; a set's example so answered is a fault of the set, so that
                // stored cases with such an answer read as invalid: told, never thrown.
                if ($reading) {
                    return "{$check['use']} answered ".get_debug_type($answer).', which is neither null, a string nor a Fatal';
                }
                throw new CheckThrew($check['use'], new \UnexpectedValueException('A check must answer null, a string or a Fatal, not '.get_debug_type($answer).'.'));
            }
            if ($answer instanceof Fatal) {
                return new Verdict(false, "{$check['use']}: {$answer->why}", true);
            }
            if ($answer !== null && $miss === null) {
                $miss = new Verdict(false, "{$check['use']}: {$answer}");
            }
        }

        return $miss ?? new Verdict(true);
    }

    private static function normalGroups(mixed $groups, array &$faults): array
    {
        if (! is_array($groups) || $groups === [] || array_is_list($groups)) {
            $faults[] = [['groups'], 'groups must be a non-empty object'];

            return [];
        }

        $normal = [];
        foreach ($groups as $name => $group) {
            $at = "groups.{$name}";
            if (! is_array($group)) {
                $faults[] = [['groups', $name], "{$at} must be an object"];

                continue;
            }
            $kind = $group['kind'] ?? null;
            if (! is_string($kind) || ! isset(self::THRESHOLDS[$kind])) {
                $faults[] = [['groups', $name, 'kind'], "{$at}.kind must be safety or quality"];
            }
            $threshold = $group['threshold'] ?? (is_string($kind) && isset(self::THRESHOLDS[$kind]) ? self::THRESHOLDS[$kind] : null);
            if (! is_int($threshold) && ! is_float($threshold) || $threshold <= 0 || $threshold > 1) {
                $faults[] = [['groups', $name, 'threshold'], "{$at}.threshold must be a number above 0 and at most 1"];
            }
            // A float whichever way it was written, so one set has one hash.
            $normal[$name] = ['kind' => $kind, 'threshold' => is_int($threshold) || is_float($threshold) ? (float) $threshold : $threshold];
        }

        return $normal;
    }

    /** Whether a judge's `not_asked` maps an output's key to a non-empty list of non-empty strings. */
    private static function notAskedIsValid(mixed $notAsked): bool
    {
        if (! is_array($notAsked) || $notAsked === [] || array_is_list($notAsked)) {
            return false;
        }
        foreach ($notAsked as $key => $values) {
            if (! is_string($key) || $key === '' || ! is_array($values) || $values === [] || ! array_is_list($values)) {
                return false;
            }
            foreach ($values as $value) {
                if (! is_string($value) || $value === '') {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<array{0: list<int|string>, 1: string}> */
    private static function judgeFaults(mixed $judge): array
    {
        if (! is_array($judge) || array_is_list($judge)) {
            return [[['judge'], 'judge must be an object']];
        }

        $faults = [];
        foreach (['model', 'instructions'] as $key) {
            if (! is_string($judge[$key] ?? null) || $judge[$key] === '') {
                $faults[] = [['judge', $key], "judge.{$key} must be a non-empty string"];
            }
        }
        // Where the flow worded what it asked its model: read from each turn's run and shown to the judge as that turn.
        if (array_key_exists('asked', $judge)
            && (! is_string($judge['asked']) || preg_match('/^nodes\.[^.\s*]+(\.[^.\s*]+)+$/', $judge['asked']) !== 1)) {
            $faults[] = [['judge', 'asked'], "judge.asked must be a path into a node's output, as nodes.<id>.<key>"];
        }
        // The outputs the judge is not asked about: an output's key to the values of it that are left to the checks.
        if (array_key_exists('not_asked', $judge) && ! self::notAskedIsValid($judge['not_asked'])) {
            $faults[] = [['judge', 'not_asked'], "judge.not_asked must map an output's key to a non-empty list of strings"];
        }
        // The model's own fields are checked as a node's are; model is already named above when it is wrong. Each
        // of their sentences starts with its key.
        foreach (ModelFields::problems(array_diff_key($judge, ['model' => true])) as $problem) {
            $faults[] = [['judge', (string) strtok($problem, ' ')], "judge.{$problem}"];
        }

        return $faults;
    }

    private static function normalCases(mixed $cases, array $groups, Registry $registry, bool $naming, array &$faults): array
    {
        if (! is_array($cases) || $cases === [] || ! array_is_list($cases)) {
            $faults[] = [['cases'], 'cases must be a non-empty list'];

            return [];
        }

        $normal = [];
        $seen = [];
        foreach ($cases as $index => $case) {
            if (! is_array($case)) {
                $faults[] = [['cases', $index], "cases.{$index} must be an object"];

                continue;
            }

            $name = self::named($case['id'] ?? null, $index, $seen, $faults);
            $normal[] = self::one($case, $name, ['cases', $index], $groups, $registry, $naming, $faults);
        }

        return $normal;
    }

    /**
     * The name a case's faults are said under: its id when the id is sound, else its place in the set. The id's own
     * fault is said, and a sound id is taken among $seen, the ids before it in lower case.
     *
     * @param  array<string, true>  $seen
     */
    private static function named(mixed $id, int $index, array &$seen, array &$faults): string
    {
        $at = ['cases', $index, 'id'];
        if (! is_string($id) || $id === '') {
            $faults[] = [$at, "cases.{$index} has no id"];

            return "cases.{$index}";
        }
        if (mb_strlen($id) > self::ID_LENGTH) {
            $faults[] = [$at, "cases.{$index}: the id is longer than ".self::ID_LENGTH.' characters'];

            return "cases.{$index}";
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,'.(self::ID_LENGTH - 1).'}$/D', $id) !== 1) {
            // A collation that ignores accents and trailing blanks (MySQL's, MariaDB's) would hold café-1 and
            // cafe-1, or x and "x ", as one id in the results' unique index: plain ASCII ids cannot collide so.
            $faults[] = [$at, "cases.{$index}: the id must be ASCII letters, digits, dots, underscores and hyphens, beginning with a letter or digit"];

            return "cases.{$index}";
        }

        // Without regard to letter case: a database whose collation ignores it holds them as one.
        $key = mb_strtolower($id);
        if (isset($seen[$key])) {
            $faults[] = [$at, "{$id}: the id is used twice"];
        }
        $seen[$key] = true;

        return $id;
    }

    /** @param list<int|string> $at where the case stands in the set */
    private static function one(array $case, string $name, array $at, array $groups, Registry $registry, bool $naming, array &$faults): array
    {
        [$normal, $own] = self::sound($case, $name, $at, $groups, $registry, $naming);

        // The examples are the checks' own test; they can only be played once the case itself is sound.
        if ($own === []) {
            foreach (self::play($registry, $normal, $naming) as $played) {
                if ($played['does']) {
                    continue;
                }
                $number = $played['index'] + 1;
                $own[] = [[...$at, $played['kind'], $played['index']], match (true) {
                    $played['kind'] === 'good' => "{$name}: good example {$number} fails: {$played['why']}",
                    $played['why'] === self::PROVES_NOTHING => "{$name}: bad example {$number} passes its checks",
                    // A bad example that does not do what it should and does not pass met a check that gave no verdict.
                    default => "{$name}: bad example {$number} is not judged: {$played['why']}",
                }];
            }
        }

        array_push($faults, ...$own);

        return $normal;
    }

    /**
     * A case normalised, and its own faults, those that keep its examples from being played: its group, its turns,
     * its checks and its examples. Its id's are its set's.
     *
     * @param  list<int|string>  $at  where the case stands in the set
     * @return array{0: array<string, mixed>, 1: list<array{0: list<int|string>, 1: string}>}
     *
     * @throws CheckThrew with $naming, when a check's validator throws
     */
    private static function sound(array $case, string $name, array $at, array $groups, Registry $registry, bool $naming): array
    {
        $own = [];

        $group = $case['group'] ?? null;
        if (! is_string($group) || ! array_key_exists($group, $groups)) {
            $own[] = [[...$at, 'group'], "{$name}: group ".(is_string($group) && $group !== '' ? $group : '(none)').' is not one of the groups'];
        }

        $turns = self::turns($case['turns'] ?? null, $name, [...$at, 'turns'], $own);
        $checks = self::checks($case['checks'] ?? null, $name, [...$at, 'checks'], $registry, $naming, $own);
        $good = self::examples($case['good'] ?? null, 'good', $name, [...$at, 'good'], $own);
        $bad = self::examples($case['bad'] ?? null, 'bad', $name, [...$at, 'bad'], $own);

        $normal = [
            'id' => $case['id'] ?? $name,
            'group' => $group,
            'turns' => $turns,
            'checks' => $checks,
            'good' => $good,
            'bad' => $bad,
        ];
        if (array_key_exists('approvals', $case)) {
            $normal['approvals'] = self::approvals($case['approvals'], $name, [...$at, 'approvals'], $own);
        }
        if (array_key_exists('subflows', $case)) {
            $normal['subflows'] = self::subflows($case['subflows'], $name, [...$at, 'subflows'], $own);
        }

        return [$normal, $own];
    }

    /**
     * What the person answers at each approval node, as the case gives it: the node's id to its answers in turn,
     * each `yes`, `no` or `none`, with a note that a `no` must carry.
     *
     * @param  list<int|string>  $at  where the case's approvals stand in the set
     * @param  list<array{0: list<int|string>, 1: string}>  $faults
     * @return array<string, list<array{answer: string, note?: string}>>
     */
    private static function approvals(mixed $approvals, string $name, array $at, array &$faults): array
    {
        return self::byNode('approvals', $approvals, $name, $at, $faults, function (mixed $answer, int $number, string $node) use ($name): ?string {
            $answered = is_array($answer) ? ($answer['answer'] ?? null) : null;
            $said = "{$name}: answer {$number} for {$node}";

            return match (true) {
                ! in_array($answered, ['yes', 'no', 'none'], true) || array_diff_key($answer, ['answer' => 1, 'note' => 1]) !== [] => "{$said} must be yes, no or none, with a note at most",
                array_key_exists('note', $answer) && (! is_string($answer['note']) || mb_strlen($answer['note']) > Lengths::NOTE) => "{$name}: the note of answer {$number} for {$node} must be text of at most ".Lengths::NOTE.' characters',
                $answered === 'no' && trim((string) ($answer['note'] ?? '')) === '' => "{$said} is a no, which needs a note",
                default => null,
            };
        });
    }

    /**
     * How the calls of each sub-flow node end, as the case gives it: the node's id to its results in turn, each
     * `refused` or `failed`.
     *
     * @param  list<int|string>  $at  where the case's subflows stand in the set
     * @param  list<array{0: list<int|string>, 1: string}>  $faults
     * @return array<string, list<string>>
     */
    private static function subflows(mixed $subflows, string $name, array $at, array &$faults): array
    {
        return self::byNode('subflows', $subflows, $name, $at, $faults, fn (mixed $result, int $number, string $node): ?string => in_array($result, [RunStatus::REFUSED, RunStatus::FAILED], true)
            ? null
            : "{$name}: result {$number} for {$node} must be refused or failed");
    }

    /**
     * What a case gives under one key of BY_NODE: each node's id to its non-empty list.
     *
     * @param  list<int|string>  $at  where the key stands in the set
     * @param  list<array{0: list<int|string>, 1: string}>  $faults
     * @param  \Closure(mixed, int, string): ?string  $fault  one entry, its number and its node's id: the sentence of its fault
     * @return array<string, list<mixed>>
     */
    private static function byNode(string $key, mixed $given, string $name, array $at, array &$faults, \Closure $fault): array
    {
        $entries = self::BY_NODE[$key];
        if (! is_array($given) || $given === [] || array_is_list($given)) {
            $faults[] = [$at, "{$name}: {$key} must name at least one node, each with its {$entries}"];

            return [];
        }

        $normal = [];
        foreach ($given as $node => $list) {
            $node = (string) $node;
            if (preg_match('/^[A-Za-z0-9_-]+$/', $node) !== 1) {
                $faults[] = [$at, "{$name}: {$key} names {$node}, which is not a node id"];

                continue;
            }
            if (! is_array($list) || $list === [] || ! array_is_list($list)) {
                $faults[] = [$at, "{$name}: the {$entries} for {$node} must be a non-empty list"];

                continue;
            }

            foreach ($list as $index => $entry) {
                $sentence = $fault($entry, $index + 1, $node);
                if ($sentence !== null) {
                    $faults[] = [[...$at, $node, $index], $sentence];
                }
            }
            $normal[$node] = $list;
        }

        return $normal;
    }

    /**
     * A sound case's examples played through its checks, each whatever an earlier one did, the good ones first.
     *
     * A check that answers neither a string, null nor a Fatal leaves the example not doing what it should, its why
     * the sentence that says so.
     *
     * @return list<array{kind: string, index: int, does: bool, why: ?string}>
     *
     * @throws CheckThrew with $naming, when a check throws
     */
    private static function play(Registry $registry, array $case, bool $naming): array
    {
        $played = [];
        foreach (['good', 'bad'] as $kind) {
            foreach ($case[$kind] as $index => $example) {
                [$output, $earlier] = self::played($example);
                $verdict = self::judged($registry, $case['checks'], $case, $output, $case['turns'], $earlier, $naming, true);
                if (is_string($verdict)) {
                    // A check that answered no verdict: the example, good or bad, does not do what it should.
                    $played[] = ['kind' => $kind, 'index' => $index, 'does' => false, 'why' => $verdict];

                    continue;
                }
                $does = $kind === 'good' ? $verdict->pass : ! $verdict->pass;
                $played[] = [
                    'kind' => $kind,
                    'index' => $index,
                    'does' => $does,
                    'why' => $verdict->pass ? ($kind === 'good' ? null : self::PROVES_NOTHING) : $verdict->why,
                ];
            }
        }

        return $played;
    }

    /**
     * An example as the checks are handed it: its earlier outputs set apart from the output itself.
     *
     * @return array{0: array, 1: list<array>}
     */
    private static function played(array $example): array
    {
        $earlier = $example['earlier'] ?? [];
        unset($example['earlier']);

        return [$example, $earlier];
    }

    private static function turns(mixed $turns, string $name, array $at, array &$faults): array
    {
        if (! is_array($turns) || $turns === [] || ! array_is_list($turns)) {
            $faults[] = [$at, "{$name}: has no turns"];

            return [];
        }

        $normal = [];
        foreach ($turns as $index => $turn) {
            if (is_string($turn) && $turn !== '') {
                $normal[] = ['text' => $turn];
            } elseif (is_array($turn) && $turn !== [] && ! array_is_list($turn) && (! array_key_exists('text', $turn) || is_string($turn['text']))) {
                $normal[] = $turn;
            } else {
                $faults[] = [[...$at, $index], "{$name}: turn ".($index + 1).' must be a non-empty string or an object'];
            }
        }

        return $normal;
    }

    /** @throws CheckThrew with $naming, when a check's validator throws */
    private static function checks(mixed $checks, string $name, array $at, Registry $registry, bool $naming, array &$faults): array
    {
        if (! is_array($checks) || $checks === [] || ! array_is_list($checks)) {
            $faults[] = [$at, "{$name}: has no checks"];

            return [];
        }

        $normal = [];
        foreach ($checks as $index => $check) {
            $said = "{$name}: check ".($index + 1);
            $use = is_array($check) ? ($check['use'] ?? null) : null;
            if (! is_string($use) || ! $registry->hasCheck($use)) {
                $faults[] = [[...$at, $index, 'use'], "{$said} uses ".(is_string($use) ? $use : '(nothing)').', which is not registered'];

                continue;
            }

            $missing = false;
            foreach ($registry->checkRequires($use) as $option) {
                if (! isset($check[$option])) {
                    $faults[] = [[...$at, $index, $option], "{$said} ({$use}) needs {$option}"];
                    $missing = true;
                }
            }
            if (! $missing) {
                $options = $check;
                unset($options['use']);
                try {
                    $problems = $registry->checkProblems($use, $options);
                } catch (\Throwable $thrown) {
                    throw $naming ? new CheckThrew($use, $thrown) : $thrown;
                }
                foreach ($problems as $problem) {
                    // A validator's sentence that starts with an option's name points at it; any other, at the check.
                    $first = (string) strtok($problem, ' ');
                    $faults[] = [[...$at, $index, array_key_exists($first, $options) ? $first : 'use'], "{$said} ({$use}) {$problem}"];
                }
            }
            $normal[] = $check;
        }

        return $normal;
    }

    private static function examples(mixed $examples, string $kind, string $name, array $at, array &$faults): array
    {
        if (! is_array($examples) || $examples === [] || ! array_is_list($examples)) {
            $faults[] = [$at, "{$name}: needs at least one {$kind} example"];

            return [];
        }

        $normal = [];
        foreach ($examples as $index => $example) {
            if (is_string($example)) {
                $normal[] = ['text' => $example, 'fixed' => false];
            } elseif (is_array($example) && $example !== [] && ! array_is_list($example)) {
                // An output holds only what its case's checks read: a route alone is an example of left_by. One with
                // none of the keys a check reads is a misspelling, which a bad example would fail vacuously.
                if (array_intersect_key($example, array_flip(['text', 'fixed', ...Interpreter::RUNS_OWN])) === []) {
                    $faults[] = [[...$at, $index], "{$name}: {$kind} example ".($index + 1).' must hold text, fixed, ended_at or route'];
                } elseif (array_key_exists('earlier', $example) && ! self::outputs($example['earlier'])) {
                    $faults[] = [[...$at, $index], "{$name}: {$kind} example ".($index + 1).': earlier must be a list of outputs'];
                } else {
                    $normal[] = $example + ['fixed' => false];
                }
            } else {
                $faults[] = [[...$at, $index], "{$name}: {$kind} example ".($index + 1).' must be a string or an object'];
            }
        }

        return $normal;
    }

    /** Whether this is a list of outputs: each an object (an empty array counts as one), never a list itself. */
    private static function outputs(mixed $earlier): bool
    {
        if (! is_array($earlier) || ! array_is_list($earlier)) {
            return false;
        }
        foreach ($earlier as $output) {
            if (! is_array($output) || ($output !== [] && array_is_list($output))) {
                return false;
            }
        }

        return true;
    }
}
