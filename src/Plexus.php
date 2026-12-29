<?php

namespace NeuroMomentum\Plexus;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use NeuroMomentum\Plexus\Engine\Ending;
use NeuroMomentum\Plexus\Engine\Interpreter;
use NeuroMomentum\Plexus\Engine\Playing;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\InputDoesNotFit;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\NoActiveVersion;
use NeuroMomentum\Plexus\Exceptions\NotOfThisFlow;
use NeuroMomentum\Plexus\Exceptions\UnknownFlow;
use NeuroMomentum\Plexus\Fences\Admission;
use NeuroMomentum\Plexus\Fences\Chain;
use NeuroMomentum\Plexus\Fences\Fences;
use NeuroMomentum\Plexus\Fences\Refusal;
use NeuroMomentum\Plexus\Graph\InputFields;
use NeuroMomentum\Plexus\Graph\InvalidGraph;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Models\Listener;
use NeuroMomentum\Plexus\Models\Run;
use NeuroMomentum\Plexus\Models\Thread;
use NeuroMomentum\Plexus\Models\ThreadEntry;
use NeuroMomentum\Plexus\Models\Version;
use NeuroMomentum\Plexus\Models\Wait;
use NeuroMomentum\Plexus\Nodes\NodeType;
use NeuroMomentum\Plexus\Queued\HaltedRuns;
use NeuroMomentum\Plexus\Queued\QueuedRuns;
use NeuroMomentum\Plexus\Queued\WaitingRuns;
use NeuroMomentum\Plexus\Redaction\CallbackRedactor;
use NeuroMomentum\Plexus\Redaction\Redactor;
use NeuroMomentum\Plexus\Runs\CannotGoOn;
use NeuroMomentum\Plexus\Runs\Origin;
use NeuroMomentum\Plexus\Runs\RunFailure;
use NeuroMomentum\Plexus\Runs\StartedBy;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Triggers\Firings;
use NeuroMomentum\Plexus\Triggers\Listening;

/** The package's one entry point; the facade is this class. */
class Plexus
{
    use ImportsReport;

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

    public function guard(string $name, Closure $guard, array $requires = [], ?string $version = null, ?Closure $validator = null, array $fields = []): void
    {
        $this->registry->guard($name, $guard, $requires, $version, $validator, $fields);
    }

    /**
     * Register an assertion about a run's output; the closure gets (output, case, options, turns, earlier) and returns
     * null (it holds), a string (a miss) or a `NeuroMomentum\Plexus\Evaluation\Fatal` (fails the evaluation outright).
     * Every check is asked until one answers Fatal, so do not assume earlier ones passed; a check must not throw.
     */
    public function check(string $name, Closure $check, array $requires = [], ?Closure $validator = null, array $fields = []): void
    {
        $this->registry->check($name, $check, $requires, $validator, $fields);
    }

    public function source(string $name, Closure $documents): void
    {
        $this->registry->source($name, $documents);
    }

    /**
     * Name an Eloquent model a flow may start at: $fields are all of it that may go into a run, each read as the
     * application reads it. Call it in a service provider; the same name again replaces the first.
     *
     * @param  class-string  $class  this class alone, not those that extend it
     * @param  array<int|string, string>  $fields  each a name, or a name => its type ("integer", "string[]")
     * @param  ?string  $version  enters the hash of every version that listens to it, after the class and the names
     *
     * @throws \InvalidArgumentException when the name, a field or a type does not fit, or no field is given
     */
    public function record(string $name, string $class, array $fields, ?string $version = null): void
    {
        $this->registry->record($name, $class, $fields, $version);
        app(Listening::class)->record($class);
    }

    /**
     * Name a Laravel event a flow may start at: $fields gets the event and answers, as an array, all of it that may go
     * into a run. A closure that throws is reported and starts nothing; the event goes on to its other listeners.
     *
     * @param  class-string  $class
     * @param  Closure(object): array<string, mixed>  $fields
     * @param  ?string  $version  enters the hash of every version that listens to it
     * @param  null|Closure(object): (string|int|null)  $subject  a trigger may make one run of events with one subject
     * @param  array<int|string, string>  $holds  the fields $fields answers, named for the dashboard as a record's are;
     *                                            what the closure answers is not checked against it
     *
     * @throws \InvalidArgumentException when the name, or a field or a type of $holds, does not fit
     */
    public function event(string $name, string $class, Closure $fields, ?string $version = null, ?Closure $subject = null, array $holds = []): void
    {
        $this->registry->event($name, $class, $fields, $version, $subject, $holds);
        app(Listening::class)->event($class);
    }

    /** Names a mailbox whose mails the application hands over with received(). Call it in a service provider. */
    public function mailbox(string $name): void
    {
        $this->registry->mailbox($name);
    }

    /**
     * Hands over a mail: asks for a run of each flow whose trigger lets it through, or finds the one under $key, the
     * mail's id. A fault of one flow is reported and left out; a failed look-up of the flows throws. Inside
     * withoutTriggers() and during an evaluation it starts nothing and answers [].
     *
     * @return list<Run>
     *
     * @throws \InvalidArgumentException when the mailbox is not registered or $key is empty
     */
    public function received(string $mailbox, #[\SensitiveParameter] string $from, #[\SensitiveParameter] string $to, #[\SensitiveParameter] string $subject, #[\SensitiveParameter] string $text, #[\SensitiveParameter] string $key): array
    {
        if (! $this->registry->hasMailbox($mailbox)) {
            throw new \InvalidArgumentException("No mailbox {$mailbox} is registered.");
        }
        if ($key === '') {
            throw new \InvalidArgumentException('A mail needs a key.');
        }
        if (app(Firings::class)->silenced() || $this->evaluating()) {
            return [];
        }
        $fields = [
            'from' => mb_scrub($from, 'UTF-8'),
            'to' => mb_scrub($to, 'UTF-8'),
            'subject' => mb_scrub($subject, 'UTF-8'),
            'text' => mb_scrub($text, 'UTF-8'),
        ];

        return app(Firings::class)->ofMail($mailbox, $fields, $key);
    }

    /**
     * Runs $work, an import or a seeder that touches many rows: no firing of a record, an event or a run's end raised
     * inside it is heard, and no mail handed over there starts anything. Answers what $work answers.
     */
    public function withoutTriggers(Closure $work): mixed
    {
        return app(Firings::class)->without($work);
    }

    /**
     * Say who acts when someone changes a flow in the dashboard (the name versions are credited to). The closure gets
     * the request and answers a non-empty string; anything else is nobody. With no closure registered it is the user's
     * email, name or key. A closure that throws is not caught; the exception goes to whoever handles the request.
     */
    public function actor(Closure $resolver): void
    {
        $this->registry->actor($resolver);
    }

    /**
     * Add a check of a flow's settings: called with (settings, flow), the whole settings about to be stored and the
     * flow. Read settings from the first argument: at an import's validation the flow is unsaved and holds none. Answer
     * a list of sentences, empty when fine; any sentence refuses the save (HostRefusedSettings). Every check is asked,
     * in the order added, when the settings change and the package's own rules passed. A check that throws is not
     * caught.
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
     * Say when this host cannot queue a run from the dashboard's "Run now" or "Go on": the closure takes no argument
     * and answers the reason as a non-empty string, or anything else when it can. Only "Run now" and "Go on" ask it, not
     * queue(), goOn(), the console, schedules or webhooks. A closure that throws is not caught by the route.
     */
    public function unableToQueue(Closure $why): void
    {
        $this->registry->unableToQueue($why);
    }

    /**
     * Register what masks a run step's stored input and error while plexus.redact_steps is on: a Redactor, or a
     * callable that answers a text masked; the last registered replaces the default PatternRedactor. If it throws, the
     * step keeps no input, its error is masked by the PatternRedactor, and the exception is reported.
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
     * Like importReport(), choosing whether a carried evaluation is taken and the author of a version it makes; a
     * fourth item says whether this call made the flow. import() and importReport() go through it, so a subclass
     * overriding it is asked by every import path. What it answers and throws is {@see Portable::importWith()}'s.
     *
     * @return array{0: Version, 1: ?string, 2: list<string>, 3: bool}
     *
     * @throws InvalidGraph with every problem of the file; nothing is stored then
     * @throws InvalidCases when $carry is true, the file has an evaluation and the flow's cases do not validate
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
        // there: read here, a set the rules refuse is refused even then.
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
     * A refused run is returned unsaved, `refused`, and nothing has been called. On a thread, a refusal by a fence
     * or by the chain's bound leaves an entry `refused`; one made while evaluating() is true leaves none.
     *
     * @throws UnknownFlow|NoActiveVersion|NotOfThisFlow|InputDoesNotFit before a run starts; a run that fails is
     *                                                                   returned, never thrown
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
        $origin = $this->origin();
        $starter = $origin?->columns() ?? [];
        $attributes = ['caller' => $caller, 'tag' => $tag] + $starter;
        $budgeted = $flow->setting('budget') !== null;

        if ($this->evaluating()) {
            return $this->refusedWhileEvaluating($flow, $version, $thread, $trigger, $caller, $tag, $input, $starter);
        }

        InputFields::check($version, $input);

        // A flow with a limit has its row stored under its lock and played after the lock is let go. Its deadline is
        // reckoned before the lock is asked, as a flow with none reckons it before its row, so the wait for the lock
        // counts against the time limit. A flow with none takes no lock and plays in one call.
        $fences = app(Fences::class);
        $limited = $fences->locks($flow);
        $due = $limited ? $deadline() : null;
        $admitted = Chain::refusal($origin) ?? $fences->admit(
            $flow, $version, $thread, $caller, $tag,
            $limited
                ? fn () => $this->interpreter->begin($version, $input, $thread, $trigger, $attributes)
                : fn () => $this->interpreter->run($version, $input, $thread, $trigger, $deadline(), $attributes, $budgeted),
        );
        if ($admitted instanceof Refusal) {
            $refused = Run::refusedUnsaved(Run::refusedColumns($flow, $version, $thread, $trigger, $caller, $tag, $input, $admitted) + $starter);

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

        app(Ending::class)->played($flow, $run);

        return $run;
    }

    /**
     * Adds an entry of the host's own to a stored thread, written at once: what was asked and answered (either may be
     * null) and its data, an object (empty is stored as null). The kind is 1 to 32 of a-z, 0-9, `_` and `-`, not
     * `refused` or `run`. The package never sends an entry to a model; a history builder may read it (the thread's
     * entries()).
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
        if (! Json::isObject($data)) {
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
     * Whether a run of this flow, thread, caller and tag would be admitted now, else why, with each limit's use (see
     * Admission); Fences::check()'s verdict. A reading only: no lock, no thread touched, so a run stored a moment later
     * can change it. Takes run()'s thread, caller, tag and version in that order, no input; named arguments are safer.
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
     * Queues a run of the flow's active version, on no thread, and returns its row, `queued`; a refused run is
     * returned unsaved, `refused`, with nothing queued. The same $key (1 to 191 characters) for the same flow is one
     * run, answered as it stands; `wasRecentlyCreated` tells a new one. Call it outside a transaction of your own: in
     * one, an `after_commit` connection hands the job over at the commit (a failure then closes the run as not handed
     * over), and on another the job may come before the row is committed, which leaves the run to expire.
     *
     * @throws UnknownFlow|NoActiveVersion|InputDoesNotFit before anything is stored; \InvalidArgumentException for a
     *                                                     key out of bounds; and whatever the queue throws when the job
     *                                                     cannot be handed over, after the run was closed as failed
     */
    public function queue(string $flow, array $input, ?string $caller = null, ?string $tag = null, ?string $key = null): Run
    {
        $flow = $this->flow($flow);

        if ($this->evaluating()) {
            QueuedRuns::assertKey($key);
            $version = $flow->activeVersion ?? throw NoActiveVersion::of($flow->slug);

            return $this->refusedWhileEvaluating($flow, $version, null, StartedBy::MANUAL, $caller, $tag, $input, $this->origin()?->columns() ?? []);
        }

        return app(QueuedRuns::class)->ask($flow, $input, StartedBy::MANUAL, $caller, $tag, $key, origin: $this->origin());
    }

    /**
     * Whether an evaluation is playing a run, or a check is being called, in this process. A tool or a check that must
     * leave a side effect out asks it.
     */
    public function evaluating(): bool
    {
        return app(Playing::class)->evaluating();
    }

    /**
     * The refused run, unsaved, of a start asked for while an evaluation plays a run or a check is called. Nothing is
     * stored, queued or raised, and no fence is asked.
     *
     * @param  array<string, mixed>  $starter  the origin's columns, empty for none
     */
    private function refusedWhileEvaluating(Flow $flow, Version $version, ?Thread $thread, string $trigger, ?string $caller, ?string $tag, array $input, array $starter): Run
    {
        return Run::refusedUnsaved(Run::refusedColumns($flow, $version, $thread, $trigger, $caller, $tag, $input, self::duringEvaluation()) + $starter);
    }

    /** Why a start or a going on asked for while an evaluation plays a run or a check is called is refused. */
    private static function duringEvaluation(): Refusal
    {
        return new Refusal(RunFailure::EVALUATING, 'An evaluation starts no run: this call was made while an evaluation played a run or a check was called.');
    }

    /** The run being played, which starts the one asked for; null for none, or where Listener::migrated() says no. */
    private function origin(): ?Origin
    {
        $origin = app(Playing::class)->origin();

        // The schema is asked only once there is an origin: a start that no run made asks nothing of it.
        return $origin !== null && Listener::migrated() ? $origin : null;
    }

    /**
     * The waits still open, of the flow named or of all, each with its run, in the order stored. `kind` is `person`
     * (until its `due_at`), `time` or `run` (until a run it called has ended); only a person's wait can be answered,
     * and a run that waits for any of them can be stopped. None on a database the waits' migration has not reached.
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
     * Answers a person's wait, yes or no, as $by, with a note, which a no must have. The first answer wins: the same
     * one again queues nothing, another throws WaitAnswered. Its job goes to the queue once the caller's transaction
     * has committed; the run is returned as it stands, `waiting` until a job takes it on. See docs/guides/waiting.md.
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
     * Stops a run that waits, as $by, with a note, and the run it waits for, if that one waits too. Each fails as
     * `stopped`, and its RunEnded is raised once the caller's transaction has committed. One answered and not yet taken
     * on can be stopped too: its wait keeps the answer, not the note. See docs/guides/background-runs.md.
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

    /**
     * Sends a failed or stopped run on, as $by: the same run, with its version, from the state it kept. It is returned
     * as it stands. One the fences refuse comes back as a refused run that is not stored, and the stored one is as it
     * was. See docs/guides/background-runs.md.
     *
     * @throws CannotGoOn with its reason; \InvalidArgumentException for no name, before anything is stored;
     *                    ModelNotFoundException for an id that names no run; and whatever the queue throws when the
     *                    job cannot be handed over, after the run was closed as failed
     */
    public function goOn(Run|int $run, string $by): Run
    {
        $run = $run instanceof Run ? $run : Run::query()->useWritePdo()->findOrFail($run);
        $name = WaitingRuns::named($by);
        $gone = $this->evaluating() ? self::duringEvaluation() : app(HaltedRuns::class)->goOn($run, $name);
        if (! $gone instanceof Refusal) {
            return $gone;
        }

        $stored = Run::query()->useWritePdo()->findOrFail($run->getKey());
        // Asked of no verdict where an evaluation plays.
        if ($stored->flow === null || $stored->version === null) {
            throw CannotGoOn::gone();
        }

        return Run::refusedUnsaved(Run::refusedColumns($stored->flow, $stored->version, $stored->thread, $stored->triggered_by, $stored->caller, $stored->tag, $stored->input ?? [], $gone)
            + array_intersect_key($stored->getAttributes(), array_flip(Origin::COLUMNS)));
    }
}
