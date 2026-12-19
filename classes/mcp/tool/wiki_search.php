<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Tool mcp4ccs_wiki_search.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\mcp\tool;

use context;
use context_module;
use core_text;
use local_mcp\read\tool\base_tool;
use local_mcp\security\authenticated_identity;
use local_mcp4ccs\local\content_access;
use local_mcp4ccs\local\wiki_pages;

/**
 * Finds wiki pages by words in their title and text. Searches the subwikis the user can view, in PHP, without an
 * index: enough for a knowledge base of tens to hundreds of pages. At most MAX_PAGES pages are scanned per call.
 */
final class wiki_search extends base_tool {
    /** @var int Default results. */
    public const DEFAULT_LIMIT = 10;

    /** @var int Maximum results. */
    public const MAX_LIMIT = 30;

    /** @var int Pages scanned per call, in title order per subwiki. */
    public const MAX_PAGES = 500;

    /** @var int Words used from the query. */
    public const MAX_WORDS = 10;

    /** @var int Characters of the fragment around the first hit. */
    public const FRAGMENT = 200;

    /**
     * Tool name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'mcp4ccs_wiki_search';
    }

    /**
     * Tool title.
     *
     * @return string
     */
    public function get_title(): string {
        return 'Course: search wiki pages';
    }

    /**
     * Tool description for the model.
     *
     * @return string
     */
    public function get_description(): string {
        return 'Use to find the wiki pages about a topic: searches page titles and text in the subwikis the user can '
            . 'view. Case and Polish diacritics do not matter, and a word also finds longer words that start with it '
            . '("proces" finds "procesu"). Pages must contain all words; if none does, pages with any word are '
            . 'returned. Results: title, pageid, number of hits and a fragment around the first hit; title hits rank '
            . 'first. ' . wiki_list::METHOD;
    }

    /**
     * Input schema.
     *
     * @return array
     */
    public function get_input_schema(): array {
        return $this->object_schema([
            'cmid' => ['type' => 'integer', 'minimum' => 1],
            'query' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Words to find.'],
            'groupid' => ['type' => 'integer', 'minimum' => 0,
                'description' => 'Only the subwiki of this group (0: the subwiki for all participants).'],
            'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT,
                'description' => 'Results, default ' . self::DEFAULT_LIMIT . '.'],
        ], ['cmid', 'query']);
    }

    /**
     * Capability checked by local_mcp.
     *
     * @return string
     */
    public function get_required_capability(): string {
        return content_access::READ_CAPABILITY;
    }

    /**
     * Activity context.
     *
     * @param array $arguments Arguments.
     * @return context
     */
    public function resolve_context(array $arguments): context {
        return context_module::instance((int)$arguments['cmid'], MUST_EXIST);
    }

    /**
     * Search.
     *
     * @param array $arguments Arguments.
     * @param authenticated_identity $identity Caller.
     * @return array
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $userid = (int)$identity->userid;
        $cm = content_access::require_cm((int)$arguments['cmid'], $userid);
        $wiki = wiki_pages::wiki($cm);
        $words = self::words((string)$arguments['query']);
        if (!$words) {
            throw activity_create_tool::invalid('query', 'The query has no words to search for.');
        }
        $groupid = isset($arguments['groupid']) ? (int)$arguments['groupid'] : null;
        $all = wiki_pages::flatten(wiki_pages::visible_subwikis($cm, $wiki, $userid, $groupid));
        $scanned = array_slice($all, 0, self::MAX_PAGES);
        $versions = wiki_pages::versions(array_column($scanned, 'pageid'));
        $titles = array_column($all, 'rawtitle', 'pageid');

        $matches = [];
        foreach ($scanned as $page) {
            // One line, so that positions found here are positions in the fragment.
            $text = trim(preg_replace('/\s+/u', ' ', wiki_pages::markdown($versions[$page['pageid']] ?? null, $titles)));
            $match = self::match($page['rawtitle'], $text, $words);
            if ($match['found']) {
                $matches[] = $match + ['page' => $page, 'text' => $text];
            }
        }
        $allwords = array_filter($matches, fn(array $m) => count($m['found']) === count($words));
        $mode = 'all';
        if (!$allwords && count($words) > 1) {
            $mode = 'any';
        } else {
            $matches = $allwords;
        }
        usort($matches, fn(array $a, array $b) => [$b['title_hits'] > 0, $b['hits'], $a['page']['title']]
            <=> [$a['title_hits'] > 0, $a['hits'], $b['page']['title']]);

        $results = [];
        foreach (array_slice($matches, 0, (int)($arguments['limit'] ?? self::DEFAULT_LIMIT)) as $match) {
            $results[] = [
                'pageid' => $match['page']['pageid'],
                'title' => $match['page']['title'],
                'group' => $match['page']['group'],
                'hits' => $match['hits'],
                'title_hit' => $match['title_hits'] > 0,
                'fragment' => self::fragment($match['text'], $match['position']),
            ];
        }
        return [
            'cmid' => (int)$cm->id,
            'name' => content_access::name($cm),
            'url' => content_access::url($cm),
            'query_words' => $words,
            'match' => $mode,
            'total_matches' => count($matches),
            'results' => $results,
            'pages_searched' => count($scanned),
            'pages_not_searched' => count($all) - count($scanned),
        ];
    }

    /**
     * Folded words of a query, without repeats.
     *
     * @param string $query Query.
     * @return string[]
     */
    private static function words(string $query): array {
        $words = preg_split('/[^\p{L}\p{N}]+/u', wiki_pages::fold($query), -1, PREG_SPLIT_NO_EMPTY);
        return array_slice(array_values(array_unique($words)), 0, self::MAX_WORDS);
    }

    /**
     * Hits of the words in a title and a text.
     *
     * @param string $title Title.
     * @param string $text Page text.
     * @param string[] $words Folded words.
     * @return array{found: string[], hits: int, title_hits: int, position: int|null}
     */
    private static function match(string $title, string $text, array $words): array {
        $foldedtitle = wiki_pages::fold($title);
        $foldedtext = wiki_pages::fold($text);
        $found = [];
        $hits = 0;
        $titlehits = 0;
        $position = null;
        foreach ($words as $word) {
            $intitle = substr_count($foldedtitle, $word);
            $intext = substr_count($foldedtext, $word);
            if ($intitle + $intext === 0) {
                continue;
            }
            $found[] = $word;
            $hits += $intitle + $intext;
            $titlehits += $intitle;
            if ($intext > 0) {
                $at = core_text::strpos($foldedtext, $word);
                $position = $position === null ? $at : min($position, $at);
            }
        }
        if (core_text::strlen($foldedtext) !== core_text::strlen($text)) {
            // Lower-casing changed the length (rare letters): the position would not match the original text.
            $position = 0;
        }
        return ['found' => $found, 'hits' => $hits, 'title_hits' => $titlehits, 'position' => $position];
    }

    /**
     * About FRAGMENT characters of the text around a position, on one line; the start of the text when the words
     * are only in the title.
     *
     * @param string $text Text on one line.
     * @param int|null $position Position of the first hit.
     * @return string
     */
    private static function fragment(string $text, ?int $position): string {
        $length = core_text::strlen($text);
        $start = $position === null ? 0 : max(0, $position - intdiv(self::FRAGMENT, 3));
        if ($start > 0 && ($space = core_text::strpos($text, ' ', $start)) !== false && $space < $position) {
            $start = $space + 1;
        }
        $fragment = core_text::substr($text, $start, self::FRAGMENT);
        $end = $start + core_text::strlen($fragment);
        if ($end < $length && ($space = core_text::strrpos($fragment, ' ')) !== false && $space > self::FRAGMENT / 2) {
            $fragment = core_text::substr($fragment, 0, $space);
        }
        return ($start > 0 ? '…' : '') . trim($fragment) . ($end < $length ? '…' : '');
    }
}
