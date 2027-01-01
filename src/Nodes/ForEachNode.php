<?php

namespace NeuroMomentum\Plexus\Nodes;

use NeuroMomentum\Plexus\Engine\Loops;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Engine\Template;

/** Repeats the steps after its port `each` for each item of a list of the run, then leaves by `done`. */
class ForEachNode extends Node
{
    public const string TYPE = 'foreach';

    /** The port that leads to the steps of the loop. */
    public const string EACH = 'each';

    public const string DONE = 'done';

    /** The most items a list may have, and the most where the config names none. */
    public const int MOST = 100;

    public const int USUAL = 20;

    /** The value of `item_fails` by which a failed item is passed over. */
    public const string SKIP = 'skip';

    /** What a loop gives to its own steps alone. Its other values are given once it has ended. */
    public const array INSIDE = ['item', 'number'];

    /** Whether a key of what a loop gives, or of a field in it, is one it gives to its own steps alone. */
    public static function isInside(string $key): bool
    {
        return in_array(explode('.', $key, 2)[0], self::INSIDE, true);
    }

    public function type(): string
    {
        return self::TYPE;
    }

    public function says(): ?string
    {
        return 'Plays the steps on its port each once for every item of a list, then goes on by done.';
    }

    public function ports(array $config): array
    {
        return [self::EACH, self::DONE];
    }

    /** Only `each` runs out, as the list does: a cycle back from `done` would start the loop again without end. */
    public function bounds(): array
    {
        return [self::EACH];
    }

    public function problems(array $config): array
    {
        $problems = [];

        $list = $config['list'] ?? '';
        if ($list === '') {
            $problems[] = Entry::unchosen('list');
        } elseif (! Template::isPath($list)) {
            $problems[] = self::noPath('list');
        }
        if (array_key_exists('at_most', $config) && ! self::isMost($config['at_most'])) {
            $problems[] = 'at_most must be a whole number from 1 to '.self::MOST;
        }
        if (array_key_exists('gives', $config) && ! Template::isPath($config['gives'])) {
            $problems[] = self::noPath('gives');
        }
        if (array_key_exists('item_fails', $config) && $config['item_fails'] !== self::SKIP) {
            $problems[] = 'item_fails must be skip or left out';
        }

        return $problems;
    }

    /**
     * @return list<array{
     *     key: string, label: string, kind: string, help: string,
     *     only?: string, from?: string, options?: array<string, string>, default?: string,
     *     when_empty?: int
     * }>
     */
    public function form(): array
    {
        return [
            [
                'key' => 'list', 'label' => 'The list', 'kind' => 'value',
                'help' => 'The list whose items are played one after another. '
                    .'Only a value that is a list can be chosen. Required.',
                'only' => 'list',
            ],
            [
                'key' => 'at_most', 'label' => 'At most', 'kind' => 'number',
                'help' => 'How many items the loop may play, from 1 to '.self::MOST.'. '
                    .'A longer list fails this step. Left empty it is '.self::USUAL.'. '
                    .'The steps of the loop do not count in the run\'s limit of steps.',
                'when_empty' => self::USUAL,
            ],
            [
                'key' => 'gives', 'label' => 'Each item gives', 'kind' => 'value',
                'help' => 'What the loop keeps of each item: a value of one of its steps. '
                    .'After the loop, results is the list of them, which a later step can read. '
                    .'Left empty, the loop keeps nothing.',
                'from' => 'loop',
            ],
            [
                'key' => 'item_fails', 'label' => 'When an item fails', 'kind' => 'choice',
                'help' => 'What happens when a step of the loop fails and has no error port of its own: '
                    .'the run ends as failed, or the item is skipped and the loop goes on.',
                'options' => ['end' => FailureSettings::ENDS_THE_RUN, self::SKIP => 'Skip the item and go on'],
                'default' => 'end',
            ],
        ];
    }

    public function reads(array $config): array
    {
        $paths = [self::path($config, 'list'), self::path($config, 'gives')];

        return array_values(array_filter($paths, fn (?string $path) => $path !== null));
    }

    /** By the config alone, so an item and what it gave are of any type. */
    public function gives(array $config): ?array
    {
        return [
            ['path' => 'item', 'type' => 'any'],
            ['path' => 'number', 'type' => 'integer'],
            ...(self::path($config, 'gives') === null ? [] : [['path' => 'results', 'type' => 'any', 'list' => true]]),
            ['path' => 'skipped', 'type' => 'integer'],
        ];
    }

    /** A visit ends the item in hand and starts the next one; the first visit begins the loop. */
    public function run(array $config, RunContext $context): Outcome
    {
        $gives = self::path($config, 'gives');
        if (Loops::isOpen($context)) {
            Loops::closeItem($context, $gives === null ? null : $context->get($gives));
        } else {
            $this->begin($config, $context);
        }

        $next = Loops::nextItem($context);
        if ($next === null) {
            $ended = Loops::end($context);

            return new Outcome(self::DONE, $gives === null ? ['skipped' => $ended['skipped']] : $ended);
        }

        return new Outcome(self::EACH, ['item' => self::items($config, $context)[$next['number'] - 1]] + $next);
    }

    private function begin(array $config, RunContext $context): void
    {
        $items = self::items($config, $context);
        $most = self::isMost($config['at_most'] ?? null) ? $config['at_most'] : self::USUAL;
        if (count($items) > $most) {
            throw new \RuntimeException('The list has '.count($items)." items, more than the step's limit of {$most}.");
        }

        // The steps of the loop write over `last`, so a list read from it is held.
        $isLast = explode('.', $config['list'])[0] === 'last';
        Loops::open($context, count($items), ($config['item_fails'] ?? null) === self::SKIP, $isLast ? $items : null);
    }

    /** @return list<mixed> the list of the run that the config names */
    private static function items(array $config, RunContext $context): array
    {
        $path = self::path($config, 'list');
        $items = Loops::heldList($context) ?? ($path === null ? null : $context->get($path));
        if (! is_array($items) || ! array_is_list($items)) {
            throw new \RuntimeException('The value chosen as the list is no list.');
        }

        return $items;
    }

    private static function isMost(mixed $most): bool
    {
        return is_int($most) && $most >= 1 && $most <= self::MOST;
    }

    /** The text a setting holds as its path; null where it holds none. */
    public static function path(array $config, string $key): ?string
    {
        $path = $config[$key] ?? null;

        return is_string($path) && $path !== '' ? $path : null;
    }

    private static function noPath(string $key): string
    {
        return "{$key} must be a path of the run";
    }
}
