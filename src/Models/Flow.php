<?php

namespace NeuroMomentum\Plexus\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use NeuroMomentum\Plexus\Evaluation\CaseSet;
use NeuroMomentum\Plexus\Exceptions\CheckThrew;
use NeuroMomentum\Plexus\Exceptions\HostRefusedSettings;
use NeuroMomentum\Plexus\Exceptions\InvalidCases;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Concerns\KeepsJson;
use NeuroMomentum\Plexus\Models\Concerns\UsesPlexusConnection;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Support\Canonical;
use NeuroMomentum\Plexus\Support\SettingsAuthor;
use NeuroMomentum\Plexus\Triggers\Listeners;
use NeuroMomentum\Plexus\Triggers\Mode;
use NeuroMomentum\Plexus\Triggers\Trigger;

/**
 * A flow. A transaction that takes both its row and the row of one of its versions takes the flow's first: of two such
 * transactions one then waits for the other, and never each for the other.
 */
class Flow extends Model
{
    use KeepsJson;
    use UsesPlexusConnection;

    /**
     * Where a kept column holds a map: each is stored as {} when empty, so that a file's {} comes back as {} and not
     * []. Lists (`limits`, `schedules`; `ready`, `include_any`, `not_match`) and free-form keys stay as given. Also
     * read by SettingsChange, CaseChange, Settings::written() and CaseSet::written().
     */
    public const JSON_MAPS = [
        'settings' => ['$', 'budget', 'breaker', 'refused', 'trigger', 'limits.*', 'schedules.*', 'schedules.*.input'],
        'cases' => ['judge.options', 'cases.*.good.*.earlier.*', 'cases.*.bad.*.earlier.*'],
    ];

    protected $table = 'plexus_flows';

    protected $guarded = [];

    protected $attributes = ['settings' => '{}'];

    /**
     * What the settings were before the save under way, and whether the flow was stored then: kept by the saving hook
     * because `exists` is already true on an insert when the saved hook reads it. wasRecentlyCreated is no test, as it
     * stays true through every later save of a flow this request made.
     *
     * @var array{existed: bool, settings: mixed}|null
     */
    private ?array $beforeSave = null;

    /**
     * The cases and their hash as stored before a save that changes them, both null for a flow being made; null when
     * the save leaves the cases alone. Kept by the saving hook for the saved hook's row.
     *
     * @var array{set: mixed, hash: ?string}|null
     */
    private ?array $casesBefore = null;

    /** The set that storeCases() is storing, for the saving hook of that save; null in every other save. */
    private ?CaseSet $casesRead = null;

    protected static function booted(): void
    {
        // One way in for cases, whoever saves them: a set is stored only as the rules read it, normalised and with its
        // hash. One they refuse throws InvalidCases and nothing is stored. A save that leaves the cases alone never
        // reads them, so a stored set that does not validate here blocks no other save.
        static::saving(function (self $flow) {
            $flow->casesBefore = null;
            if (! $flow->isDirty('cases')) {
                return;
            }
            $flow->casesBefore = $flow->exists
                ? ['set' => $flow->getOriginal('cases'), 'hash' => $flow->getOriginal('cases_hash')]
                : ['set' => null, 'hash' => null];

            if ($flow->cases === null) {
                $flow->cases_hash = null;

                return;
            }
            if (! is_array($flow->cases)) {
                throw new InvalidCases(['cases must be an object']);
            }
            // A set storeCases() was given is not read again, unless a host's own hook has changed the cases since.
            $set = $flow->casesRead?->toArray() === $flow->cases
                ? $flow->casesRead
                : CaseSet::fromArray($flow->cases, app(Registry::class));
            $flow->cases = $set->toArray();
            $flow->cases_hash = $set->hash();
        });

        // One way in for settings, the console's or a seeder's: what a run reads must already be sound, so a
        // malformed budget or a string time limit is refused here and not thrown out of every run later.
        static::saving(function (self $flow) {
            if (! $flow->isDirty('settings')) {
                return;
            }
            if ($flow->settings !== null) {
                $problems = is_array($flow->settings) && ($flow->settings === [] || ! array_is_list($flow->settings))
                    ? Settings::problems($flow->settings)
                    : ['settings must be an object'];
                if ($problems !== []) {
                    throw new InvalidSettings($problems);
                }
            }

            // Then the host's own checks, under the history's rule of a change: settings the package found sound.
            if (static::settingsChange($flow->exists, $flow->getOriginal('settings'), $flow->settings)) {
                $sentences = $flow->hostRefusals($flow->settings ?? []);
                if ($sentences !== []) {
                    throw new HostRefusedSettings($sentences);
                }
            }
        });

        static::saving(function (self $flow) {
            $flow->beforeSave = ['existed' => $flow->exists, 'settings' => $flow->getOriginal('settings')];
        });

        // One row for each change of the settings, inside the save's transaction (see save()): a row that cannot be
        // written fails the save, and the settings stay as they were.
        static::saved(function (self $flow) {
            ['existed' => $existed, 'settings' => $before] = $flow->beforeSave;
            $flow->beforeSave = null;
            if (! static::settingsChange($existed, $before, $flow->settings)) {
                return;
            }
            ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
            $flow->settingsChanges()->create([
                'via' => $via,
                'actor' => $actor,
                'before' => $existed ? $before : null,
                'after' => $flow->settings,
            ]);

            if ($flow->watchesAgain($before)) {
                Listeners::watchAgain($flow);
            }
        });

        // One row for each change of the cases, as their hash tells it (a flow made with a set is one), inside the save's
        // transaction (see save()): a row that cannot be written fails the save, and the cases stay as they were.
        static::saved(function (self $flow) {
            $before = $flow->casesBefore;
            $flow->casesBefore = null;
            if ($before === null || $before['hash'] === $flow->cases_hash) {
                return;
            }
            ['via' => $via, 'actor' => $actor] = SettingsAuthor::current();
            $flow->caseChanges()->create([
                'via' => $via,
                'actor' => $actor,
                'before' => $before['set'],
                'after' => $flow->cases,
                'hash_before' => $before['hash'],
                'hash_after' => $flow->cases_hash,
            ]);
        });
    }

    /**
     * A save whose settings or cases are dirty runs in a transaction on the flow's connection, so they and their history
     * rows are stored together or none is; one already open nests as a savepoint, which a failure rolls back alone.
     */
    public function save(array $options = []): bool
    {
        if (! $this->isDirty(['settings', 'cases'])) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(fn () => parent::save($options));
    }

    /**
     * Saves the flow with the cases of a set already read. The save, which may hold the flow's row, then calls none
     * of the checks these cases use, unless a host's own hook changes them. The read serves this one save.
     *
     * @internal the dashboard's writes of cases store by it; a host stores a set with Plexus::cases()
     */
    public function storeCases(CaseSet $read): bool
    {
        $this->cases = $read->toArray();
        $this->casesRead = $read;
        try {
            return $this->save();
        } finally {
            $this->casesRead = null;
        }
    }

    /**
     * Whether a save changes the settings, for the history and for the host's checks alike: of a flow being made,
     * settings that are neither null nor empty; of one that exists, settings that differ from those it had.
     */
    private static function settingsChange(bool $existed, mixed $before, mixed $after): bool
    {
        return $existed ? static::settingsDiffer($before, $after) : ! empty($after);
    }

    /**
     * Whether the save under way changed settings.trigger so that the active version's trigger has neither `on` nor
     * `off`: it is watched from now. A save that leaves the key as it was reads no version and asks for no migration.
     */
    private function watchesAgain(mixed $before): bool
    {
        if (! static::settingsDiffer(Arr::get($before, 'trigger'), $this->setting('trigger'))) {
            return false;
        }
        $active = $this->activeVersion()->getResults();
        $trigger = $active === null ? null : Trigger::of($active);

        return $trigger !== null
            && ! in_array(Mode::given($this, $trigger), [Mode::ON, Mode::OFF], true)
            && Listener::migrated();
    }

    /**
     * The sentences of the host's checks against these settings of this flow, every check asked in the order
     * registered; empty when none has anything against them. A check that throws is not caught, and one that answers
     * anything but an array of strings is an \UnexpectedValueException that says what it answered.
     *
     * @internal the model's save and the import's validation ask it; a host adds a check with Plexus::settingsCheck()
     *
     * @return list<string>
     */
    public function hostRefusals(array $settings): array
    {
        $sentences = [];
        foreach (app(Registry::class)->settingsChecks() as $check) {
            $answer = $check($settings, $this);
            if (! is_array($answer)) {
                throw new \UnexpectedValueException('A settings check must answer a list of sentences, and one answered '.get_debug_type($answer).'.');
            }
            foreach ($answer as $sentence) {
                if (! is_string($sentence)) {
                    throw new \UnexpectedValueException('A settings check must answer a list of sentences, and one answered a list holding '.get_debug_type($sentence).'.');
                }
                $sentences[] = $sentence;
            }
        }

        return $sentences;
    }

    /**
     * Whether two settings differ: each decoded when it is JSON, and compared with the keys of every object in any
     * order and every list in its own. The same settings written again in another key order are no change.
     */
    public static function settingsDiffer(mixed $a, mixed $b): bool
    {
        $canonical = fn (mixed $value) => is_array($value) ? Canonical::sorted($value, SORT_STRING) : $value;
        $decoded = fn (mixed $value) => is_string($value) ? json_decode($value, true) : $value;

        return $canonical($decoded($a)) !== $canonical($decoded($b));
    }

    /**
     * The flow of exactly this slug, or null. A collation that ignores case, accents or trailing blanks (MySQL's and
     * MariaDB's do) would find support by SUPPORT: the database narrows, and the slug as stored decides, on every driver.
     */
    public static function bySlug(string $slug): ?self
    {
        return static::query()->where('slug', $slug)->get()->first(fn (self $flow) => $flow->slug === $slug);
    }

    /** A setting by dot path ("budget.day"), or the default when the flow does not set it. */
    public function setting(string $path, mixed $default = null): mixed
    {
        return Arr::get($this->settings ?? [], $path, $default);
    }

    /** @return list<string> every fault of a settings array; empty when it is sound */
    public static function settingsProblems(array $settings): array
    {
        return Settings::problems($settings);
    }

    /**
     * The case set stored with the flow, as the registry sees it now; null when there is none. With $naming, a check
     * or its validator that throws comes out as CheckThrew, the host's exception its previous, as caseSetOrProblems()
     * reads it; without, the host's exception goes out as it is.
     */
    public function caseSet(Registry $registry, bool $naming = false): ?CaseSet
    {
        return $this->cases === null ? null : CaseSet::fromArray($this->cases, $registry, $naming);
    }

    /**
     * The stored case set as the registry sees it, or what is wrong with it: [set, null] when it reads, [null, null]
     * when the flow holds none, [null, problems] when it does not validate here or a check it uses throws (the host's
     * exception is reported). A stored value that is not an array throws a TypeError, as caseSet() does.
     *
     * @return array{0: ?CaseSet, 1: ?list<string>}
     */
    public function caseSetOrProblems(Registry $registry): array
    {
        if ($this->cases === null) {
            return [null, null];
        }

        try {
            return [CaseSet::fromArray($this->cases, $registry, true), null];
        } catch (InvalidCases $invalid) {
            return [null, $invalid->problems()];
        } catch (CheckThrew $threw) {
            report($threw->getPrevious());

            return [null, [$threw->getMessage()]];
        }
    }

    /**
     * Whether the flow holds cases that do not validate here: a check they use was re-registered so that a stored
     * example fails, or is gone, or throws. Such a set counts for nothing, and is told, not thrown: see
     * Version::reconcile().
     */
    public function casesUnreadable(Registry $registry): bool
    {
        return $this->caseSetOrProblems($registry)[1] !== null;
    }

    /** The settings and the cases keep a whole float and an empty map; every other column of the flow is left to Eloquent. */
    protected function keptJsonColumns(): ?array
    {
        return ['settings', 'cases'];
    }

    protected function casts(): array
    {
        return ['settings' => 'array', 'cases' => 'array'];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(Version::class);
    }

    public function activeVersion(): BelongsTo
    {
        return $this->belongsTo(Version::class, 'active_version_id');
    }

    public function threads(): HasMany
    {
        return $this->hasMany(Thread::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(Run::class);
    }

    /** @return HasMany<HookToken, $this> the tokens of its webhook, by id; no run calls it */
    public function hookTokens(): HasMany
    {
        return $this->hasMany(HookToken::class)->orderBy('id');
    }

    /** @return HasMany<SettingsChange, $this> the changes of its settings, newest first */
    public function settingsChanges(): HasMany
    {
        return $this->hasMany(SettingsChange::class)->orderByDesc('id');
    }

    /** @return HasMany<CaseChange, $this> the changes of its cases, newest first */
    public function caseChanges(): HasMany
    {
        return $this->hasMany(CaseChange::class)->orderByDesc('id');
    }
}
