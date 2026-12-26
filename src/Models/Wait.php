<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use NeuroMomentum\Plexus\Evaluation\Overruling;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Runs\WaitKind;
use NeuroMomentum\Plexus\Support\Lengths;
use NeuroMomentum\Plexus\Support\PlexusConfig;
use NeuroMomentum\Plexus\Support\RememberedTables;
use Throwable;

/**
 * One wait of a run at a node: what it waits for (`kind`, a WaitKind), until when (`due_at`), and once closed the
 * answer it was closed with (`answer`, a WaitAnswer) and by whom. A node that waits again in the same run makes a new
 * row, its `round` one more.
 */
class Wait extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    public $timestamps = false;

    protected $table = 'plexus_waits';

    protected $guarded = [];

    /** The run's snapshot holds what its nodes read and wrote, unredacted: no array or JSON of a wait carries it. */
    protected $hidden = ['context'];

    public function run(): BelongsTo
    {
        return $this->belongsTo(Run::class);
    }

    public function flow(): BelongsTo
    {
        return $this->belongsTo(Flow::class);
    }

    /** The id of the run a wait of kind `run` waits for; null for any other kind. */
    public function awaited(): ?int
    {
        return $this->kind === WaitKind::RUN && $this->shown !== null ? (int) $this->shown : null;
    }

    /**
     * The open wait of the run that called $called and waits for it; null where none does. A run that nothing called
     * costs no statement.
     *
     * @internal
     */
    public static function waitingFor(Run $called): ?self
    {
        if ($called->triggered_by !== StartedBy::SUBFLOW || $called->origin_run_id === null) {
            return null;
        }
        $wait = self::query()->useWritePdo()->where('run_id', $called->origin_run_id)->where('kind', WaitKind::RUN)->whereNull('answer')
            ->first(['id', 'run_id', 'flow_id', 'kind', 'shown']);

        return $wait?->awaited() === $called->getKey() ? $wait : null;
    }

    /**
     * The question of the wait's node as its run's version holds it: null for a wait that is not a person's, for a node
     * that version does not hold and for one with no question.
     */
    public function question(): ?string
    {
        return $this->asked($this->run?->version?->graph);
    }

    /**
     * The node of this id in a graph as stored, or null; what is stored is not trusted, so anything odd is no node.
     *
     * @internal
     */
    public static function node(mixed $graph, string $id): ?array
    {
        foreach (is_array($graph) && is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && ($node['id'] ?? null) === $id) {
                return $node;
            }
        }

        return null;
    }

    /**
     * question() as read from a graph the caller has already loaded.
     *
     * @internal a host reads question().
     */
    public function asked(mixed $graph): ?string
    {
        $node = $this->kind === WaitKind::PERSON ? self::node($graph, $this->node_id) : null;
        $question = is_array($node['config'] ?? null) ? ($node['config']['question'] ?? null) : null;

        return is_string($question) && trim($question) !== '' ? $question : null;
    }

    /** What a run says that reached a wait on a thread: a conversation's turn has nobody to wait for. */
    public const ON_A_THREAD = 'A run on a thread cannot wait.';

    /** What a run says that reached a wait where the queue would play its going on inside a request, or never. */
    public const NO_QUEUE = 'A run cannot wait where no queue can take it on later.';

    public const NOT_MIGRATED = 'A run cannot wait until the migrations are run.';

    public const NOT_A_PERSONS = 'Only a wait for a person can be answered.';

    public const NAMELESS = 'An answer or a stop needs the name of who gives it.';

    public const NO_NOTE = 'A no needs a note that says what should change.';

    public const NOT_WAITING = 'Only a run that waits can be stopped.';

    /**
     * Why an answer cannot be given with this note, or null: a no needs a note that is not blank, and a note is kept
     * whole or refused.
     */
    public static function whyNotAnswered(bool $yes, ?string $note): ?string
    {
        if (! $yes && trim((string) $note) === '') {
            return self::NO_NOTE;
        }

        return self::whyNotKept($note);
    }

    /**
     * Why a note cannot be kept, or null: it is trimmed, and refused past Lengths::NOTE characters; null is no note.
     */
    public static function whyNotKept(?string $note): ?string
    {
        return mb_strlen(trim((string) $note)) > Lengths::NOTE ? Overruling::NOTE_TOO_LONG : null;
    }

    /** What a run stopped while it waited says, and the step it left open at its wait: who stopped it. */
    public static function stoppedBy(string $name): string
    {
        return "The run was stopped by {$name}.";
    }

    /** The key in the container of what migrated() answers for the request or the queued job. */
    public const MIGRATED = 'plexus.waits-migrated';

    /**
     * Whether the waits' migration has run: the table plexus_waits is there. The answer, yes or no, is held for the
     * request or the queued job that asked (bound scoped under Wait::MIGRATED), so a chat turn asks once however many
     * of its reads need it; the next request asks again.
     */
    public static function migrated(): bool
    {
        return app(self::MIGRATED);
    }

    /**
     * What migrated() holds for a request: asked of the schema, and remembered by RememberedTables under
     * `plexus:waits-table`, so the chat path asks the schema only until it has seen the table once. A check that throws
     * is reported and answers no. Read migrated(), not this.
     *
     * @internal the service provider binds what migrated() reads to it; a host reads migrated().
     */
    public static function tableThere(): bool
    {
        return RememberedTables::there('plexus:waits-table', function () {
            try {
                return PlexusConfig::schema()->hasTable((new self)->getTable());
            } catch (Throwable $e) {
                report($e);

                return false;
            }
        });
    }

    protected function casts(): array
    {
        return [
            'step' => 'integer',
            'round' => 'integer',
            'context' => 'array',
            'due_at' => 'datetime',
            'answered_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'resumed_at' => 'datetime',
        ];
    }
}
