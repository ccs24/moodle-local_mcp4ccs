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
 * HTML to Markdown for reading.
 *
 * @package   local_mcp4ccs
 * @copyright 2026 Customer Centric Selling Poland sp. z o.o. {@link https://customercentric.pl}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_mcp4ccs\local;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Converts the HTML of a page to Markdown for a model to read. Moodle has only the opposite direction
 * (markdown_to_html()), so this is a small converter limited to: headings, paragraphs, line breaks, lists (nested,
 * numbered), bold, italic, tables, links and images (as their alt text). Wiki links written as [[Title]] are text and
 * stay as they are; a callback may turn an HTML link into [[Title]]. Everything else becomes plain text.
 *
 * The output is for reading only: Markdown characters inside the text are not escaped.
 */
final class markdown {
    /** @var string[] Elements whose content is dropped. */
    private const SKIP = ['script', 'style', 'head', 'title', 'noscript', 'template', 'iframe', 'object', 'svg'];

    /** @var string[] Block elements: their content starts a new block. */
    private const BLOCKS = ['p', 'div', 'section', 'article', 'header', 'footer', 'aside', 'main', 'nav', 'figure',
        'figcaption', 'blockquote', 'pre', 'address', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol',
        'table', 'hr', 'details', 'summary', 'center', 'form', 'fieldset'];

    /** @var callable|null fn(string $href, string $text): ?string returns a wiki title for an internal link. */
    private $linkmapper;

    /**
     * Constructor.
     *
     * @param callable|null $linkmapper Maps an HTML link to a wiki page title, or null for an ordinary link.
     */
    private function __construct(?callable $linkmapper) {
        $this->linkmapper = $linkmapper;
    }

    /**
     * Markdown of an HTML fragment.
     *
     * @param string $html HTML.
     * @param callable|null $linkmapper fn(string $href, string $text): ?string, wiki title for internal links.
     * @return string
     */
    public static function from_html(string $html, ?callable $linkmapper = null): string {
        if (trim($html) === '') {
            return '';
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"?><html><body>' . $html . '</body></html>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $body = $doc->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }
        return self::tidy((new self($linkmapper))->blocks($body));
    }

    /**
     * Blocks of a container, separated by blank lines.
     *
     * @param DOMNode $node Container.
     * @return string
     */
    private function blocks(DOMNode $node): string {
        $out = [];
        $inline = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->nodeName), self::BLOCKS, true)) {
                if (trim($inline) !== '') {
                    $out[] = self::line($inline);
                }
                $inline = '';
                $block = $this->block($child);
                if (trim($block) !== '') {
                    $out[] = $block;
                }
            } else {
                $inline .= $this->inline($child);
            }
        }
        if (trim($inline) !== '') {
            $out[] = self::line($inline);
        }
        return implode("\n\n", $out);
    }

    /**
     * One block element.
     *
     * @param DOMElement $el Element.
     * @return string
     */
    private function block(DOMElement $el): string {
        $tag = strtolower($el->nodeName);
        if (preg_match('/^h([1-6])$/', $tag, $m)) {
            $text = self::line($this->inline_children($el));
            return $text === '' ? '' : str_repeat('#', (int)$m[1]) . ' ' . $text;
        }
        switch ($tag) {
            case 'ul':
            case 'ol':
                return implode("\n", $this->list_lines($el));
            case 'table':
                return $this->table($el);
            case 'hr':
                return '---';
            case 'pre':
                return trim($el->textContent, "\n");
            case 'blockquote':
                $inner = $this->blocks($el);
                return $inner === '' ? '' : preg_replace('/^/m', '> ', $inner);
            default:
                return $this->blocks($el);
        }
    }

    /**
     * Lines of a list, nested lists indented under their item.
     *
     * @param DOMElement $list ul or ol.
     * @return string[]
     */
    private function list_lines(DOMElement $list): array {
        $ordered = strtolower($list->nodeName) === 'ol';
        $number = $ordered && $list->hasAttribute('start') ? (int)$list->getAttribute('start') : 1;
        $lines = [];
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            if (in_array(strtolower($item->nodeName), ['ul', 'ol'], true)) {
                // A list directly inside a list (invalid but common): nest it under the previous item.
                foreach ($this->list_lines($item) as $line) {
                    $lines[] = '  ' . $line;
                }
                continue;
            }
            $marker = $ordered ? ($number++) . '.' : '-';
            $indent = str_repeat(' ', strlen($marker) + 1);
            $text = '';
            $nested = [];
            foreach ($item->childNodes as $child) {
                $name = $child instanceof DOMElement ? strtolower($child->nodeName) : '';
                if ($name === 'ul' || $name === 'ol') {
                    $nested = array_merge($nested, $this->list_lines($child));
                } else if ($name !== '' && in_array($name, self::BLOCKS, true)) {
                    $text .= ' ' . str_replace("\n", ' ', $this->block($child)) . ' ';
                } else {
                    $text .= $this->inline($child);
                }
            }
            $lines[] = $marker . ' ' . self::line($text);
            foreach ($nested as $line) {
                $lines[] = $indent . $line;
            }
        }
        return $lines;
    }

    /**
     * Markdown table; the first row is the header.
     *
     * @param DOMElement $table Table.
     * @return string
     */
    private function table(DOMElement $table): string {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                    $text = self::line(str_replace("\n", ' ', $this->cell($cell)));
                    $cells[] = str_replace('|', '\|', $text);
                }
            }
            if ($cells) {
                $rows[] = $cells;
            }
        }
        if (!$rows) {
            return '';
        }
        $width = max(array_map('count', $rows));
        $out = [];
        foreach ($rows as $i => $cells) {
            $cells = array_pad($cells, $width, '');
            $out[] = '| ' . implode(' | ', $cells) . ' |';
            if ($i === 0) {
                $out[] = '|' . str_repeat(' --- |', $width);
            }
        }
        return implode("\n", $out);
    }

    /**
     * Text of a table cell, blocks joined by spaces.
     *
     * @param DOMElement $cell Cell.
     * @return string
     */
    private function cell(DOMElement $cell): string {
        $text = '';
        foreach ($cell->childNodes as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->nodeName), self::BLOCKS, true)) {
                $text .= ' ' . $this->block($child) . ' ';
            } else {
                $text .= $this->inline($child);
            }
        }
        return $text;
    }

    /**
     * Inline content of the children of an element.
     *
     * @param DOMNode $node Element.
     * @return string
     */
    private function inline_children(DOMNode $node): string {
        $text = '';
        foreach ($node->childNodes as $child) {
            $text .= $this->inline($child);
        }
        return $text;
    }

    /**
     * Inline Markdown of a node.
     *
     * @param DOMNode $node Node.
     * @return string
     */
    private function inline(DOMNode $node): string {
        if ($node instanceof DOMText) {
            return preg_replace('/\s+/u', ' ', $node->nodeValue);
        }
        if (!$node instanceof DOMElement) {
            return '';
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, self::SKIP, true)) {
            return '';
        }
        switch ($tag) {
            case 'br':
                return "\n";
            case 'img':
                $alt = trim((string)$node->getAttribute('alt'));
                return $alt;
            case 'strong':
            case 'b':
                return self::wrap($this->inline_children($node), '**');
            case 'em':
            case 'i':
                return self::wrap($this->inline_children($node), '*');
            case 'a':
                return $this->link($node);
            default:
                if (in_array($tag, self::BLOCKS, true)) {
                    return ' ' . str_replace("\n", ' ', $this->block($node)) . ' ';
                }
                return $this->inline_children($node);
        }
    }

    /**
     * A link: [[Title]] for a wiki page, [text](url) for a web link, text otherwise.
     *
     * @param DOMElement $a Link.
     * @return string
     */
    private function link(DOMElement $a): string {
        $text = $this->inline_children($a);
        $label = trim(preg_replace('/\s+/u', ' ', $text));
        $href = trim((string)$a->getAttribute('href'));
        if ($href !== '' && $this->linkmapper && ($title = ($this->linkmapper)($href, $label)) !== null) {
            return '[[' . $title . ($label !== '' && $label !== $title ? '|' . $label : '') . ']]';
        }
        if (preg_match('~^(https?://|mailto:)~i', $href)) {
            if ($label === '' || $label === $href) {
                return '<' . $href . '>';
            }
            return '[' . $label . '](' . str_replace([' ', ')'], ['%20', '%29'], $href) . ')';
        }
        return $text;
    }

    /**
     * Emphasis around trimmed text, keeping the spaces outside the markers.
     *
     * @param string $text Text.
     * @param string $marker ** or *.
     * @return string
     */
    private static function wrap(string $text, string $marker): string {
        if (trim($text) === '') {
            return $text;
        }
        preg_match('/^(\s*)(.*?)(\s*)$/su', $text, $m);
        return $m[1] . $marker . $m[2] . $marker . $m[3];
    }

    /**
     * One paragraph: spaces collapsed, explicit line breaks kept.
     *
     * @param string $text Text.
     * @return string
     */
    private static function line(string $text): string {
        $lines = array_map(fn($l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l)), explode("\n", $text));
        return trim(implode("\n", $lines));
    }

    /**
     * Final clean-up: at most one blank line between blocks.
     *
     * @param string $text Markdown.
     * @return string
     */
    private static function tidy(string $text): string {
        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
