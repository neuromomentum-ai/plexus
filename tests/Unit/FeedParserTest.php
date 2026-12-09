<?php

namespace NeuroMomentum\Plexus\Tests\Unit;

use Illuminate\Support\Carbon;
use NeuroMomentum\Plexus\Tests\TestCase;
use NeuroMomentum\Plexus\Tools\Feeds\FeedParser;
use NeuroMomentum\Plexus\Tools\Feeds\NotAFeed;

class FeedParserTest extends TestCase
{
    private function fixture(string $name): string
    {
        return file_get_contents(__DIR__.'/../fixtures/feeds/'.$name);
    }

    /** An RSS document holding one item with the given pubDate, or none when null. */
    private function rssWithDate(?string $date): string
    {
        $pub = $date === null ? '' : "<pubDate>{$date}</pubDate>";

        return "<rss version=\"2.0\"><channel><item><title>T</title><link>https://example.com/t</link>{$pub}</item></channel></rss>";
    }

    public function test_an_rss_feed_gives_its_items_in_order()
    {
        $items = FeedParser::parse($this->fixture('rss.xml'), 'hn');

        $this->assertCount(2, $items);
        $this->assertSame([
            'feed' => 'hn',
            'title' => 'First story',
            'link' => 'https://example.com/first',
            'published' => '2026-12-05T07:00:00+00:00',
            'summary' => 'The first summary.',
        ], $items[0]);
        $this->assertSame('Second story', $items[1]['title']);
    }

    public function test_an_atom_feed_reads_published_or_else_updated_and_its_alternate_link()
    {
        $items = FeedParser::parse($this->fixture('atom.xml'), 'blog');

        $this->assertCount(2, $items);
        $this->assertSame('https://example.com/entries/1', $items[0]['link']);
        $this->assertSame('2026-12-05T07:00:00+00:00', $items[0]['published']);
        $this->assertSame('A short summary.', $items[0]['summary']);
        $this->assertSame('https://example.com/entries/2', $items[1]['link']);
        $this->assertSame('2026-12-04T10:30:00+00:00', $items[1]['published']);
        $this->assertSame('Some content.', $items[1]['summary']);
    }

    public function test_a_summary_is_plain_text_decoded_folded_and_cut_at_600_characters()
    {
        $xml = '<rss version="2.0"><channel><item><title>T</title><link>https://example.com/t</link>'
            .'<description><![CDATA[<p>Labas&amp;nbsp;<b>pasauli</b>&#8217;</p>'."\n\n  ".str_repeat('ž', 700).']]></description>'
            .'</item></channel></rss>';

        $summary = FeedParser::parse($xml, 'f')[0]['summary'];

        $this->assertStringNotContainsString('<', $summary);
        $this->assertStringNotContainsString('nbsp', $summary);
        $this->assertStringStartsWith('Labas pasauli’ ', $summary);
        $this->assertStringNotContainsString('  ', $summary);
        $this->assertSame(600, mb_strlen($summary));
        $this->assertTrue(mb_check_encoding($summary, 'UTF-8'));
    }

    public function test_a_feed_declared_in_latin1_reads_its_characters_right()
    {
        $items = FeedParser::parse($this->fixture('latin1.xml'), 'f');

        $this->assertSame('Café', $items[0]['title']);
    }

    public function test_a_date_that_cannot_be_read_is_null_and_gmt_is_utc()
    {
        $this->assertNull(FeedParser::parse($this->rssWithDate('yesterday'), 'f')[0]['published']);
        $this->assertNull(FeedParser::parse($this->rssWithDate(null), 'f')[0]['published']);
        $this->assertSame(
            '2026-12-05T07:00:00+00:00',
            FeedParser::parse($this->rssWithDate('Thu, 05 Dec 2026 07:00:00 GMT'), 'f')[0]['published'],
        );
    }

    public function test_an_item_without_a_link_or_a_title_is_left_out()
    {
        $xml = '<rss version="2.0"><channel>'
            .'<item><title>No link</title></item>'
            .'<item><link>https://example.com/no-title</link></item>'
            .'<item><title>Whole</title><link>https://example.com/whole</link></item>'
            .'</channel></rss>';

        $items = FeedParser::parse($xml, 'f');

        $this->assertCount(1, $items);
        $this->assertSame('Whole', $items[0]['title']);
    }

    public function test_html_or_broken_xml_or_another_kind_of_xml_is_not_a_feed()
    {
        foreach (['<html><body><p>Hi</p></body></html>', '<rss><channel><item><title>x', '<svg/>'] as $bytes) {
            try {
                FeedParser::parse($bytes, 'f');
                $this->fail("Not a feed, yet it was read: {$bytes}");
            } catch (NotAFeed $e) {
                $this->assertInstanceOf(\RuntimeException::class, $e);
            }
        }
    }

    public function test_an_external_entity_is_never_read()
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/hostname">]>'
            .'<rss version="2.0"><channel><item><title>&x;</title><link>https://example.com/x</link></item></channel></rss>';

        $items = FeedParser::parse($xml, 'f');

        $this->assertIsArray($items);
        $hostname = trim((string) @file_get_contents('/etc/hostname'));
        foreach ($items as $item) {
            $this->assertStringNotContainsString($hostname, $item['title']);
        }
    }

    public function test_a_description_escaped_twice_gives_its_text_with_no_tag()
    {
        $xml = '<rss version="2.0"><channel><item><title>T</title><link>https://example.com/t</link>'
            .'<description>&amp;lt;p&amp;gt;Hi&amp;lt;/p&amp;gt;</description></item></channel></rss>';

        $this->assertSame('Hi', FeedParser::parse($xml, 'x')[0]['summary']);
    }

    public function test_a_date_with_no_timezone_is_read_as_utc_whatever_the_apps_timezone()
    {
        $was = date_default_timezone_get();
        date_default_timezone_set('Europe/Vilnius');

        try {
            $this->assertSame('2026-12-05T07:00:00+00:00', FeedParser::date('2026-12-05 07:00:00'));
        } finally {
            date_default_timezone_set($was);
        }
    }

    public function test_a_date_outside_the_years_1970_to_9999_or_more_than_a_day_ahead_is_null()
    {
        Carbon::setTestNow('2026-12-05 08:00:00');

        try {
            foreach (['9999-12-31T23:59:59-14:00', '2026-12-05 +8000 years', '1e2026', '@99999999999999', '1969-12-31T23:59:59Z', '2026-12-06T08:00:01Z'] as $value) {
                $this->assertNull(FeedParser::date($value), $value);
            }
            $this->assertSame('2026-12-06T08:00:00+00:00', FeedParser::date('2026-12-06T08:00:00Z'));
            $this->assertSame('1970-01-01T00:00:00+00:00', FeedParser::date('1970-01-01T00:00:00Z'));
            $this->assertSame('2025-12-31T23:00:00+00:00', FeedParser::date('2026-01-01T01:00:00+02:00'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_an_item_whose_link_is_not_an_absolute_http_or_https_address_is_left_out()
    {
        $rss = '<rss version="2.0"><channel>'
            .'<item><title>Script</title><link>javascript:alert(1)</link></item>'
            .'<item><title>Mail</title><link>mailto:a@example.com</link></item>'
            .'<item><title>Relative</title><link>/stories/1</link></item>'
            .'<item><title>No host</title><link>https:///stories/1</link></item>'
            .'<item><title>Plain</title><link>http://example.com/plain</link></item>'
            .'</channel></rss>';
        $atom = '<feed xmlns="http://www.w3.org/2005/Atom">'
            .'<entry><title>Relative</title><link href="/entries/3"/></entry>'
            .'<entry><title>Absolute</title><link href="https://example.com/entries/4"/></entry>'
            .'</feed>';

        $this->assertSame(['Plain'], array_column(FeedParser::parse($rss, 'f'), 'title'));
        $this->assertSame(['Absolute'], array_column(FeedParser::parse($atom, 'f'), 'title'));
    }

    public function test_only_tags_of_known_html_elements_are_stripped_and_a_script_goes_with_its_contents()
    {
        $item = fn (string $title, string $description) => FeedParser::parse(
            '<rss version="2.0"><channel><item><title>'.$title.'</title><link>https://example.com/t</link>'
            .'<description>'.$description.'</description></item></channel></rss>',
            'f',
        )[0];

        $this->assertSame("Rust's Vec<T> and Option<T>", $item("Rust's Vec&lt;T&gt; and Option&lt;T&gt;", '')['title']);
        $this->assertSame('C++ <vector> explained', $item('C++ &amp;lt;vector&amp;gt; explained', '')['title']);

        $summary = $item('T', '<![CDATA[<p>Some <b>bold</b> <A HREF="https://e.test">text</A>.</p><script>alert("x")</script><style>p { color: red }</style><!-- a note --><SCRIPT type="text/javascript">var y = 1;</SCRIPT>]]>')['summary'];
        $this->assertSame('Some bold text.', $summary);

        $this->assertSame('Hi', $item('T', '&amp;lt;p&amp;gt;Hi&amp;lt;/p&amp;gt;&amp;lt;script&amp;gt;alert(1)&amp;lt;/script&amp;gt;')['summary']);
    }

    public function test_a_title_is_cut_at_600_characters_too()
    {
        $xml = '<rss version="2.0"><channel><item><title>'.str_repeat('ž', 700).'</title>'
            .'<link>https://example.com/t</link></item></channel></rss>';

        $this->assertSame(600, mb_strlen(FeedParser::parse($xml, 'f')[0]['title']));
    }

    public function test_many_unclosed_openers_are_stripped_in_well_under_a_second()
    {
        foreach (['<style>', '<script>', '<!--', '<p ', '<style '] as $opener) {
            $started = microtime(true);
            $text = FeedParser::text('Real news '.str_repeat($opener, 80000));
            $seconds = microtime(true) - $started;

            $this->assertLessThan(0.5, $seconds, "{$opener} took {$seconds} s");
            $this->assertStringStartsWith('Real news', $text, $opener);
        }
    }

    public function test_text_before_a_lone_script_or_comment_is_kept_however_long_the_rest()
    {
        $this->assertSame('Real news', FeedParser::text('Real news <script>'.str_repeat('x', 1100000)));
        $this->assertSame('Real news', FeedParser::text('Real news <!--'.str_repeat('x', 1100000)));
    }

    public function test_a_field_over_100000_bytes_is_cut_on_a_character_boundary()
    {
        $text = FeedParser::text('a'.str_repeat('ž', 60000));

        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
        $this->assertSame(600, mb_strlen($text));

        // What follows the first 100 000 bytes is never read: here, the end of the script and the text after it.
        $this->assertSame('', FeedParser::text('<script>'.str_repeat('x', 100000).'</script>Tail'));
    }
}
