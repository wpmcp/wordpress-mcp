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
 * The document title is read apart from the text: only a TITLE element that
 * is a child of the HEAD is one. A TITLE the parser placed in the body, or
 * one that follows a noscript element, is only counted: a browser
 * may or may not take it for the title.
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

    /**
     * Input types whose value is not shown as text. Any other type, an unknown
     * or obsolete one included, is shown as a text field.
     */
    private const VALUE_HIDDEN = ['hidden', 'checkbox', 'radio', 'password', 'file', 'image', 'range', 'color', 'date', 'time', 'datetime-local', 'month', 'week'];

    /** Input types that never show a placeholder, besides those above (a password field does). */
    private const NO_PLACEHOLDER = ['submit', 'button', 'reset'];

    /**
     * @param list<string>                          $h1s
     * @param list<array{text:string,href:?string,based?:bool}> $links
     * @param string                                $text  Body text, one line per block.
     * @param bool                                  $based A base element decides where relative links go.
     * @param bool                                  $moves A meta refresh sends visitors to another page.
     * @param string                                $charset The encoding a meta element names, or ''.
     * @param list<string>                          $titles  The text of each TITLE element in the head.
     * @param int                                   $stray_titles Other HTML TITLE elements a browser may use.
     */
    private function __construct(
        public readonly bool $complete,
        public readonly array $h1s,
        public readonly array $links,
        public readonly string $text,
        public readonly bool $based,
        public readonly bool $moves,
        public readonly string $charset,
        public readonly array $titles = [],
        public readonly int $stray_titles = 0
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
        // A browser drops a byte order mark; the parser would read it as text and open the body before the head.
        $html   = str_starts_with($html, "\u{FEFF}") ? substr($html, 3) : $html;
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
            && is_string($content) && self::refresh_moves($content)
            && ! in_array('NOSCRIPT', $parser->get_breadcrumbs(), true);
    }

    /** Whether a refresh, from a meta element or the Refresh header, names another address. */
    public static function refresh_moves(string $content): bool
    {
        // A delay, then a separator (; or , or only a space) and an address. A delay alone reloads the same page.
        return 1 === preg_match('/^[\t\n\f\r ]*+[\d.]++(?>[\t\n\f\r ]*+[;,]|[\t\n\f\r ])[\t\n\f\r ]*+[^\t\n\f\r ]|url\s*=/i', $content);
    }

    /** Whether this BASE decides where relative links go: an empty address is the page's own. */
    private static function rebases(\WP_HTML_Processor $parser): bool
    {
        $href = $parser->get_attribute('href');
        return is_string($href) && '' !== trim($href);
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
     * What a form control shows a visitor: a button's label, the value of a
     * field shown as text, the text of a textarea, or the placeholder while
     * the field is empty. A browser drops a number that is not valid, and a
     * password shows dots, not its value.
     */
    private static function control_text(\WP_HTML_Processor $parser, string $name): string
    {
        $placeholder = $parser->get_attribute('placeholder');
        $placeholder = is_string($placeholder) ? $placeholder : '';
        if ('TEXTAREA' === $name) {
            $value = $parser->get_modifiable_text();
            return '' === $value ? $placeholder : $value;
        }
        $type  = $parser->get_attribute('type');
        // Browsers compare the type without trimming it: " number" is an unknown type, so a text field.
        $type  = is_string($type) ? strtolower($type) : '';
        $value = $parser->get_attribute('value');
        $value = is_string($value) ? $value : '';
        if ('number' === $type) {
            // A number that is not valid, a line break included, or not finite is dropped.
            $valid = 1 === preg_match('/\A-?(?:\d+(?:\.\d+)?|\.\d+)(?:[eE][+-]?\d+)?\z/', $value) && is_finite((float) $value);
            $value = $valid ? $value : '';
        } elseif (! in_array($type, self::NO_PLACEHOLDER, true)) {
            // A browser removes line breaks from a field's value, and spaces around an email or url.
            // A button's label keeps its line breaks.
            $value = str_replace(["\r", "\n"], '', $value);
            $value = in_array($type, ['email', 'url'], true) ? trim($value, " \t\f") : $value;
        }
        if ('password' === $type) {
            return '' === $value ? $placeholder : '';
        }
        if (in_array($type, self::VALUE_HIDDEN, true)) {
            return '';
        }
        if (in_array($type, ['submit', 'reset'], true) && null === $parser->get_attribute('value')) {
            // Without a value the browser shows its own label, in English "Submit" or "Reset".
            return 'submit' === $type ? 'Submit' : 'Reset';
        }
        return '' === $value && ! in_array($type, self::NO_PLACEHOLDER, true) ? $placeholder : $value;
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
        $titles   = [];
        $stray    = 0;
        $fallback = false;
        $inert    = null;

        try {
            while ($parser->next_token()) {
                $depth = $parser->get_current_depth();
                if ($depth > \WP_HTML_Processor::MAX_BOOKMARKS - self::DEPTH_MARGIN) {
                    $complete = false;
                    break;
                }

                $name = (string) $parser->get_token_name();
                if (null !== $inert && $depth < $inert) {
                    $inert = null;
                }
                if ('TEMPLATE' === $name && null === $inert && ! $parser->is_tag_closer() && ! self::shown($parser, $name)) {
                    // Nothing in a template that is no shadow root is part of the document.
                    $inert = $depth;
                } elseif ('BASE' === $name && null === $inert && self::rebases($parser)) {
                    $based = true;
                } elseif ('META' === $name && null === $inert) {
                    $moves   = $moves || self::moves($parser);
                    $charset = '' === $charset ? self::charset($parser) : $charset;
                } elseif ('NOSCRIPT' === $name) {
                    // Anywhere, a template in the head included: a browser that runs scripts reads it as raw text.
                    $fallback = true;
                } elseif ('TITLE' === $name && 'html' === $parser->get_namespace() && ! $parser->is_tag_closer()) {
                    // An SVG title is another element; one inside a template is in no document.
                    $crumbs = $parser->get_breadcrumbs();
                    if (['HTML', 'HEAD', 'TITLE'] === $crumbs && ! $fallback) {
                        $titles[] = (string) Page_Check_Text::normalise($parser->get_modifiable_text());
                    } elseif (! in_array('TEMPLATE', $crumbs, true)) {
                        // Also a title after a noscript in the head: the parser moves a title written
                        // inside the noscript out of it, where a browser that runs scripts has no element.
                        $stray++;
                    }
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
                    // MathML draws text only inside its token elements (mi, mo, mn, ms, mtext), which the parser reports as HTML.
                    $shown = 'math' !== $parser->get_namespace();
                    // Whitespace is collapsed here so a raw newline is not taken for a block boundary.
                    // U+180E is whitespace to PCRE but an invisible mark to a browser; normalise() removes it.
                    $add = $shown ? (string) preg_replace('/[^\S\x{180E}]+/u', ' ', $parser->get_modifiable_text()) : '';
                } elseif ('#tag' === $parser->get_token_type()) {
                    $opens = ! $parser->is_tag_closer() && true === $parser->expects_closer();
                    // In MathML an unknown element still shows its children, so only SVG hides them.
                    $foreign_control = in_array($name, ['INPUT', 'TEXTAREA', 'IFRAME'], true) && 'svg' === $parser->get_namespace();
                    if ($opens && ((isset($skipped[ $name ]) && ! self::shown($parser, $name)) || $foreign_control)) {
                        // A form field or frame inside an SVG is not shown, and neither is what it holds.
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
                        if (is_string($source) && '' !== trim($source) && $frames >= self::MAX_FRAME_DEPTH) {
                            // Each level holds another copy of the rest of the page; past this, stop.
                            $complete = false;
                        } elseif (is_string($source)) {
                            $frame    = self::parse_at($source, $frames + 1);
                            $complete = $complete && null !== $frame && $frame->complete;
                            array_push($lines, $line, ...explode("\n", $frame->text ?? ''));
                            $line = '';
                            // A link in the frame is on the page too, so a second target for the same words counts.
                            // A base element in the frame decides where its relative links go, not the page's.
                            foreach (null !== $frame ? $frame->links : [] as $framed) {
                                $links[] = null !== $frame && $frame->based ? ['based' => true] + $framed : $framed;
                            }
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
        return new self($complete, $h1s, $links, implode("\n", $lines), $based, $moves, $charset, $titles, $stray);
    }
}
