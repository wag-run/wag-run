<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;
use SimpleXMLElement;
use Throwable;

/**
 * Reads the entries of an RSS 2.0, RSS 1.0, RSS 0.91, or Atom feed, by
 * element name whatever the namespace.
 *
 * External entities are never loaded. A feed that declares entities of its
 * own, or a DOCTYPE with an internal subset, is refused, so it can't expand
 * one entity into millions. A plain DOCTYPE, as RSS 0.91 feeds have, is fine.
 */
class FeedReader
{
    /**
     * The most characters of an entry's summary that are kept.
     */
    public const MAX_SUMMARY = 10_000;

    /**
     * The feed's entries in the order it lists them, each with its ID: its
     * guid or id, or else its link. Entries with neither are skipped, but
     * count in the total.
     *
     * @return array{entries: list<array{id: string, title: string, link: string, summary: string, author: string, published_at: string|null}>, total: int}
     *
     * @throws RuntimeException when the body isn't a feed
     */
    public function read(string $body): array
    {
        $entries = [];
        $found = $this->parse($body);

        foreach ($found as $entry) {
            $link = $this->link($entry);
            $id = $this->text($entry, 'guid', 'id') ?: $link;

            if ($id === '') {
                continue;
            }

            $entries[] = [
                'id' => $id,
                'title' => $this->text($entry, 'title'),
                'link' => $link,
                'summary' => $this->summary($entry),
                'author' => $this->author($entry),
                'published_at' => $this->date($this->text($entry, 'pubDate', 'published', 'updated', 'date')),
            ];
        }

        return ['entries' => $entries, 'total' => count($found)];
    }

    /**
     * @return list<SimpleXMLElement>
     *
     * @throws RuntimeException when the body isn't a feed
     */
    protected function parse(string $body): array
    {
        if (preg_match('/<!ENTITY|<!DOCTYPE[^>\[]*\[/i', $body)) {
            throw new RuntimeException(__('nodes.feed_trigger.declares_entities'));
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
            $entries = $xml === false ? false : $xml->xpath('//*[local-name()="item" or local-name()="entry"]');
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if ($xml === false || ! in_array(strtolower($xml->getName()), ['rss', 'feed', 'rdf'], true)) {
            throw new RuntimeException(__('nodes.feed_trigger.not_a_feed'));
        }

        return array_values($entries ?: []);
    }

    protected function child(SimpleXMLElement $parent, string ...$names): ?SimpleXMLElement
    {
        foreach ($names as $name) {
            $found = $parent->xpath('*[local-name()="'.$name.'"]');

            if ($found) {
                return $found[0];
            }
        }

        return null;
    }

    protected function text(SimpleXMLElement $parent, string ...$names): string
    {
        return trim((string) $this->child($parent, ...$names));
    }

    /**
     * An Atom entry's alternate link, or an RSS item's link text.
     */
    protected function link(SimpleXMLElement $entry): string
    {
        $links = $entry->xpath('*[local-name()="link"]') ?: [];

        foreach ($links as $link) {
            $rel = (string) $link['rel'];

            if (trim((string) $link['href']) !== '' && ($rel === '' || $rel === 'alternate')) {
                return trim((string) $link['href']);
            }
        }

        foreach ($links as $link) {
            if (trim((string) $link) !== '') {
                return trim((string) $link);
            }
        }

        return trim((string) ($links[0]['href'] ?? ''));
    }

    protected function author(SimpleXMLElement $entry): string
    {
        $author = $this->child($entry, 'author', 'creator');

        return $author === null ? '' : ($this->text($author, 'name') ?: trim((string) $author));
    }

    /**
     * The summary or content as plain text, with its HTML taken out.
     */
    protected function summary(SimpleXMLElement $entry): string
    {
        $text = $this->text($entry, 'summary', 'description', 'content');
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5)));

        return Str::limit($text, self::MAX_SUMMARY, '');
    }

    /**
     * The date in ISO 8601, or as the feed wrote it when it can't be read.
     */
    protected function date(string $value): ?string
    {
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (Throwable) {
            return $value;
        }
    }
}
