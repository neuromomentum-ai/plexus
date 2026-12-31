<?php

namespace NeuroMomentum\Plexus\Offers;

use Illuminate\Database\Eloquent\Collection;
use NeuroMomentum\Plexus\Exceptions\InvalidSettings;
use NeuroMomentum\Plexus\Fences\Settings;
use NeuroMomentum\Plexus\Models\Flow;
use NeuroMomentum\Plexus\Support\IsoTime;
use NeuroMomentum\Plexus\Support\Json;
use NeuroMomentum\Plexus\Support\RowLock;

/** A flow's offer as a tool to outside agents: the key `tool` of its settings. */
final class Offer
{
    /** The name of a tool the server adds itself, which no flow may take. */
    public const RESERVED = 'run_result';

    private const NAME = '/\A[a-z0-9_]{1,64}\z/';

    private const MAX_TEXT = 1000;

    private const KEYS = ['name', 'text', 'since', 'by'];

    /** What an offered flow is read with: every column but those of its case set, which may be large. */
    private const COLUMNS = ['id', 'slug', 'name', 'active_version_id', 'settings', 'created_at', 'updated_at'];

    private const BAD_NAME = "A tool's name must be 1 to 64 small letters, digits or underscores.";

    private const OWN_NAME = self::RESERVED.' is the name of a tool Plexus adds itself.';

    private const NO_TEXT = 'Say what the flow does.';

    private const LONG_TEXT = 'What it does must be at most '.self::MAX_TEXT.' characters.';

    private function __construct(
        public readonly string $name,
        public readonly string $text,
        public readonly string $since,
        public readonly ?string $by,
    ) {}

    /** The flow's offer, or null when its settings hold none that is sound. */
    public static function of(Flow $flow): ?self
    {
        $tool = $flow->setting('tool');

        return is_array($tool) && self::faults($tool) === []
            ? new self($tool['name'], $tool['text'], $tool['since'], $tool['by'] ?? null)
            : null;
    }

    /** @return Collection<int, Flow> the flows that hold an offer */
    public static function flows(): Collection
    {
        return Flow::query()->whereNotNull('settings')->orderBy('id')->get(self::COLUMNS)
            ->filter(fn (Flow $flow) => self::of($flow) !== null)->values();
    }

    /** Whether an agent is shown the offer: the flow has an active version. */
    public static function shown(Flow $flow): bool
    {
        return $flow->active_version_id !== null;
    }

    /** The settings less the offer, which no flow file carries. */
    public static function without(?array $settings): array
    {
        return array_diff_key($settings ?? [], ['tool' => true]);
    }

    /** @return list<array{at: list<string|int>, sentence: string}> what is wrong with the key as settings hold it */
    public static function faults(mixed $tool): array
    {
        if (! Json::isObject($tool)) {
            return [Settings::fault(['tool'], 'must be an object')];
        }

        $faults = [];
        foreach (array_keys(array_diff_key($tool, array_flip(self::KEYS))) as $key) {
            $faults[] = Settings::fault(['tool', $key], 'is not a known key');
        }
        foreach (self::problems($tool) as $field => [$sentence]) {
            $faults[] = ['at' => ['tool', $field], 'sentence' => $sentence];
        }
        if (! is_string($tool['since'] ?? null) || ! IsoTime::reads($tool['since'])) {
            $faults[] = Settings::fault(['tool', 'since'], 'must be an ISO 8601 time');
        }
        if (isset($tool['by']) && ! is_string($tool['by'])) {
            $faults[] = Settings::fault(['tool', 'by'], 'must be a string');
        }

        return $faults;
    }

    /** @return array<string, list<string>> what is wrong with the name and the text a person gives, by field */
    public static function problems(array $tool): array
    {
        $problems = [];
        $name = $tool['name'] ?? null;
        if (! is_string($name) || preg_match(self::NAME, $name) !== 1) {
            $problems['name'] = [self::BAD_NAME];
        } elseif ($name === self::RESERVED) {
            $problems['name'] = [self::OWN_NAME];
        }

        $text = $tool['text'] ?? null;
        if (! is_string($text) || trim($text) === '') {
            $problems['text'] = [self::NO_TEXT];
        } elseif (mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            $problems['text'] = [self::LONG_TEXT];
        }

        return $problems;
    }

    public static function taken(string $name): string
    {
        return "Another flow is offered as {$name}.";
    }

    /**
     * Holds the lock of all offers, the lowest-id flow's row, which foreign keys pass: on PostgreSQL alone. MySQL's
     * shared read of the names waits for another save; two new names saved at once may deadlock there.
     */
    public static function hold(): void
    {
        RowLock::of(Flow::query()->orderBy('id')->limit(1), mysql: null, pgsql: 'for no key update')?->value('id');
    }

    /** Refuses a save that gives a flow the name another is offered by. It runs inside the save's transaction. */
    public static function guard(Flow $flow): void
    {
        // Settings and a `tool` of any other shape pass here: the model's own check of the shape refuses them.
        $name = $flow->setting('tool.name');
        if (! is_string($name) || $name === data_get($flow->getOriginal('settings'), 'tool.name')) {
            return;
        }

        self::hold();
        // A plain read of PostgreSQL sees what the holder of that lock committed. MySQL's takes a shared lock: it waits
        // for a save that holds its flow's row, sees what it stored, and foreign keys pass it.
        $others = Flow::query()->whereKeyNot($flow->getKey())->whereNotNull('settings');
        $taken = (RowLock::of($others, mysql: false) ?? $others)->get(['id', 'settings'])
            ->contains(fn (Flow $other) => $other->setting('tool.name') === $name);
        if ($taken) {
            throw new InvalidSettings([self::taken($name)]);
        }
    }
}
