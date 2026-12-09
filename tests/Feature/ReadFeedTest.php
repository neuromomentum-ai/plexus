<?php

namespace NeuroMomentum\Plexus\Tests\Feature;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Laravel\Ai\Tools\Request;
use NeuroMomentum\Plexus\Engine\RunContext;
use NeuroMomentum\Plexus\Plexus;
use NeuroMomentum\Plexus\Registry;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\ReadFeed;
use RuntimeException;

class ReadFeedTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Carbon::setTestNow('2026-12-05 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../fixtures/feeds/'.$name);
    }

    /** An RSS document of [title, link, date or null] rows. */
    private function rss(array $rows): string
    {
        $items = '';
        foreach ($rows as [$title, $link, $date]) {
            $pub = $date === null ? '' : "<pubDate>{$date}</pubDate>";
            $items .= "<item><title>{$title}</title><link>{$link}</link>{$pub}</item>";
        }

        return "<rss version=\"2.0\"><channel>{$items}</channel></rss>";
    }

    /**
     * An answer whose body gives $bytes and then, when $fails, breaks off as a dropped connection does; $closed says
     * whether the tool closed it.
     */
    private function answer(string $bytes, bool $fails, ?bool &$closed): \Closure
    {
        $closed = false;

        return function () use ($bytes, $fails, &$closed) {
            $inner = Utils::streamFor($bytes);
            $body = FnStream::decorate($inner, [
                'read' => fn (int $length) => $fails && $inner->eof()
                    ? throw new RuntimeException('Unable to read from stream: timed out')
                    : $inner->read($length),
                'eof' => fn () => ! $fails && $inner->eof(),
                'close' => function () use ($inner, &$closed) {
                    $closed = true;
                    $inner->close();
                },
            ]);

            return Create::promiseFor(new Response(200, [], $body));
        };
    }

    private function feeds(): void
    {
        config(['plexus.feeds' => [
            'hn' => 'https://hn.test/rss',
            'verge-ai' => 'https://verge.test/feed',
            'other' => 'https://other.test/feed',
        ]]);
    }

    private function read(array $arguments): array
    {
        return json_decode((new ReadFeed)->handle(new Request($arguments)), true);
    }

    public function test_named_feeds_are_read_merged_newest_first_and_counted()
    {
        $this->feeds();
        Http::fake([
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
            'verge.test/*' => Http::response($this->fixture('atom.xml')),
        ]);

        $answer = $this->read(['feeds' => 'hn, verge-ai']);

        $this->assertSame(
            ['First story', 'Published entry', 'Second story', 'Updated entry'],
            array_column($answer['items'], 'title'),
        );
        $this->assertSame(['hn', 'verge-ai', 'hn', 'verge-ai'], array_column($answer['items'], 'feed'));
        $this->assertSame(
            ['feed' => 'hn', 'title' => 'First story', 'link' => 'https://example.com/first', 'published' => '2026-12-05T07:00:00+00:00', 'summary' => 'The first summary.'],
            $answer['items'][0],
        );
        $this->assertSame(['read' => 4, 'kept' => 4], $answer['counts']);
        $this->assertSame([], $answer['problems']);
    }

    public function test_undated_items_come_last()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => Http::response($this->rss([
            ['Undated', 'https://e.test/u', null],
            ['Old', 'https://e.test/o', 'Wed, 04 Dec 2026 10:30:00 +0000'],
            ['New', 'https://e.test/n', 'Thu, 05 Dec 2026 07:00:00 +0000'],
        ]))]);

        $this->assertSame(['New', 'Old', 'Undated'], array_column($this->read(['feeds' => 'hn'])['items'], 'title'));
    }

    public function test_a_name_the_config_does_not_hold_is_a_problem_and_fetches_nothing()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => Http::response($this->fixture('rss.xml'))]);

        $answer = $this->read(['feeds' => 'hn,nope']);

        $this->assertSame(['nope: no feed of that name.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
        Http::assertSentCount(1);
    }

    public function test_a_feed_that_fails_is_a_problem_and_the_others_are_read()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => Http::response('down', 503),
            'other.test/*' => Http::response('<html><body>Hello</body></html>', 200),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,other,hn']);

        $this->assertSame([
            'verge-ai: the answer was 503.',
            'other: the answer is not an RSS or Atom feed.',
        ], $answer['problems']);
        $this->assertCount(2, $answer['items']);
    }

    public function test_a_connection_that_fails_is_a_problem_and_never_a_throw()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => fn () => throw new ConnectionException('timed out'),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed could not be reached.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
    }

    public function test_when_every_feed_fails_the_tool_throws()
    {
        $this->feeds();
        Http::fake(['verge.test/*' => Http::response('down', 503)]);

        try {
            (new ReadFeed)->handle(new Request(['feeds' => 'verge-ai,nope']));
            $this->fail('The tool did not throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('verge-ai: the answer was 503.', $e->getMessage());
            $this->assertStringContainsString('nope: no feed of that name.', $e->getMessage());
        }
    }

    public function test_old_items_are_left_out_and_undated_ones_kept()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => Http::response($this->rss([
            ['Fresh', 'https://e.test/f', 'Fri, 04 Dec 2026 07:00:00 +0000'],
            ['Old', 'https://e.test/o', 'Thu, 03 Dec 2026 07:00:00 +0000'],
            ['Undated', 'https://e.test/u', null],
        ]))]);

        $answer = $this->read(['feeds' => 'hn', 'since_hours' => '36']);

        $this->assertSame(['Fresh', 'Undated'], array_column($answer['items'], 'title'));
        $this->assertSame(['read' => 3, 'kept' => 2], $answer['counts']);
    }

    public function test_a_link_given_by_an_earlier_feed_is_given_once()
    {
        $this->feeds();
        Http::fake([
            'hn.test/*' => Http::response($this->rss([['Same, from hn', 'https://e.test/same', 'Thu, 05 Dec 2026 07:00:00 +0000']])),
            'verge.test/*' => Http::response($this->rss([
                ['Same, from verge', 'https://e.test/same', 'Thu, 05 Dec 2026 07:30:00 +0000'],
                ['Own', 'https://e.test/own', 'Thu, 05 Dec 2026 06:00:00 +0000'],
            ])),
        ]);

        $answer = $this->read(['feeds' => 'hn,verge-ai']);

        $this->assertSame(['Same, from hn', 'Own'], array_column($answer['items'], 'title'));
        $this->assertSame(['read' => 3, 'kept' => 2], $answer['counts']);
    }

    public function test_limit_is_per_feed_and_held_between_1_and_50()
    {
        $this->feeds();
        $rows = fn (string $feed, int $count) => array_map(
            fn ($i) => ["{$feed} {$i}", "https://e.test/{$feed}/{$i}", Carbon::parse('2026-12-05 07:00:00')->subMinutes($i)->toRfc2822String()],
            range(1, $count),
        );
        Http::fake([
            // A closure, so each call is given a fresh body: the tool closes each body it reads.
            'hn.test/*' => fn () => Http::response($this->rss($rows('hn', 60))),
            'verge.test/*' => fn () => Http::response($this->rss($rows('verge', 60))),
        ]);

        $count = fn (string $limit) => count($this->read(['feeds' => 'hn,verge-ai', 'limit' => $limit])['items']);

        $one = $this->read(['feeds' => 'hn,verge-ai', 'limit' => '1']);
        $this->assertSame(['hn 1', 'verge 1'], array_column($one['items'], 'title'));
        $this->assertSame(2, $count('0'));
        $this->assertSame(100, $count('99'));
        $this->assertSame(40, $count('many'));
        $this->assertSame(40, $count('20'));
    }

    public function test_a_feed_larger_than_2_mb_is_a_problem()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => Http::response(str_repeat('a', 2097153)),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed is larger than 2 MB.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
    }

    public function test_a_redirect_to_http_is_refused()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => Http::response('', 302, ['Location' => 'http://plain.test/feed']),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed could not be reached.'], $answer['problems']);
    }

    public function test_given_items_are_used_and_nothing_is_fetched()
    {
        $this->feeds();
        Http::fake();

        $answer = $this->read([
            'feeds' => '',
            'since_hours' => '36',
            'items' => json_encode([
                ['title' => ' <b>Given</b> ', 'link' => 'https://e.test/g', 'published' => 'Thu, 05 Dec 2026 07:00:00 +0000', 'summary' => '<p>A &amp; B</p>'],
                ['title' => 'Old', 'link' => 'https://e.test/o', 'published' => '2026-12-01T07:00:00Z', 'summary' => ''],
                ['title' => 'Undated', 'link' => 'https://e.test/u'],
                ['title' => 'No link'],
            ]),
        ]);

        Http::assertNothingSent();
        $this->assertSame(['Given', 'Undated'], array_column($answer['items'], 'title'));
        $this->assertSame('A & B', $answer['items'][0]['summary']);
        $this->assertSame('2026-12-05T07:00:00+00:00', $answer['items'][0]['published']);
        $this->assertNull($answer['items'][1]['published']);
        $this->assertSame(['read' => 3, 'kept' => 2], $answer['counts']);
        $this->assertSame([], $answer['problems']);
    }

    public function test_items_that_are_not_a_json_list_are_refused_by_name()
    {
        foreach (['{', '{"a":1}', '[1, 2]'] as $items) {
            try {
                (new ReadFeed)->handle(new Request(['items' => $items]));
                $this->fail("The items {$items} were not refused.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('items', $e->getMessage());
            }
        }
    }

    public function test_with_no_feed_named_and_no_items_the_tool_throws()
    {
        $this->feeds();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Name at least one feed.');

        (new ReadFeed)->handle(new Request(['feeds' => ' , ', 'items' => '']));
    }

    public function test_a_host_whose_config_lacks_the_key_has_no_feed_to_name()
    {
        config(['plexus.feeds' => null]);
        Http::fake();

        try {
            (new ReadFeed)->handle(new Request(['feeds' => 'hn']));
            $this->fail('The tool did not throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('hn: no feed of that name.', $e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_it_is_a_tool_with_its_own_name_and_the_four_arguments()
    {
        $tool = new ReadFeed;

        $this->assertSame('read_feed', $tool->name());
        $this->assertNotSame('', $tool->description());
        $this->assertSame(['feeds', 'limit', 'since_hours', 'items'], array_keys($tool->schema(new JsonSchemaTypeFactory)));
    }

    public function test_registered_it_runs_in_a_tool_node()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => Http::response($this->fixture('rss.xml'))]);
        $this->app->make(Plexus::class)->tool('read_feed', ReadFeed::class, '1');

        $outcome = $this->app->make(Registry::class)->nodeType('tool')->run(
            ['tool' => 'read_feed', 'arguments' => ['feeds' => 'hn', 'items' => '{{ input.items }}']],
            new RunContext([]),
        );

        $this->assertSame('out', $outcome->port);
        $answer = json_decode($outcome->output['result'], true);
        $this->assertSame(['First story', 'Second story'], array_column($answer['items'], 'title'));
        $this->assertSame(['read' => 2, 'kept' => 2], $answer['counts']);
    }

    public function test_since_hours_is_36_when_missing_blank_or_not_a_number_and_at_least_1()
    {
        $this->feeds();
        $body = $this->rss([
            ['Fresh', 'https://e.test/f', 'Fri, 04 Dec 2026 07:00:00 +0000'],
            ['Old', 'https://e.test/o', 'Thu, 03 Dec 2026 07:00:00 +0000'],
            ['Hour ago', 'https://e.test/h', 'Sat, 05 Dec 2026 07:30:00 +0000'],
        ]);
        Http::fake(['hn.test/*' => fn () => Http::response($body)]);

        foreach ([[], ['since_hours' => ''], ['since_hours' => 'abc']] as $arguments) {
            $titles = array_column($this->read(['feeds' => 'hn'] + $arguments)['items'], 'title');
            $this->assertSame(['Hour ago', 'Fresh'], $titles);
        }

        $this->assertSame(['Hour ago'], array_column($this->read(['feeds' => 'hn', 'since_hours' => '0'])['items'], 'title'));
    }

    public function test_given_items_keep_their_feed_and_are_limited_and_deduplicated_per_feed()
    {
        $item = fn (string $feed, string $n, string $minutes, ?string $link = null) => [
            'feed' => $feed, 'title' => "{$feed} {$n}", 'link' => $link ?? "https://e.test/{$feed}/{$n}",
            'published' => "2026-12-05T07:{$minutes}:00Z",
        ];

        $answer = $this->read(['limit' => '2', 'items' => json_encode([
            $item('a', '1', '10', 'https://e.test/same'),
            $item('a', '2', '09'),
            $item('a', '3', '08'),
            $item('b', '1', '30', 'https://e.test/same'),
            $item('b', '2', '20'),
            ['title' => 'No feed', 'link' => 'https://e.test/nofeed', 'published' => '2026-12-05T07:00:00Z'],
        ])]);

        $this->assertSame(['b 2', 'a 1', 'a 2', 'No feed'], array_column($answer['items'], 'title'));
        $this->assertSame(['b', 'a', 'a', 'items'], array_column($answer['items'], 'feed'));
        $this->assertSame(['read' => 6, 'kept' => 4], $answer['counts']);
    }

    public function test_a_date_past_the_year_9999_is_undated_and_the_feeds_are_read()
    {
        $this->feeds();
        Http::fake([
            'hn.test/*' => Http::response($this->rss([
                ['Far', 'https://e.test/far', '9999-12-31T23:59:59-14:00'],
                ['Near', 'https://e.test/near', 'Sat, 05 Dec 2026 06:00:00 +0000'],
            ])),
            'verge.test/*' => Http::response($this->fixture('atom.xml')),
        ]);

        $answer = $this->read(['feeds' => 'hn,verge-ai']);

        $this->assertSame([], $answer['problems']);
        $this->assertSame(['Published entry', 'Near', 'Updated entry', 'Far'], array_column($answer['items'], 'title'));
        $this->assertNull($answer['items'][3]['published']);
    }

    public function test_a_body_that_breaks_off_is_a_feed_that_could_not_be_reached_and_is_closed()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => $this->answer('<rss version="2.0"><channel><item><title>Half', true, $closed),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed could not be reached.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
        $this->assertTrue($closed);
    }

    public function test_a_body_over_2_mb_is_closed()
    {
        $this->feeds();
        Http::fake(['verge.test/*' => $this->answer(str_repeat('a', 2097153), false, $closed)]);

        try {
            (new ReadFeed)->handle(new Request(['feeds' => 'verge-ai']));
            $this->fail('The tool did not throw.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('verge-ai: the feed is larger than 2 MB.', $e->getMessage());
        }
        $this->assertTrue($closed);
    }

    public function test_a_configured_address_that_is_malformed_could_not_be_reached_and_is_never_named()
    {
        config(['plexus.feeds' => ['bad' => 'https://secret.test:99999/feed', 'hn' => 'https://hn.test/rss']]);
        Http::fake(['hn.test/*' => Http::response($this->fixture('rss.xml'))]);

        $answer = $this->read(['feeds' => 'bad,hn']);

        $this->assertSame(['bad: the feed could not be reached.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
    }

    public function test_when_every_feed_fails_the_message_names_no_address_and_no_library_words()
    {
        config(['plexus.feeds' => ['bad' => 'https://secret.test:99999/feed', 'verge-ai' => 'https://verge.test/feed']]);
        Http::fake(['verge.test/*' => $this->answer('<rss', true, $closed)]);

        try {
            (new ReadFeed)->handle(new Request(['feeds' => 'bad,verge-ai']));
            $this->fail('The tool did not throw.');
        } catch (RuntimeException $e) {
            $this->assertSame(
                'No feed could be read. bad: the feed could not be reached. verge-ai: the feed could not be reached.',
                $e->getMessage(),
            );
        }
    }

    public function test_a_feed_is_asked_for_whole_within_10_seconds_and_never_as_a_stream()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => function ($request, array $options) use (&$sent) {
            $sent = $options;

            return Http::response($this->fixture('rss.xml'));
        }]);

        $this->read(['feeds' => 'hn']);

        // Guzzle bounds a buffered transfer by "timeout" from connecting to the body's last byte; a streamed body only by
        // the idle "read_timeout", which is why the body is not streamed.
        $this->assertEmpty($sent['stream'] ?? false);
        $this->assertSame(10, $sent['timeout']);
        $this->assertIsCallable($sent['progress'] ?? null);
    }

    public function test_a_feed_still_arriving_after_10_seconds_in_all_could_not_be_reached()
    {
        $this->feeds();
        $threwAt = null;
        Http::fake([
            // One byte every 3 seconds: no read is ever idle for long, yet the whole takes more than 10 seconds.
            'verge.test/*' => function ($request, array $options) use (&$threwAt) {
                foreach (range(1, 5) as $byte) {
                    Carbon::setTestNow(Carbon::now()->addSeconds(3));

                    try {
                        $options['progress'](0, $byte, 0, 0);
                    } catch (\Throwable $e) {
                        $threwAt = $byte;

                        throw $e;
                    }
                }

                return Http::response($this->fixture('atom.xml'));
            },
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(4, $threwAt);
        $this->assertSame(['verge-ai: the feed could not be reached.'], $answer['problems']);
    }

    public function test_an_answer_that_came_after_10_seconds_in_all_could_not_be_reached()
    {
        $this->feeds();
        Http::fake([
            'verge.test/*' => function () {
                Carbon::setTestNow(Carbon::now()->addSeconds(11));

                return Http::response($this->fixture('atom.xml'));
            },
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed could not be reached.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
    }

    public function test_a_feed_that_says_it_is_over_2_mb_is_refused_before_its_body()
    {
        $this->feeds();
        Http::fake(['verge.test/*' => function ($request, array $options) {
            $options['progress'](2097153, 0, 0, 0);

            return Http::response($this->fixture('atom.xml'));
        }]);

        try {
            (new ReadFeed)->handle(new Request(['feeds' => 'verge-ai']));
            $this->fail('The tool did not throw.');
        } catch (RuntimeException $e) {
            $this->assertSame('No feed could be read. verge-ai: the feed is larger than 2 MB.', $e->getMessage());
        }
    }

    public function test_a_configured_address_that_is_not_https_is_a_problem_and_is_never_fetched()
    {
        config(['plexus.feeds' => ['plain' => 'http://plain.test/feed', 'hn' => 'https://hn.test/rss']]);
        Http::fake([
            'plain.test/*' => Http::response($this->fixture('atom.xml')),
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'plain,hn']);

        $this->assertSame(['plain: the address is not https.'], $answer['problems']);
        $this->assertCount(2, $answer['items']);
        Http::assertSentCount(1);
    }

    public function test_a_given_item_whose_link_is_not_an_absolute_http_or_https_address_is_left_out()
    {
        $answer = $this->read(['items' => json_encode([
            ['title' => 'Script', 'link' => 'javascript:alert(1)'],
            ['title' => 'Relative', 'link' => '/stories/1'],
            ['title' => 'Whole', 'link' => 'https://e.test/whole'],
        ])]);

        $this->assertSame(['Whole'], array_column($answer['items'], 'title'));
        $this->assertSame(['read' => 1, 'kept' => 1], $answer['counts']);
    }

    public function test_since_hours_is_at_most_8760_so_a_huge_number_reads_a_year()
    {
        $items = json_encode([
            ['title' => '8000 hours ago', 'link' => 'https://e.test/a', 'published' => Carbon::now()->subHours(8000)->toIso8601String()],
            ['title' => '9000 hours ago', 'link' => 'https://e.test/b', 'published' => Carbon::now()->subHours(9000)->toIso8601String()],
        ]);

        foreach (['1e308', '9e15', '8760'] as $hours) {
            $titles = array_column($this->read(['since_hours' => $hours, 'items' => $items])['items'], 'title');
            $this->assertSame(['8000 hours ago'], $titles, $hours);
        }
    }

    public function test_an_argument_that_is_not_a_string_is_read_as_missing()
    {
        $this->feeds();
        Http::fake(['hn.test/*' => fn () => Http::response($this->rss([
            ['Fresh', 'https://e.test/f', 'Fri, 04 Dec 2026 07:00:00 +0000'],
            ['Old', 'https://e.test/o', 'Thu, 03 Dec 2026 07:00:00 +0000'],
        ]))]);

        $answer = $this->read(['feeds' => 'hn', 'items' => ['a'], 'limit' => ['1'], 'since_hours' => ['1']]);

        $this->assertSame(['Fresh'], array_column($answer['items'], 'title'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Name at least one feed.');

        (new ReadFeed)->handle(new Request(['feeds' => ['hn'], 'items' => ['a']]));
    }

    public function test_a_body_that_decodes_past_2_mb_is_refused_as_it_is_written_and_never_held()
    {
        $this->feeds();
        $held = 0;
        Http::fake([
            // As cURL does with a gzip body: it writes the decoded bytes, a chunk at a time, into the sink.
            'verge.test/*' => function ($request, array $options) use (&$held) {
                foreach (range(1, 48) as $chunk) {
                    $options['sink']->write(str_repeat('a', 65536));
                    $held = $options['sink']->getSize();
                }

                return Http::response($this->fixture('atom.xml'));
            },
            'hn.test/*' => Http::response($this->fixture('rss.xml')),
        ]);

        $answer = $this->read(['feeds' => 'verge-ai,hn']);

        $this->assertSame(['verge-ai: the feed is larger than 2 MB.'], $answer['problems']);
        $this->assertSame(2097152, $held);
        $this->assertCount(2, $answer['items']);
    }

    public function test_limit_and_since_hours_take_an_int_or_a_float_from_a_model_as_a_number()
    {
        $items = json_encode(array_map(fn (int $minutes) => [
            'title' => "{$minutes} minutes ago", 'link' => "https://e.test/{$minutes}",
            'published' => Carbon::now()->subMinutes($minutes)->toIso8601String(),
        ], [30, 80, 100, 200]));
        $titles = fn (array $arguments) => array_column($this->read($arguments + ['items' => $items])['items'], 'title');

        $this->assertSame(['30 minutes ago'], $titles(['limit' => 1]));
        $this->assertSame(['30 minutes ago', '80 minutes ago'], $titles(['since_hours' => 1.5]));
        $this->assertSame(['30 minutes ago'], $titles(['since_hours' => 1, 'limit' => 2.0]));
        $this->assertCount(4, $titles(['limit' => true, 'since_hours' => false]));
        $this->assertCount(4, $titles(['limit' => 1e308]));
    }

    public function test_the_package_requires_curl_for_the_whole_10_seconds_and_simplexml_for_the_feeds()
    {
        $require = json_decode(file_get_contents(__DIR__.'/../../composer.json'), true)['require'];

        // Guzzle bounds the whole transfer, headers included, by "timeout" only with cURL.
        $this->assertArrayHasKey('ext-curl', $require);
        $this->assertArrayHasKey('ext-simplexml', $require);
    }

    public function test_each_answer_of_a_redirect_starts_the_body_and_its_2_mb_again()
    {
        $this->feeds();
        Http::fake(['verge.test/*' => function ($request, array $options) {
            // As Guzzle does across a redirect: the 301's body and then the feed's, into the same sink, each after its
            // headers are read.
            $options['on_headers'](new Response(301));
            $options['sink']->write(str_repeat('<p>Moved</p>', 150000));
            $options['on_headers'](new Response(200));
            $options['sink']->write(str_repeat('a', 2000000));

            return Http::response($this->fixture('atom.xml'));
        }]);

        $this->assertSame([], $this->read(['feeds' => 'verge-ai'])['problems']);
    }
}
