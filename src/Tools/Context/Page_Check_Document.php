<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The H1s, links and body text of one HTML document, read in a single pass of
 * WordPress's own HTML parser (issue #1886). No script runs and nothing is
 * fetched; the document is untrusted data and is only ever compared.
 *
 * Left out of the text: the head, scripts, styles, templates, noscript
 * fallbacks, form field contents, and the title and description of an SVG.
 * Text hidden with CSS is still in the HTML, so it counts; text a script adds
 * later is not, so it does not.
 *
 * $complete is false when the parser gave up part way (markup it does not
 * support, nesting too deep, a document that ends inside a tag). What was read
 * up to there is really on the page, but nothing can be said about the rest.
 */
final class Page_Check_Document
{
    /** Elements whose contents are not page text. Foreign STYLE and SCRIPT hold ordinary text nodes. */
    private const SKIPPED = ['HEAD', 'TEMPLATE', 'NOSCRIPT', 'SCRIPT', 'STYLE', 'TITLE', 'DESC', 'METADATA'];

    /** Elements that start a new line of text. Anything else is inline. */
    private const BLOCKS = [
        'ADDRESS', 'ARTICLE', 'ASIDE', 'BLOCKQUOTE', 'BODY', 'CAPTION', 'CENTER', 'DD', 'DETAILS', 'DIALOG', 'DIV',
        'DL', 'DT', 'FIELDSET', 'FIGCAPTION', 'FIGURE', 'FOOTER', 'FORM', 'H1', 'H2', 'H3', 'H4', 'H5', 'H6', 'HEADER',
        'HGROUP', 'HR', 'LEGEND', 'LI', 'MAIN', 'MENU', 'NAV', 'OL', 'OPTGROUP', 'OPTION', 'P', 'PRE', 'SEARCH',
        'SECTION', 'SUMMARY', 'TABLE', 'TBODY', 'TD', 'TFOOT', 'TH', 'THEAD', 'TR', 'UL',
    ];

    /** Open elements the parser must still have room for; WordPress 6.9 throws at its limit. */
    private const DEPTH_MARGIN = 5;

    /**
     * @param list<string>                          $h1s
     * @param list<array{text:string,href:?string}> $links
     * @param string                                $text  Body text, one line per block.
     */
    private function __construct(
        public readonly bool $complete,
        public readonly array $h1s,
        public readonly array $links,
        public readonly string $text
    ) {
    }

    /** Null when this WordPress has no usable parser or the text is not UTF-8. */
    public static function parse(string $html): ?self
    {
        if (! class_exists(\WP_HTML_Processor::class) || 1 !== preg_match('//u', $html)) {
            return null;
        }
        $parser = \WP_HTML_Processor::create_full_parser(self::without_tail($html));
        return $parser instanceof \WP_HTML_Processor ? self::read($parser) : null;
    }

    /**
     * The document without its closing body and html tags when only comments
     * and whitespace follow them. Cache plugins sign pages there, and the
     * parser supports no comment in that place. Any other ending is left for
     * the parser to judge. A comment ends where a browser ends it (also at
     * `--!>`, and `<!-->` is empty), so text after one is never dropped.
     */
    private static function without_tail(string $html): string
    {
        $at = strripos($html, '</body');
        $at = false === $at ? strripos($html, '</html') : $at;
        if (false === $at) {
            return $html;
        }
        $gap = '(?:\s++|<!--(?!-?>)(?:(?!--!?>).)*+-->)*+';
        return 1 === preg_match("~\\A(?:</body\\s*+>$gap)?+(?:</html\\s*+>$gap)?+\\z~is", substr($html, $at)) ? substr($html, 0, $at) : $html;
    }

    /** Whitespace, including no-break spaces, collapsed to single spaces; null for invalid UTF-8. */
    public static function normalise(string $text): ?string
    {
        $text = preg_replace('/[\s\x{0085}\x{00A0}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text);
        return null === $text ? null : trim($text, ' ');
    }

    private static function read(\WP_HTML_Processor $parser): self
    {
        $blocks   = array_fill_keys(self::BLOCKS, true);
        $skipped  = array_fill_keys(self::SKIPPED, true);
        $h1s      = [];
        $links    = [];
        $lines    = [];
        $line     = '';
        $skip     = null;
        $h1       = null;
        $link     = null;
        $complete = true;

        try {
            while ($parser->next_token()) {
                $depth = $parser->get_current_depth();
                if ($depth > \WP_HTML_Processor::MAX_BOOKMARKS - self::DEPTH_MARGIN) {
                    $complete = false;
                    break;
                }

                // An element is over once the parser is shallower than it was inside it.
                if (null !== $skip) {
                    if ($depth >= $skip) {
                        continue;
                    }
                    $skip = null;
                }
                if (null !== $h1 && $depth < $h1['depth']) {
                    $h1s[] = (string) self::normalise($h1['text']);
                    $h1    = null;
                }
                if (null !== $link && $depth < $link['depth']) {
                    $links[] = ['text' => (string) self::normalise($link['text']), 'href' => $link['href']];
                    $link    = null;
                }

                $name = (string) $parser->get_token_name();
                $add  = '';
                if ('#text' === $name) {
                    // Whitespace is collapsed here so a raw newline is not taken for a block boundary.
                    $add = (string) preg_replace('/\s+/u', ' ', $parser->get_modifiable_text());
                } elseif ('#tag' === $parser->get_token_type()) {
                    $opens = ! $parser->is_tag_closer() && true === $parser->expects_closer();
                    if ($opens && isset($skipped[ $name ])) {
                        $skip = $depth;
                        continue;
                    }
                    if (isset($blocks[ $name ])) {
                        $lines[] = $line;
                        $line    = '';
                        // Inside a heading or link a block boundary still separates words.
                        if (null !== $h1) {
                            $h1['text'] .= ' ';
                        }
                        if (null !== $link) {
                            $link['text'] .= ' ';
                        }
                    } elseif ('BR' === $name) {
                        $add = ' ';
                    }
                    if ($opens && 'H1' === $name && null === $h1) {
                        $h1 = ['depth' => $depth, 'text' => ''];
                    }
                    if ($opens && 'A' === $name && null === $link) {
                        $href = $parser->get_attribute('href');
                        $link = ['depth' => $depth, 'text' => '', 'href' => is_string($href) ? $href : null];
                    }
                }

                $line .= $add;
                if (null !== $h1) {
                    $h1['text'] .= $add;
                }
                if (null !== $link) {
                    $link['text'] .= $add;
                }
            }
            $complete = $complete && null === $parser->get_last_error() && ! $parser->paused_at_incomplete_token();
        } catch (\Throwable) {
            // The parser throws when it runs out of room; what it read so far still stands.
            $complete = false;
        }

        $lines[] = $line;
        $lines   = array_filter(array_map(static fn(string $l): string => (string) self::normalise($l), $lines), static fn(string $l): bool => '' !== $l);
        return new self($complete, $h1s, $links, implode("\n", $lines));
    }
}
