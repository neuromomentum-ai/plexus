<?php

namespace NeuroMomentum\Plexus\Dashboard\Resources;

use Illuminate\Http\Request;
use NeuroMomentum\Plexus\Dashboard\Abilities;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Evaluation\EvaluationStatus;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Models\CaseChange;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Nodes\ModelFields;
use NeuroMomentum\Plexus\Registry;

/**
 * A flow's case set as the dashboard reads it: whole, with the stamp a change is made from, what is wrong with it here,
 * the checks a case may use and its last changes, for one who may export it or change it; its counts for every reader
 * of the flow. A read: nothing is written.
 */
final class CaseResource
{
    private const RECENT = 3;

    /** The helps of the judge's model on a case set, by field. */
    private const JUDGE_HELPS = [
        'model' => 'One of the models of Settings.',
        'provider' => 'A provider of config/ai.php. It follows the model '
            .'where the catalog names the model\'s provider; the SDK\'s default when left at "The SDK\'s default".',
        'max_tokens' => 'An upper bound on the answer\'s length, a positive whole number; '
            .'the SDK\'s default when left empty.',
        'timeout' => 'Seconds the call may take, from 1 to 600; the SDK\'s default when left empty.',
    ];

    private readonly StoredCases $stored;

    public function __construct(private readonly Registry $registry, private readonly CaseChanges $history)
    {
        $this->stored = new StoredCases($registry);
    }

    /**
     * Who may read the set whole (one whom `exportPlexus` or `casePlexus` allows) and who may change it (`casePlexus`):
     * each gate asked once, by its own name.
     *
     * @return array{read: bool, change: bool}
     */
    public static function abilities(Request $request): array
    {
        $export = Abilities::allows($request, 'exportPlexus');
        $change = Abilities::allows($request, 'casePlexus');

        return ['read' => $export || $change, 'change' => $change];
    }

    /**
     * The counts every reader of the flow is given, whether the stored set still reads here, and what the reader may do;
     * when a check the set uses threw while its examples were played, its sentence, as the cases' own page says it.
     * $stored is the answer's reading of the set, when its other parts read it too.
     *
     * @param  array{read: bool, change: bool}  $may
     * @return array{count: int, groups: int, runs: ?int, readable: bool, can_read: bool, can_change: bool, threw: ?string}
     */
    public function box(Flow $flow, array $may, ?StoredCases $stored = null): array
    {
        $set = is_array($flow->cases) ? $flow->cases : null;
        $read = ($stored ?? $this->stored)->of($flow);

        return [
            'count' => is_array($set['cases'] ?? null) ? count($set['cases']) : 0,
            'groups' => is_array($set['groups'] ?? null) ? count($set['groups']) : 0,
            'runs' => is_int($set['runs'] ?? null) ? $set['runs'] : null,
            'readable' => $read['problems'] === [],
            'can_read' => $may['read'],
            'can_change' => $may['change'],
            'threw' => $read['threw'],
        ];
    }

    /**
     * The set and what is said of it; `takes` is what the newest version takes, which a case's turn is drawn and saved
     * by, and `runs_now` the active version's number.
     *
     * @return array{set: ?array, stamp: ?string, problems: list<string>, checks: list<array{name: string, requires: list<string>, fields: list<array<string, mixed>>, validates: bool}>, judge_fields: list<array<string, mixed>>, changes: list<array<string, mixed>>, can_change: bool, active: array{version: int, on_this_set: ?bool}|null, takes: ?array<string, mixed>, runs_now: ?int}
     */
    public function of(Flow $flow, bool $canChange): array
    {
        $active = $flow->activeVersion()->first();
        $newest = InputFields::newest($flow);

        return [
            'set' => is_array($flow->cases) ? CaseSet::written($flow->cases) : null,
            'stamp' => $flow->cases_hash,
            'problems' => $this->problems($flow),
            // Sorted by name, as the registry lists them.
            'checks' => array_map(fn (string $name) => [
                'name' => $name,
                'requires' => $this->registry->checkRequires($name),
                'fields' => $this->registry->checkFields($name),
                'validates' => $this->registry->checkValidates($name),
            ], $this->registry->checks()),
            'judge_fields' => $this->judgeFields(),
            'changes' => $flow->caseChanges()->limit(self::RECENT)->get()->map(fn (CaseChange $change) => $this->history->row($change))->all(),
            'can_change' => $canChange,
            'active' => $this->active($flow, $active),
            'takes' => $newest === null ? null : InputFields::taken($newest, $this->registry),
            'runs_now' => $active?->number,
        ];
    }

    /** @return list<array<string, mixed>> the model's fields in the words of a case set's judge, in no group */
    private function judgeFields(): array
    {
        return array_map(
            fn (array $field) => [
                ...array_diff_key($field, ['section' => true]),
                'help' => self::JUDGE_HELPS[$field['key']],
            ],
            ModelFields::form(),
        );
    }

    /**
     * Which set the active version's passing evaluation was made on, for the hash line of the cases' page: the version's
     * number, and whether that evaluation's set is the one stored now (null when the flow holds none). Null when the flow
     * has no active version, or its mark rests on no evaluation that passed.
     *
     * @return array{version: int, on_this_set: ?bool}|null
     */
    private function active(Flow $flow, ?Version $version): ?array
    {
        $evaluation = $version?->passedBy();
        if ($version === null || $evaluation === null || $evaluation->status !== EvaluationStatus::PASSED) {
            return null;
        }

        return [
            'version' => (int) $version->number,
            'on_this_set' => is_string($flow->cases_hash) ? $evaluation->cases_hash === $flow->cases_hash : null,
        ];
    }

    /**
     * What is wrong with the stored set here, as `CaseSet::fromArray()` says it: empty when it reads, or when there is
     * none. A check that throws while its examples are played is said in a sentence, and the host's exception reported.
     *
     * @return list<string>
     */
    public function problems(Flow $flow): array
    {
        return $this->stored->of($flow)['problems'];
    }
}
