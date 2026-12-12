<?php

namespace NeuroMomentum\Plexus;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Fences\Admission;
use NeuroMomentum\Plexus\Fences\Breaker;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Redaction\CallbackRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Runs\StartedBy;

/** The package's one entry point; the facade is this class. */
class Plexus
{
    /** How many characters of what was asked a refused turn's entry keeps. */
    public const REFUSED_ASKED_CHARACTERS = 4000;

    public function __construct(
        private readonly Registry $registry,
        private readonly Portable $portable,
        private readonly Interpreter $interpreter,
    ) {}

    public function node(NodeType $type, ?string $version = null): void
    {
        $this->registry->node($type, $version);
    }

    public function tool(string $name, Closure|string $tool, ?string $version = null): void
    {
        $this->registry->tool($name, $tool, $version);
    }

    public function guard(string $name, Closure $guard, array $requires = [], ?string $version = null, ?Closure $validator = null): void
    {
        $this->registry->guard($name, $guard, $requires, $version, $validator);
    }

    /**
     * Register an assertion an evaluation makes about a run's output. The closure is called with
     * (output, case, options, turns, earlier) and returns null (it holds), a string (a plain miss) or a
     * `NeuroMomentum\Plexus\Evaluation\Fatal` (fails the evaluation outright). One that declares four parameters is still called.
     * Every check of a case is asked until one answers Fatal, so a check must not assume the ones before it passed,
     * and it must not throw.
     */
    public function check(string $name, Closure $check, array $requires = [], ?Closure $validator = null): void
    {
        $this->registry->check($name, $check, $requires, $validator);
    }

    public function source(string $name, Closure $documents): void
    {
        $this->registry->source($name, $documents);
    }

    /**
     * Say who is acting when someone changes a flow in the dashboard (the name saved versions are credited to). The
     * closure is called with the request and answers a non-empty string, or null for nobody; any other answer is
     * nobody, and the request's user is not asked after it. Without one, the user's email, then its name, then its key.
     * A resolver that throws is not caught: the exception is let out as it is, to whoever handles the request.
     */
    public function actor(Closure $resolver): void
    {
        $this->registry->actor($resolver);
    }

    /**
     * Add a check of a flow's settings of the host's own. It is called with (settings, flow): the whole of the settings
     * about to be stored (null as []), and the flow being saved, whose slug is always set and whose
     * getOriginal('settings') holds the settings before. Read the settings from the first argument, not from
     * $flow->settings: at an import's validation the flow is one of the file's slug that is not stored, and holds none.
     * It answers a list of sentences, empty when it has nothing against them; any other answer is an
     * \UnexpectedValueException that says what it was. Every check is asked, in the order added, whenever a flow's settings change and the package's own
     * rules found nothing wrong: a flow made with settings that are neither null nor empty, or one whose settings differ
     * from those stored. That is every save, plexus:settings, the dashboard's writes, an import that makes a flow and a
     * host's own update() among them; an import that makes a flow asks in its validation and again at the flow's save.
     * Any sentence refuses the save with HostRefusedSettings and nothing is stored. A check that throws is not caught. A
     * check that refuses every save locks the flow's settings, its times included.
     *
     * @param  Closure(array, Flow): list<string>  $check
     */
    public function settingsCheck(Closure $check): void
    {
        $this->registry->addSettingsCheck($check);
    }

    /**
     * Say when this host cannot evaluate a flow's version from the dashboard, such as when no queue worker is running:
     * the closure is called with no argument and answers the reason as a non-empty string, or anything else when it
     * can. The dashboard then shows the reason and starts nothing. A closure that throws is not caught.
     */
    public function unableToEvaluate(Closure $why): void
    {
        $this->registry->unableToEvaluate($why);
    }

    /**
     * Say when this host cannot queue a run from the dashboard's "Run now", such as when no queue worker is running:
     * the closure is called with no argument and answers the reason as a non-empty string, or anything else when it
     * can. The dashboard then says the reason in place of the button, and its route starts nothing. Asked by "Run now"
     * alone: Plexus::queue(), the console, the schedules and the webhooks never ask it. A closure that throws is not
     * caught by the route; the read of a flow's page reports it.
     */
    public function unableToQueue(Closure $why): void
    {
        $this->registry->unableToQueue($why);
    }

    /**
     * Register what masks a run step's stored input and error while config('plexus.redact_steps') is on: a Redactor, or
     * a callable called with a text that answers it masked. It is bound in the container in place of the default
     * PatternRedactor (e-mail addresses and phone numbers), and the last registered is the one used. It is handed every
     * string of what a node was given, at any depth, and the step's error; one that throws fails no run: the step then
     * keeps no input, its error is masked by the PatternRedactor, and the exception is reported.
     */
    public function redactUsing(Redactor|callable $redactor): void
    {
        app()->instance(Redactor::class, $redactor instanceof Redactor ? $redactor : new CallbackRedactor($redactor(...)));
    }

    public function history(string $name, Closure $builder, ?string $version = null): void
    {
        $this->registry->history($name, $builder, $version);
    }

    public function version(string $component, string $version): void
    {
        $this->registry->version($component, $version);
    }

    public function import(array $file): Version
    {
        return $this->importWith($file)[0];
    }

    /**
     * Like import(), with the line saying why a carried evaluation did not count (null when none was carried or it
     * counted), and a note for each setting that reads a node the file's graph does not hold (none when it has none).
     *
     * @return array{0: Version, 1: ?string, 2: list<string>}
     */
    public function importReport(array $file): array
    {
        [$version, $line, $notes] = $this->importWith($file);

        return [$version, $line, $notes];
    }

    /**
     * Like importReport(), with the choice of whether a carried evaluation is taken, and an author for a version it
     * makes; a fourth item says whether this call made the flow. The dashboard's import asks it, and import() and
     * importReport() go through it, so an application that binds its own subclass and overrides it is asked by the
     * browser, by `plexus:import` and by both methods. What it answers and throws is {@see Portable::importWith()}'s.
     *
     * @return array{0: Version, 1: ?string, 2: list<string>, 3: bool}
     *
     * @throws InvalidGraph with every problem of the file; nothing is stored then
     * @throws InvalidCases when $carry is true, the file carries an evaluation, and the cases the flow holds here no longer validate
     * @throws UniqueConstraintViolationException when another import made the same flow or version at the same moment; nothing is stored
     */
    public function importWith(array $file, bool $carry = true, ?string $author = null): array
    {
        return $this->portable->importWith($file, $carry, $author);
    }

    public function export(Version $version): array
    {
        return $this->portable->export($version);
    }

    /** @throws UnknownFlow */
    public function flow(string $slug): Flow
    {
        return Flow::bySlug($slug) ?? throw UnknownFlow::named($slug);
    }

    /**
     * Stores a flow's case set, normalised, with its hash. Cases belong to the flow, not to a version.
     *
     * @throws UnknownFlow|InvalidCases
     */
    public function cases(string $flow, array $set): void
    {
        $flow = $this->flow($flow);
        // The model reads a changed set itself, but a set equal to the one stored leaves `cases` clean and is not read
        // there: read here, a set the rules refuse is refused even then, as it always was.
        $cases = CaseSet::fromArray($set, $this->registry);

        $flow->update(['cases' => $cases->toArray(), 'cases_hash' => $cases->hash()]);
    }

    /** With a key, the flow's thread of that key (made when new); without one, a new thread every time. */
    public function thread(string $flow, ?string $key = null): Thread
    {
        $flow = $this->flow($flow);

        if ($key === null) {
            return Thread::create(['flow_id' => $flow->getKey()]);
        }

        return Thread::firstOrCreate(['flow_id' => $flow->getKey(), 'thread_key' => $key]);
    }

    /**
     * $caller is whoever the host counts by (an address, a user id); $tag names the sort of run a limit may single out.
     * A run a fence refuses is returned unsaved with status refused, and nothing has been called; on a thread it leaves
     * one entry of kind `refused` (what was asked, the flow's words, and the reason, period, caller and tag).
     *
     * @throws UnknownFlow|NoActiveVersion|NotOfThisFlow before a run starts; a run that fails is returned, never thrown
     */
    public function run(string $flow, array $input, ?Thread $thread = null, ?Version $version = null, ?string $caller = null, ?string $tag = null): Run
    {
        $flow = $this->flow($flow);
        $version ??= $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);

        $this->owned($flow, ['version' => $version, 'thread' => $thread]);

        // After the ownership checks: a call that is wrong is an exception, a call that is refused is a refused run.
        // Resolved here, not injected, so a Fences bound later (or in a test) is the one used.
        // The time limit is for a run a thread triggers: someone is waiting on it.
        $limit = $thread === null ? null : $flow->setting('time_limit');
        $deadline = fn () => $limit === null ? null : microtime(true) + $limit;
        $trigger = $thread === null ? StartedBy::MANUAL : StartedBy::CHAT;
        $attributes = ['caller' => $caller, 'tag' => $tag];
        $budgeted = $flow->setting('budget') !== null;

        // A flow with a limit has its row stored under its lock and played after the lock is let go. Its deadline is
        // reckoned before the lock is asked, as a flow with none reckons it before its row, so the wait for the lock
        // counts against the time limit. A flow with none takes no lock and plays as it always did, in one call.
        $fences = app(Fences::class);
        $limited = $fences->locks($flow);
        $due = $limited ? $deadline() : null;
        $admitted = $fences->admit(
            $flow, $version, $thread, $caller, $tag,
            $limited
                ? fn () => $this->interpreter->begin($version, $input, $thread, $trigger, $attributes)
                : fn () => $this->interpreter->run($version, $input, $thread, $trigger, $deadline(), $attributes, $budgeted),
        );
        if ($admitted instanceof Refusal) {
            $refused = Run::refusedUnsaved(Run::refusedColumns($flow, $version, $thread, $trigger, $caller, $tag, $input, $admitted));

            // On a thread the refused turn is kept as an entry, so the conversation reads whole. The refusal is the
            // answer all the same: an entry that cannot be written is reported, never thrown.
            if ($thread !== null) {
                try {
                    $asked = is_scalar($input['text'] ?? null) ? (string) $input['text'] : null;
                    $data = ['reason' => $admitted->reason, 'period' => $admitted->period, 'caller' => $caller, 'tag' => $tag];

                    // A flood of refused turns must not store many long texts: what was asked is kept up to a length,
                    // and a longer one is cut, with the length it had noted. Characters, not bytes.
                    if ($asked !== null && mb_strlen($asked) > self::REFUSED_ASKED_CHARACTERS) {
                        $data['asked_cut'] = mb_strlen($asked);
                        $asked = mb_substr($asked, 0, self::REFUSED_ASKED_CHARACTERS);
                    }

                    $this->write($thread, 'refused', $asked, $admitted->text, $data);
                } catch (\Throwable $error) {
                    report($error);
                }
            }

            return $refused;
        }

        $run = $limited ? $this->interpreter->proceed($admitted, $version, $input, $thread, $due, $budgeted) : $admitted;

        // A refused run never ran and is not reported: only what the interpreter finished is.
        app(Breaker::class)->report($flow, $run);

        return $run;
    }

    /**
     * Adds an entry of the host's own to a stored thread, written at once: what was asked and answered (either may be
     * null) and its data, an object (an empty one is stored as null). The kind is 1 to 32 of a-z, 0-9, `_` and `-`,
     * and not `refused` or `run`, which are the package's. An entry is never sent to a model by the package; a
     * history builder may read it (the thread's entries()).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws \InvalidArgumentException with a sentence on a fault, and nothing is stored
     */
    public function entry(Thread $thread, string $kind, ?string $asked = null, ?string $answered = null, array $data = []): ThreadEntry
    {
        if (! $thread->exists) {
            throw new \InvalidArgumentException('The thread is not stored: an entry is added to a stored thread.');
        }
        if (preg_match('/\A[a-z0-9_-]{1,32}\z/', $kind) !== 1) {
            throw new \InvalidArgumentException('An entry\'s kind is 1 to 32 of a-z, 0-9, "_" and "-".');
        }
        if (in_array($kind, ['refused', 'run'], true)) {
            throw new \InvalidArgumentException("The kind \"{$kind}\" is the package's own: give the entry another.");
        }
        if ($data !== [] && array_is_list($data)) {
            throw new \InvalidArgumentException('An entry\'s data is an object with keys, not a list.');
        }
        if (json_encode($data) === false) {
            throw new \InvalidArgumentException('An entry\'s data cannot be written as JSON: '.json_last_error_msg().'.');
        }

        return $this->write($thread, $kind, $asked, $answered, $data);
    }

    /**
     * Writes an entry after the thread's newest run (null before its first), its data null when empty. It is written
     * in a transaction of its own, a savepoint inside the host's: a statement that fails is undone alone, so a host's
     * transaction stays usable where a failed statement would end it (PostgreSQL).
     */
    private function write(Thread $thread, string $kind, ?string $asked, ?string $answered, array $data): ThreadEntry
    {
        return (new ThreadEntry)->getConnection()->transaction(function () use ($thread, $kind, $asked, $answered, $data) {
            $newest = Run::query()->where('thread_id', $thread->getKey())->max('id');

            return ThreadEntry::create([
                'thread_id' => $thread->getKey(),
                'kind' => $kind,
                'asked' => $asked,
                'answered' => $answered,
                'data' => $data === [] ? null : $data,
                'after_run_id' => $newest === null ? null : (int) $newest,
            ]);
        });
    }

    /**
     * Whether a run of this flow, thread, caller and tag would be admitted now, and if not why, with what each limit
     * of the flow has used and left (see Admission). The verdict is the bound Fences::check()'s, so it is the reason
     * run() would give. It is a reading: it stores nothing, takes no lock, touches no thread and tells the breaker
     * nothing, so it holds no slot, and a run stored a moment later can make the answer differ by one. A run asked
     * for after it is asked again, under the flow's lock when it has a limit, and that answer is the one that holds.
     * It takes run()'s thread, caller, tag and version, in this order, and no input; named arguments are safer.
     *
     * @throws UnknownFlow|NoActiveVersion|NotOfThisFlow
     */
    public function admission(string $flow, ?Thread $thread = null, ?string $caller = null, ?string $tag = null, ?Version $version = null): Admission
    {
        $flow = $this->flow($flow);
        $version ??= $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);
        $this->owned($flow, ['version' => $version, 'thread' => $thread]);

        $fences = app(Fences::class);
        $refusal = $fences->check($flow, $version, $thread, $caller, $tag);

        return new Admission($refusal === null, $refusal?->reason, $refusal?->period, $refusal?->text ?? '', $fences->limits($flow, $thread, $caller, $tag));
    }

    /**
     * Running another flow's version or thread under this flow's name would hide which flow ran.
     * Compared as numbers: a driver may return a foreign key as a string.
     *
     * @param  array<string, Version|Thread|null>  $given  by kind
     */
    private function owned(Flow $flow, array $given): void
    {
        foreach ($given as $kind => $one) {
            if ($one !== null && (int) $one->flow_id !== (int) $flow->getKey()) {
                $owner = Flow::find($one->flow_id)?->slug ?? "#{$one->flow_id}";
                throw NotOfThisFlow::given($kind, $owner, $flow->slug);
            }
        }
    }

    /**
     * Asks for a run of the flow's active version to be played on the application's queue, and returns its row at
     * once: status `queued`, and `triggered_by` manual, on no thread. $caller and $tag are as run()'s are. With a
     * $key (1 to 191 characters) the same key asked again for the same flow is the same run, answered as it stands
     * with nothing queued; `wasRecentlyCreated` is true for a run this call made and false for one answered.
     * Like run(), a run a fence refuses is returned unsaved with status refused, and nothing is queued. With a queue
     * that plays at once (the sync driver) the run returned has ended.
     *
     * A run asked for inside the host's own transaction may be come for before it is committed, on a queue that is
     * not the database's own; inside such a transaction on MariaDB a key another asking has just stored may not be
     * readable yet, in which case the database's exception is let out and nothing is queued. On a queue connection
     * the host set to hand jobs over after the commit (`after_commit`), the one `plexus.queue.connection` names or,
     * with none named, the default, a call made inside the host's transaction hands its job over when that
     * transaction commits: a failure to hand it over then surfaces at the commit, not here, and the run is closed
     * then as not handed over, its event raised. Where that connection does not itself wait, a failover connection
     * whose member waits, or a queue route to a connection that waits, is the queue's own waiting, as it was: a failure
     * at the commit leaves the run to expire.
     * A rollback leaves neither the row nor a job when Plexus is on the connection of that transaction
     * (`plexus.connection` null or the same), and on a connection of its own the row stays and expires.
     *
     * @throws UnknownFlow|NoActiveVersion before anything is stored; \InvalidArgumentException for a key out of
     *                                     bounds; and whatever the queue throws when the job cannot be handed over,
     *                                     after the run was closed as failed
     */
    public function queue(string $flow, array $input, ?string $caller = null, ?string $tag = null, ?string $key = null): Run
    {
        return app(QueuedRuns::class)->ask($this->flow($flow), $input, StartedBy::MANUAL, $caller, $tag, $key);
    }

    /**
     * The waits still open, of the flow named or of all, each with its run, in the order they were stored: what a
     * host lists for someone to answer. A wait closed by an answer, a stop, the limit or the time is not among them.
     * Each has a `kind`: `person` (until its `due_at`) or `time` (the time it waits for); only a person's wait can be
     * answered, and a run waiting for a time can be stopped. On a database the waits' migration has not reached, none.
     *
     * @return Collection<int, Wait>
     *
     * @throws UnknownFlow
     */
    public function waiting(?string $flow = null): Collection
    {
        return app(WaitingRuns::class)->waiting($flow === null ? null : $this->flow($flow));
    }

    /**
     * Answers a wait for a person, yes or no, as $by (a name, trimmed; blanks alone are refused), with a note of at
     * most 2000 characters once trimmed, which a no must have. The first answer wins: it is stored, and the job that
     * takes the run on goes to the application's queue (the one `plexus.queue.connection` names) once the transaction
     * the call is made in has committed, so the run never goes on inside this call; the run is returned as it stands,
     * still `waiting`. The same answer given again returns the run and queues nothing; another answer, or one given
     * after a stop, the limit or the time closed the wait, throws WaitAnswered, which says what closed it, who and
     * when. The limit is applied by `plexus:schedule`: until a tick closes the wait, an answer is still taken. Where no
     * queue plays jobs later (the sync driver) the answer is stored and nothing is queued; a job that cannot be handed
     * to the queue is reported, and the answer kept.
     *
     * @throws \InvalidArgumentException for a wait that is not a person's, no name, a note too long, or a no
     *                                   without a note, before anything is stored; WaitAnswered when another answer
     *                                   came first; ModelNotFoundException for an id that names no wait
     */
    public function answer(Wait|int $wait, bool $yes, string $by, ?string $note = null): Run
    {
        // On a database the waits' migration has not reached no wait is there: not found, as for an id that names none.
        $wait = $wait instanceof Wait ? $wait : (Wait::migrated() ? Wait::query()->useWritePdo()->findOrFail($wait) : throw (new ModelNotFoundException)->setModel(Wait::class, [$wait]));

        return app(WaitingRuns::class)->answer($wait, $yes, $by, $note);
    }

    /**
     * Stops a run that waits, as $by (a name, trimmed; blanks alone are refused), with a note of at most 2000
     * characters once trimmed: the run fails with the failure `stopped` and the error "The run was stopped by
     * {name}.", its open wait is closed `stopped`, and RunEnded is raised once the transaction the call is made in has
     * committed. A run whose wait was answered, or closed by its limit or its time, and not yet taken on by a job (no
     * queue has played the job yet, or none plays it) is stopped too: its wait keeps that answer, and the note is not
     * kept. A stop and an answer given at one moment take effect once: the one that comes second to the open wait
     * throws WaitAnswered; and of a stop and the job that takes the run on, the second finds the run no longer waiting:
     * a job after the stop takes nothing, and a stop after the job is refused. Nothing is queued. The run is returned
     * as it was ended.
     *
     * @throws \InvalidArgumentException for a run that does not wait, no name, or a note too long, before anything
     *                                   is stored; WaitAnswered when its wait was stopped or taken on by a job
     *                                   first, or answered between the stop's read and its write;
     *                                   ModelNotFoundException for an id that names no run
     */
    public function stop(Run|int $run, string $by, ?string $note = null): Run
    {
        $run = $run instanceof Run ? $run : Run::query()->useWritePdo()->findOrFail($run);

        return app(WaitingRuns::class)->stop($run, $by, $note);
    }
}
