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
 * fallbacks, and the title and description of an SVG. A template that is a
 * shadow root, the labels and values of form controls and the document of a
 * srcdoc frame are shown to visitors, so they count as text. Hidden text is
 * still in the HTML, so it counts; text a script adds later is not.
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

    /** srcdoc frames read inside one another; a deeper one leaves the page incomplete. */
    private const MAX_FRAME_DEPTH = 3;

    /** Input types whose value a visitor reads on the page. */
    private const VALUE_SHOWN = ['', 'text', 'search', 'email', 'url', 'tel', 'number', 'submit', 'button', 'reset'];

    /** Input types that show a placeholder while they are empty. */
    private const PLACEHOLDER_SHOWN = ['', 'text', 'search', 'email', 'url', 'tel', 'number', 'password'];

    /**
     * @param list<string>                          $h1s
     * @param list<array{text:string,href:?string}> $links
     * @param string                                $text  Body text, one line per block.
     * @param bool                                  $based A base element decides where relative links go.
     * @param bool                                  $moves A meta refresh sends visitors to another page.
     * @param string                                $charset The encoding a meta element names, or ''.
     */
    private function __construct(
        public readonly bool $complete,
        public readonly array $h1s,
        public readonly array $links,
        public readonly string $text,
        public readonly bool $based,
        public readonly bool $moves,
        public readonly string $charset
    ) {
    }

    /** Null when this WordPress has no usable parser or the text is not UTF-8. */
    public static function parse(string $html): ?self
    {
        return self::parse_at($html, 0);
    }

    /** @param int $frames How many srcdoc frames this document is nested in. */
    private static function parse_at(string $html, int $frames): ?self
    {
        if (! class_exists(\WP_HTML_Processor::class) || 1 !== preg_match('//u', $html)) {
            return null;
        }
        $parser = \WP_HTML_Processor::create_full_parser(self::without_tail($html));
        return $parser instanceof \WP_HTML_Processor ? self::read($parser, $frames) : null;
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

    /** Whether an element of a skipped name is in fact page text. */
    private static function shown(\WP_HTML_Processor $parser, string $name): bool
    {
        if ('TEMPLATE' === $name) {
            // Only these two modes make a shadow root; any other value leaves the template inert.
            $mode = $parser->get_attribute('shadowrootmode');
            return is_string($mode) && in_array(strtolower(trim($mode)), ['open', 'closed'], true);
        }
        // Outside an SVG these are unknown elements, which browsers show as inline text.
        return in_array($name, ['DESC', 'METADATA'], true) && 'html' === $parser->get_namespace();
    }

    /** Whether this META sends a visitor whose browser runs scripts to another page. */
    private static function moves(\WP_HTML_Processor $parser): bool
    {
        $equiv   = $parser->get_attribute('http-equiv');
        $content = $parser->get_attribute('content');
        return is_string($equiv) && 'refresh' === strtolower(trim($equiv))
            // A delay, then a separator (; or , or only a space) and an address. A delay alone reloads the same page.
            && is_string($content) && 1 === preg_match('/^\s*[\d.]*\s*[;,\s]\s*\S|url\s*=/i', $content)
            && ! in_array('NOSCRIPT', $parser->get_breadcrumbs(), true);
    }

    private static function charset(\WP_HTML_Processor $parser): string
    {
        $charset = $parser->get_attribute('charset');
        if (is_string($charset)) {
            return strtolower(trim($charset));
        }
        $equiv   = $parser->get_attribute('http-equiv');
        $content = $parser->get_attribute('content');
        return is_string($equiv) && 'content-type' === strtolower(trim($equiv)) && is_string($content)
            && 1 === preg_match('/charset\s*=\s*["\']?([^\s;"\']+)/i', $content, $m) ? strtolower($m[1]) : '';
    }

    /**
     * What a form control shows a visitor: a button's label, a filled in
     * value, the text of a textarea, or its placeholder while it is empty.
     * Values of other types (hidden, file, image, range, a password) are not
     * shown as text.
     */
    private static function control_text(\WP_HTML_Processor $parser, string $name): string
    {
        $type        = $parser->get_attribute('type');
        $type        = is_string($type) ? strtolower(trim($type)) : '';
        $placeholder = $parser->get_attribute('placeholder');
        if ('TEXTAREA' === $name) {
            $value       = $parser->get_modifiable_text();
            $placeholder = '' === trim($value) ? $placeholder : null;
            return implode("\n", array_filter([$value, $placeholder], 'is_string'));
        }
        $value = $parser->get_attribute('value');
        $value = is_string($value) && in_array($type, self::VALUE_SHOWN, true) ? $value : '';
        if ('' === trim($value) && is_string($placeholder) && in_array($type, self::PLACEHOLDER_SHOWN, true)) {
            return $placeholder;
        }
        return $value;
    }

    private static function read(\WP_HTML_Processor $parser, int $frames): self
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
        $based    = false;
        $moves    = false;
        $charset  = '';

        try {
            while ($parser->next_token()) {
                $depth = $parser->get_current_depth();
                if ($depth > \WP_HTML_Processor::MAX_BOOKMARKS - self::DEPTH_MARGIN) {
                    $complete = false;
                    break;
                }

                $name = (string) $parser->get_token_name();
                if ('BASE' === $name && null !== $parser->get_attribute('href')) {
                    $based = true;
                } elseif ('META' === $name) {
                    $moves   = $moves || self::moves($parser);
                    $charset = '' === $charset ? self::charset($parser) : $charset;
                }

                // An element is over once the parser is shallower than it was inside it.
                if (null !== $skip) {
                    if ($depth >= $skip) {
                        continue;
                    }
                    $skip = null;
                }
                if (null !== $h1 && $depth < $h1['depth']) {
                    $h1s[] = (string) Page_Check_Text::normalise($h1['text']);
                    $h1    = null;
                }
                if (null !== $link && $depth < $link['depth']) {
                    $links[] = ['text' => (string) Page_Check_Text::normalise($link['text']), 'href' => $link['href']];
                    $link    = null;
                }

                $add = '';
                if ('#text' === $name) {
                    // Whitespace is collapsed here so a raw newline is not taken for a block boundary.
                    $add = (string) preg_replace('/\s+/u', ' ', $parser->get_modifiable_text());
                } elseif ('#tag' === $parser->get_token_type()) {
                    $opens = ! $parser->is_tag_closer() && true === $parser->expects_closer();
                    if ($opens && isset($skipped[ $name ]) && ! self::shown($parser, $name)) {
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
                    } elseif (('INPUT' === $name || 'TEXTAREA' === $name) && 'html' === $parser->get_namespace()) {
                        array_push($lines, $line, ...explode("\n", self::control_text($parser, $name)));
                        $line = '';
                    } elseif ('IFRAME' === $name && 'html' === $parser->get_namespace()) {
                        $source = $parser->get_attribute('srcdoc');
                        if (is_string($source) && $frames >= self::MAX_FRAME_DEPTH) {
                            // Each level holds another copy of the rest of the page; past this, stop.
                            $complete = false;
                        } elseif (is_string($source)) {
                            $frame    = self::parse_at($source, $frames + 1);
                            $complete = $complete && null !== $frame && $frame->complete;
                            array_push($lines, $line, ...explode("\n", $frame->text ?? ''));
                            $line = '';
                            // A link in the frame is on the page too, so a second target for the same words counts.
                            array_push($links, ...($frame->links ?? []));
                        }
                    }
                    if ($opens && 'H1' === $name) {
                        if (null !== $h1) {
                            // An H1 inside an H1 is a second one; its text is already being read.
                            $h1s[] = '';
                        }
                        $h1 ??= ['depth' => $depth, 'text' => ''];
                    }
                    if ($opens && 'A' === $name && null === $link) {
                        $href = $parser->get_attribute('href');
                        $link = ['depth' => $depth, 'text' => '', 'href' => is_string($href) ? trim($href, " \t\n\f\r") : null];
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
        $lines   = array_filter(array_map(static fn(string $l): string => (string) Page_Check_Text::normalise($l), $lines), static fn(string $l): bool => '' !== $l);
        return new self($complete, $h1s, $links, implode("\n", $lines), $based, $moves, $charset);
    }
}
