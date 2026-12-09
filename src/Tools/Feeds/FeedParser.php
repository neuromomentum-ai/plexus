<?php

namespace NeuroMomentum\Plexus\Tools\Feeds;

use Illuminate\Support\Carbon;
use SimpleXMLElement;
use Throwable;

/** Reads the bytes of one RSS 2.0 or Atom 1.0 feed into plain items; nothing outside the bytes is ever fetched. */
class FeedParser
{
    private const ATOM = 'http://www.w3.org/2005/Atom';

    private const SUMMARY_LENGTH = 600;

    /** The most of a field's raw text that is ever read: no regex runs over more. */
    private const MAX_FIELD_BYTES = 100000;

    /** The HTML elements whose tags are stripped, in any case; any other "<…>" is text, as "Vec<T>" is. */
    private const ELEMENTS = 'a|abbr|address|article|aside|audio|b|big|blockquote|body|br|button|caption|center|cite'
        .'|code|col|colgroup|dd|del|details|dfn|div|dl|dt|em|embed|figcaption|figure|font|footer|form|h[1-6]|head'
        .'|header|hr|html|i|iframe|img|input|ins|kbd|label|li|link|main|mark|meta|nav|noscript|object|ol|p|picture'
        .'|pre|q|s|samp|script|section|small|source|span|strike|strong|style|sub|summary|sup|table|tbody|td|tfoot|th'
        .'|thead|time|tr|tt|u|ul|var|video|wbr';

    /**
     * The items of the feed in its own order, each with the feed's name. An item with no title, or no link that is
     * an absolute http or https address, is left out. Throws NotAFeed when the bytes are not XML or not RSS 2.0 /
     * Atom 1.0.
     *
     * @return list<array{feed: string, title: string, link: string, published: ?string, summary: string}>
     */
    public static function parse(string $xml, string $feed): array
    {
        $previous = libxml_use_internal_errors(true);

        try {
            $root = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($root === false) {
            throw new NotAFeed('The bytes are not well-formed XML.');
        }

        $items = [];

        if ($root->getName() === 'rss') {
            foreach ($root->channel->item ?? [] as $item) {
                $items[] = self::item($feed, (string) $item->title, (string) $item->link, (string) $item->pubDate, (string) $item->description);
            }
        } elseif ($root->getName() === 'feed' && in_array(self::ATOM, $root->getNamespaces(), true)) {
            foreach ($root->children(self::ATOM)->entry as $entry) {
                $entry = $entry->children(self::ATOM);
                $summary = (string) $entry->summary !== '' ? (string) $entry->summary : (string) $entry->content;
                $published = (string) $entry->published !== '' ? (string) $entry->published : (string) $entry->updated;
                $items[] = self::item($feed, (string) $entry->title, self::alternate($entry), $published, $summary);
            }
        } else {
            throw new NotAFeed('The XML is neither an RSS 2.0 nor an Atom 1.0 feed.');
        }

        return array_values(array_filter($items));
    }

    /** Markup stripped, entities decoded, whitespace folded to single spaces, cut at 600 characters. */
    public static function text(?string $html): string
    {
        // Twice: feeds often escape their markup again, so "&amp;nbsp;" arrives as the text "&nbsp;" and
        // "&amp;lt;p&amp;gt;" as "&lt;p&gt;", which the first decoding turns into a tag the second strip takes out.
        $text = html_entity_decode(self::strip(self::cut((string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = html_entity_decode(self::strip($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = self::replace('/[\s\x{00A0}]+/u', ' ', $text);

        return mb_substr(trim($text), 0, self::SUMMARY_LENGTH);
    }

    /**
     * The tags of known HTML elements and comments taken out, and a script or a style with its contents. A script, a
     * style or a comment never closed runs to the end of the text, and a tag's attributes stop at the next "<", so each
     * pattern reads the text once, however many openers it holds.
     */
    private static function strip(string $html): string
    {
        $html = self::replace('~<(script|style)\b[^<>]*+>.*?(?:</\1\s*>|\z)~is', '', $html);
        $html = self::replace('~<!--.*?(?:-->|\z)~s', '', $html);

        return self::replace('~</?(?:'.self::ELEMENTS.')(?=[\s/>])[^<>]*+>~i', '', $html);
    }

    /** The first 100 000 bytes of a field, cut on a UTF-8 character boundary. */
    private static function cut(string $text): string
    {
        return strlen($text) > self::MAX_FIELD_BYTES ? mb_strcut($text, 0, self::MAX_FIELD_BYTES, 'UTF-8') : $text;
    }

    /** preg_replace, or the subject as it was when the pattern fails: a failure never empties a field. */
    private static function replace(string $pattern, string $replacement, string $subject): string
    {
        return preg_replace($pattern, $replacement, $subject) ?? $subject;
    }

    /**
     * A date as ISO 8601 in UTC (one with no timezone is read as UTC), or null when it is empty or cannot be read, when
     * its year is outside 1970 to 9999, or when it is more than a day after now: a feed's clock error must not put its
     * item first. Never throws.
     */
    public static function date(?string $value): ?string
    {
        $value = trim(self::cut((string) $value));

        // A feed's dates carry a year; a bare word such as "yesterday" is not a date a feed gave.
        if ($value === '' || ! preg_match('/\d{4}/', $value)) {
            return null;
        }

        // The weekday is dropped: it is redundant and some feeds get it wrong, which would shift the date.
        $value = self::replace('/^[A-Za-z]{3,9},\s*/', '', $value);

        try {
            $date = Carbon::parse($value, 'UTC');
        } catch (Throwable) {
            return null;
        }

        // The year read must stand in the value as four digits of their own: "1e2026" is read as 1970.
        if (! preg_match('/(?<!\d)'.$date->format('Y').'(?!\d)/', $value)) {
            return null;
        }

        $date->utc();

        if ($date->year < 1970 || $date->year > 9999 || $date->gt(Carbon::now()->addDay())) {
            return null;
        }

        return $date->toIso8601String();
    }

    /** One item, or null when it lacks a title or a link that is an absolute http or https address. */
    public static function item(string $feed, string $title, string $link, string $published, string $summary): ?array
    {
        $title = self::text($title);
        $link = trim($link);

        if ($title === '' || ! self::isWebAddress($link)) {
            return null;
        }

        return [
            'feed' => $feed,
            'title' => $title,
            'link' => $link,
            'published' => self::date($published),
            'summary' => self::text($summary),
        ];
    }

    /** Whether the link is an absolute http or https address with a host: "javascript:" and relative links are not. */
    private static function isWebAddress(string $link): bool
    {
        $parts = parse_url($link);

        return is_array($parts)
            && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            && ($parts['host'] ?? '') !== '';
    }

    /** The href of the entry's link whose rel is "alternate" or absent. */
    private static function alternate(SimpleXMLElement $entry): string
    {
        foreach ($entry->link as $link) {
            // The attributes are asked of the element itself: through the namespaced view they read empty.
            $attributes = $link->attributes();
            $rel = (string) $attributes['rel'];

            if ($rel === '' || $rel === 'alternate') {
                return (string) $attributes['href'];
            }
        }

        return '';
    }
}
