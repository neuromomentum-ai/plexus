<?php

namespace NeuroMomentum\Plexus\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Tools\Feeds\BoundedBody;
use NeuroMomentum\Plexus\Tools\Feeds\FeedParser;
use NeuroMomentum\Plexus\Tools\Feeds\NotAFeed;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Throwable;

/**
 * Reads the feeds a host names in config('plexus.feeds') (or the raw items a case gives) into plain items,
 * newest first. A model names feeds, never addresses; a feed that fails is a problem in the answer, and only
 * when none could be read does the tool throw.
 */
class ReadFeed implements Tool
{
    private const MAX_BYTES = 2097152;

    /** The most a feed may take in all, from connecting to the last byte of its body. */
    private const SECONDS = 10;

    private const DEFAULT_LIMIT = 20;

    private const DEFAULT_SINCE_HOURS = 36;

    private const MAX_SINCE_HOURS = 8760;

    public function name(): string
    {
        return 'read_feed';
    }

    public function description(): string
    {
        return 'Reads news feeds by name and gives their newest items as JSON: {items: [{feed, title, link, published, summary}], '
            .'counts: {read, kept}, problems: []}. Give feeds as names separated by commas, never as addresses. '
            .'limit is the most items from each feed (1 to 50, 20 when not given); since_hours leaves out items older than that many hours '
            .'(1 to 8760, 36 when not given; items with no date are kept). items, a JSON list of {feed, title, link, published, summary}, is read in place of any feed.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'feeds' => $schema->string()->description('The names of the feeds to read, separated by commas.'),
            'limit' => $schema->string()->description('The most items to give from each feed, 1 to 50; 20 when not given.'),
            'since_hours' => $schema->string()->description('Leave out items published more than this many hours ago, 1 to 8760; 36 when not given.'),
            'items' => $schema->string()->description('A JSON list of items to use instead of fetching feeds: [{"feed", "title", "link", "published", "summary"}].'),
        ];
    }

    public function handle(Request $request): string
    {
        // A tool node passes strings; a model may send limit and since_hours as numbers. Anything else is read as missing.
        $argument = fn (string $key): string => is_string($request[$key] ?? null) ? $request[$key] : '';
        $number = fn (string $key): string|int|float => is_int($request[$key] ?? null) || is_float($request[$key] ?? null)
            ? $request[$key]
            : $argument($key);
        $limit = $this->limit($number('limit'));
        $since = $this->since($number('since_hours'));
        $problems = [];

        if (trim($argument('items')) !== '') {
            $perFeed = $this->given($argument('items'));
        } else {
            $names = array_values(array_unique(array_filter(array_map('trim', explode(',', $argument('feeds'))))));

            if ($names === []) {
                throw new InvalidArgumentException('Name at least one feed.');
            }

            [$perFeed, $problems] = $this->fetch($names);

            if ($perFeed === []) {
                throw new RuntimeException('No feed could be read. '.implode(' ', $problems));
            }
        }

        $read = array_sum(array_map('count', $perFeed));
        $merged = [];
        $seen = [];

        foreach ($perFeed as $items) {
            $items = array_filter($items, fn ($item) => ($at = self::timestamp($item['published'])) === null || $at >= $since);

            foreach (array_slice(self::newestFirst($items), 0, $limit) as $item) {
                if (! isset($seen[$item['link']])) {
                    $seen[$item['link']] = true;
                    $merged[] = $item;
                }
            }
        }

        $merged = self::newestFirst($merged);

        return json_encode([
            'items' => $merged,
            'counts' => ['read' => $read, 'kept' => count($merged)],
            'problems' => $problems,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The items of each feed that could be read, by name in the order named, and the problems of those that could not.
     *
     * @param  list<string>  $names
     * @return array{0: array<string, list<array>>, 1: list<string>}
     */
    private function fetch(array $names): array
    {
        $configured = config('plexus.feeds', []);
        $configured = is_array($configured) ? $configured : [];
        $perFeed = [];
        $problems = [];

        foreach ($names as $name) {
            $read = $this->readOne($name, $configured[$name] ?? null);

            if (is_string($read)) {
                $problems[] = $read;
            } else {
                $perFeed[$name] = $read;
            }
        }

        return [$perFeed, $problems];
    }

    /**
     * The items of one feed, or the sentence of its problem. A problem is only ever one of the sentences of docs/reference/extending.md: no
     * library's message and no address reaches the model.
     *
     * @return list<array>|string
     */
    private function readOne(string $name, mixed $url): array|string
    {
        if (! is_string($url)) {
            return "{$name}: no feed of that name.";
        }

        if (! str_starts_with(strtolower($url), 'https://')) {
            return "{$name}: the address is not https.";
        }

        $deadline = Carbon::now()->addSeconds(self::SECONDS);
        $tooLarge = false;
        // The body is written here decoded, so 2 MB bounds what is held, not what crossed the wire.
        $sink = new BoundedBody(self::MAX_BYTES);
        $stream = null;

        try {
            // Not streamed: Guzzle bounds a buffered transfer by "timeout" from connecting to the body's last byte (cURL's
            // total timeout, or the stream handler's deadline), and a streamed body only by the idle "read_timeout".
            $response = Http::withOptions([
                'allow_redirects' => ['protocols' => ['https']],
                'timeout' => self::SECONDS,
                'connect_timeout' => self::SECONDS,
                'sink' => $sink,
                // Each answer of a redirect is written into the same sink: the feed's body is the last one's alone.
                'on_headers' => fn () => $sink->reset(),
                // Called as the bytes arrive (by cURL also about once a second while none do); a throw ends the transfer.
                'progress' => function (int $expected, int $received) use ($deadline, &$tooLarge) {
                    if ($expected > self::MAX_BYTES || $received > self::MAX_BYTES) {
                        $tooLarge = true;

                        throw new RuntimeException('The feed is larger than its bound.');
                    }

                    if (Carbon::now()->gt($deadline)) {
                        throw new RuntimeException('The feed ran over its time.');
                    }
                },
            ])->withUserAgent('Plexus read_feed')->get($url);
            $stream = $response->toPsrResponse()->getBody();

            if (! $response->successful()) {
                return "{$name}: the answer was {$response->status()}.";
            }

            $body = self::upTo($stream, self::MAX_BYTES);

            if ($body === null) {
                return "{$name}: the feed is larger than 2 MB.";
            }

            if (Carbon::now()->gt($deadline)) {
                return "{$name}: the feed could not be reached.";
            }

            return FeedParser::parse($body, $name);
        } catch (NotAFeed) {
            return "{$name}: the answer is not an RSS or Atom feed.";
        } catch (Throwable) {
            return $tooLarge || $sink->overflowed()
                ? "{$name}: the feed is larger than 2 MB."
                : "{$name}: the feed could not be reached.";
        } finally {
            $stream?->close();
            $sink->close();
        }
    }

    /** The bytes of the stream, null when there are more than $max of them; one byte more is all it takes to know. */
    private static function upTo(StreamInterface $stream, int $max): ?string
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';

        while (! $stream->eof() && strlen($body) <= $max) {
            $body .= $stream->read($max + 1 - strlen($body));
        }

        return strlen($body) > $max ? null : $body;
    }

    /**
     * The items a case gives, each cleaned as a fetched one is, grouped by their feed in the order each first appears
     * ("items" when an item names none).
     *
     * @return array<string, list<array>>
     */
    private function given(string $json): array
    {
        $decoded = json_decode($json, true);

        if (! is_array($decoded) || ! array_is_list($decoded) || array_filter($decoded, fn ($raw) => ! is_array($raw)) !== []) {
            throw new InvalidArgumentException('The argument items must be a JSON list of items, each {"feed", "title", "link", "published", "summary"}.');
        }

        $perFeed = [];

        foreach ($decoded as $raw) {
            $text = fn (string $key) => is_string($raw[$key] ?? null) ? $raw[$key] : '';
            $feed = trim($text('feed')) !== '' ? trim($text('feed')) : 'items';
            $item = FeedParser::item($feed, $text('title'), $text('link'), $text('published'), $text('summary'));

            if ($item !== null) {
                $perFeed[$feed][] = $item;
            }
        }

        return $perFeed;
    }

    /** Dated items newest first, undated ones after them in their own order. */
    private static function newestFirst(array $items): array
    {
        $items = array_values($items);
        usort($items, fn ($a, $b) => match (true) {
            $a['published'] === $b['published'] => 0,
            $a['published'] === null => 1,
            $b['published'] === null => -1,
            default => self::timestamp($b['published']) <=> self::timestamp($a['published']),
        });

        return $items;
    }

    /** The Unix time of an item's date, null when it has none; strtotime answers false rather than throwing. */
    private static function timestamp(?string $published): ?int
    {
        $at = $published === null ? false : strtotime($published);

        return $at === false ? null : $at;
    }

    private function limit(mixed $value): int
    {
        return is_numeric($value) ? (int) max(1, min(50, (float) $value)) : self::DEFAULT_LIMIT;
    }

    /** The Unix time before which an item is left out. */
    private function since(mixed $hours): int
    {
        // At most a year: the longest window a news read needs, and no number of hours overflows.
        $hours = is_numeric($hours) ? max(1, min(self::MAX_SINCE_HOURS, (float) $hours)) : self::DEFAULT_SINCE_HOURS;

        return Carbon::now()->subSeconds((int) ($hours * 3600))->getTimestamp();
    }
}
