<?php

namespace WPMCP\Tools\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only helper that turns a post's stored HTML content into a structural
 * summary: headings (level + text), links (with internal/external
 * classification), images (src + alt), form fields (label coverage), the
 * readable plain text, and a word count.
 *
 * Content is parsed with DOMDocument under libxml error suppression, matching
 * the parse approach already used by Performance\Page_Audit. It reads the
 * stored post_content HTML (Gutenberg or classic markup), except on a page
 * built with Elementor while Elementor is loaded: there post_content is a
 * stale fallback, so the HTML is what Elementor renders from _elementor_data
 * (element data-id attributes kept), and `source` says 'elementor' (issue
 * #463). Every other page reports `source` 'post_content'. A caller that must
 * stay on post_content (the page snapshot, which reports builder coverage
 * itself) passes $render_builder false.
 * @api pro
 */
class Content_Extractor
{
    /**
     * @return array{
     *   post_id:int, headings:array<int,array{level:int,text:string,element_id:?string}>,
     *   links:array<int,array{url:string,text:string,internal:bool,element_id:?string}>,
     *   images:array<int,array{src:string,alt:string,location:string,element_id:?string}>,
     *   form_fields:array<int,array{label:string,type:string,location:string,element_id:?string}>,
     *   controls:array<int,array{tag:string,name:string,location:string,element_id:?string}>,
     *   hidden_on_mobile:array<int,array{location:string,element_id:?string,has_h1:bool}>,
     *   text:string, word_count:int, source:string
     * }
     * @api pro
     */
    public static function extract(int $post_id, bool $render_builder = true): array
    {
        $post = $post_id > 0 ? get_post($post_id) : null;
        if (! $post) {
            throw new \InvalidArgumentException('Post not found.');
        }

        $source   = 'post_content';
        $html     = $post->post_content;
        $rendered = $render_builder ? self::elementor_html($post->ID) : null;
        if (null !== $rendered) {
            $source = 'elementor';
            $html   = $rendered;
        }
        $dom = self::parse_dom($html);

        if (null === $dom) {
            return [
                'post_id'     => (int) $post->ID,
                'headings'    => [],
                'links'       => [],
                'images'      => [],
                'form_fields' => [],
                'controls'    => [],
                'hidden_on_mobile' => [],
                'text'        => '',
                'word_count'  => 0,
                'source'      => $source,
            ];
        }

        $home_host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $text      = self::plain_text($dom);

        return [
            'post_id'     => (int) $post->ID,
            'headings'    => self::headings($dom),
            'links'       => self::links($dom, $home_host),
            'images'      => self::images($dom),
            'form_fields' => self::form_fields($dom),
            'controls'    => self::controls($dom),
            'hidden_on_mobile' => self::hidden_on_mobile($dom),
            'text'        => $text,
            'word_count'  => self::word_count($text),
            'source'      => $source,
        ];
    }

    /**
     * What Elementor renders for a builder page, or null when the page is not
     * an Elementor page or Elementor is not loaded. Scripts and styles a
     * widget prints are dropped so they are not read as page text.
     */
    private static function elementor_html(int $post_id): ?string
    {
        if ('builder' !== get_post_meta($post_id, '_elementor_edit_mode', true)) {
            return null;
        }
        if (! class_exists('\\Elementor\\Plugin')) {
            return null;
        }
        $plugin   = \Elementor\Plugin::$instance;
        $frontend = is_object($plugin) && isset($plugin->frontend) ? $plugin->frontend : null;
        if (! is_object($frontend) || ! method_exists($frontend, 'get_builder_content_for_display')) {
            return null;
        }

        // A render that throws leaves the buffers Elementor opened for it
        // open; in a REST request their half-rendered HTML would be flushed
        // around the JSON response. Only the buffers opened during the
        // render and still open after it are discarded (wpmcp-pro#706, the
        // pattern of #310 in Rollback_Service).
        $ob_level = ob_get_level();
        $restore  = self::css_mode_restorer($plugin);
        try {
            $html = $frontend->get_builder_content_for_display($post_id);
        } catch (\Throwable $e) {
            // Elementor could not render the page (a broken kit or widget):
            // read post_content, and `source` says so.
            return null;
        } finally {
            $restore();
            while (ob_get_level() > $ob_level && ob_end_clean()) {
                // Close only the buffers this render left open.
            }
        }
        if (! is_string($html)) {
            return null;
        }

        return (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
    }

    /**
     * Elementor switches responsive control duplication and style controls on
     * while it writes a page's CSS, and off again only when nothing throws.
     * Left on, they change every widget's controls for the rest of the
     * request (wordpress-mcp#1926).
     *
     * @return \Closure(): void Puts both back as they are now.
     */
    private static function css_mode_restorer(object $plugin): \Closure
    {
        $breakpoints = $plugin->breakpoints ?? null;
        $has_mode    = is_object($breakpoints) && method_exists($breakpoints, 'get_responsive_control_duplication_mode') && method_exists($breakpoints, 'set_responsive_control_duplication_mode');
        $mode        = $has_mode ? $breakpoints->get_responsive_control_duplication_mode() : null;
        /** @var array{string, string} $get_styles Not in every Elementor version. */
        $get_styles = [ 'Elementor\\Core\\Frontend\\Performance', 'is_use_style_controls' ];
        /** @var array{string, string} $set_styles */
        $set_styles = [ $get_styles[0], 'set_use_style_controls' ];
        $styles     = is_callable($get_styles) ? $get_styles() : null;

        return static function () use ($breakpoints, $has_mode, $mode, $set_styles, $styles): void {
            if ($has_mode) {
                $breakpoints->set_responsive_control_duplication_mode($mode);
            }
            if (is_bool($styles) && is_callable($set_styles)) {
                $set_styles($styles);
            }
        };
    }

    private static function parse_dom(string $html): ?\DOMDocument
    {
        if ('' === trim($html)) {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        $dom      = new \DOMDocument();
        // Force UTF-8 handling; loadHTML assumes ISO-8859-1 otherwise.
        $dom->loadHTML(
            '<?xml encoding="UTF-8">' . $html,
            LIBXML_NOWARNING | LIBXML_NOERROR
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $dom;
    }

    /**
     * Headings in DOCUMENT ORDER, not grouped by tag. Order is the whole
     * point of an outline, and the hierarchy checks in A11y_Analyzer and
     * Seo_Analyzer compare each heading against the previous one, so a
     * tag-grouped list would score a structure the page does not have.
     *
     * @return array<int,array{level:int,text:string,element_id:?string}>
     */
    private static function headings(\DOMDocument $dom): array
    {
        $out   = [];
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query('//h1|//h2|//h3|//h4|//h5|//h6');
        if (false === $nodes) {
            return $out;
        }
        foreach ($nodes as $node) {
            $text = trim((string) $node->textContent);
            if ('' === $text) {
                continue;
            }
            $out[] = [
                'level'      => (int) substr(strtolower($node->nodeName), 1),
                'text'       => $text,
                'element_id' => $node instanceof \DOMNode ? self::element_id($node) : null,
            ];
        }
        return $out;
    }

    /**
     * @return array<int,array{url:string,text:string,internal:bool,element_id:?string}>
     */
    private static function links(\DOMDocument $dom, string $home_host): array
    {
        $out = [];
        foreach ($dom->getElementsByTagName('a') as $node) {
            $href = trim((string) $node->getAttribute('href'));
            if ('' === $href) {
                continue;
            }
            $out[] = [
                'url'        => $href,
                'text'       => trim($node->textContent),
                'internal'   => self::is_internal($href, $home_host),
                'element_id' => self::element_id($node),
            ];
        }
        return $out;
    }

    /**
     * A link is internal when it is root-relative, a fragment/relative path, or
     * points at the site's own host. Only absolute URLs with a different host
     * are external.
     */
    private static function is_internal(string $href, string $home_host): bool
    {
        $host = (string) wp_parse_url($href, PHP_URL_HOST);
        if ('' === $host) {
            // Root-relative, fragment, or scheme-less relative path.
            return ! preg_match('#^(mailto:|tel:)#i', $href);
        }
        return strtolower($host) === strtolower($home_host);
    }

    /**
     * @return array<int,array{src:string,alt:string,location:string,element_id:?string}>
     */
    private static function images(\DOMDocument $dom): array
    {
        $out = [];
        $index = 0;
        foreach ($dom->getElementsByTagName('img') as $node) {
            $index++;
            $out[] = [
                'src'      => trim((string) $node->getAttribute('src')),
                'alt'      => $node->hasAttribute('alt') ? trim((string) $node->getAttribute('alt')) : '',
                'location'   => 'img[' . $index . ']',
                'element_id' => self::element_id($node),
            ];
        }
        return $out;
    }

    /**
     * Extract form controls with their resolved label text. A control is
     * labelled when a <label for> targets its id, or when it is wrapped by a
     * <label>. Otherwise the label is an empty string, which the accessibility
     * audit flags.
     *
     * @return array<int,array{label:string,type:string,location:string,element_id:?string}>
     */
    private static function form_fields(\DOMDocument $dom): array
    {
        $labels_for = [];
        foreach ($dom->getElementsByTagName('label') as $label) {
            $for = trim((string) $label->getAttribute('for'));
            if ('' !== $for) {
                $labels_for[$for] = trim((string) $label->textContent);
            }
        }

        $out   = [];
        $index = 0;
        foreach (['input', 'select', 'textarea'] as $tag) {
            foreach ($dom->getElementsByTagName($tag) as $node) {
                $type = strtolower((string) $node->getAttribute('type'));
                if ('input' === $tag && in_array($type, ['hidden', 'submit', 'button', 'image', 'reset'], true)) {
                    continue;
                }
                $index++;
                $id    = trim((string) $node->getAttribute('id'));
                $label = '';
                if ('' !== $id && isset($labels_for[$id])) {
                    $label = $labels_for[$id];
                } elseif (self::wrapped_by_label($node)) {
                    $label = self::ancestor_label_text($node);
                } elseif ('' !== trim((string) $node->getAttribute('aria-label'))) {
                    $label = trim((string) $node->getAttribute('aria-label'));
                }
                $out[] = [
                    'label'    => $label,
                    'type'     => '' !== $type ? $type : $tag,
                    'location'   => $tag . '[' . $index . ']',
                    'element_id' => self::element_id($node),
                ];
            }
        }
        return $out;
    }

    /**
     * Links (<a href>) and buttons with their accessible name, so the
     * accessibility audit can flag icon-only controls a screen reader
     * announces as nothing (issue #467). The name follows the usual order:
     * aria-labelledby, aria-label, the text content plus the alt of images
     * inside, then title.
     *
     * @return array<int,array{tag:string,name:string,location:string,element_id:?string}>
     */
    private static function controls(\DOMDocument $dom): array
    {
        $out = [];
        foreach (['a', 'button'] as $tag) {
            $index = 0;
            foreach ($dom->getElementsByTagName($tag) as $node) {
                if ('a' === $tag && '' === trim($node->getAttribute('href'))) {
                    continue;
                }
                $index++;
                $out[] = [
                    'tag'        => $tag,
                    'name'       => self::accessible_name($dom, $node),
                    'location'   => $tag . '[' . $index . ']',
                    'element_id' => self::element_id($node),
                ];
            }
        }
        return $out;
    }

    /**
     * Elements Elementor hides on mobile (Advanced > Responsive > Hide On
     * Mobile renders the elementor-hidden-mobile class), so the audit can
     * report content mobile visitors never see, such as the only H1
     * (issue #469).
     *
     * @return array<int,array{location:string,element_id:?string,has_h1:bool}>
     */
    private static function hidden_on_mobile(\DOMDocument $dom): array
    {
        $xpath = new \DOMXPath($dom);
        $nodes = $xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' elementor-hidden-mobile ')]");
        if (false === $nodes) {
            return [];
        }
        $out   = [];
        $index = 0;
        foreach ($nodes as $node) {
            if (! $node instanceof \DOMElement) {
                continue;
            }
            $index++;
            $out[] = [
                'location'   => 'hidden[' . $index . ']',
                'element_id' => self::element_id($node),
                'has_h1'     => 'h1' === strtolower($node->nodeName) || $node->getElementsByTagName('h1')->length > 0,
            ];
        }
        return $out;
    }

    private static function accessible_name(\DOMDocument $dom, \DOMElement $node): string
    {
        $labelledby = trim($node->getAttribute('aria-labelledby'));
        if ('' !== $labelledby) {
            $parts = [];
            $xpath = new \DOMXPath($dom);
            $refs  = preg_split('/\s+/', $labelledby);
            foreach (false !== $refs ? $refs : [] as $ref) {
                if (1 !== preg_match('/^[A-Za-z0-9_:.-]+$/', $ref)) {
                    continue;
                }
                $found  = $xpath->query("//*[@id='" . $ref . "']");
                $target = false !== $found ? $found->item(0) : null;
                if ($target instanceof \DOMNode) {
                    $parts[] = trim($target->textContent);
                }
            }
            $name = trim(implode(' ', $parts));
            if ('' !== $name) {
                return (string) preg_replace('/\s+/', ' ', $name);
            }
        }

        $aria = trim($node->getAttribute('aria-label'));
        if ('' !== $aria) {
            return $aria;
        }

        $text = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
        foreach ($node->getElementsByTagName('img') as $img) {
            $text = trim($text . ' ' . trim($img->getAttribute('alt')));
        }
        if ('' !== $text) {
            return $text;
        }

        return trim($node->getAttribute('title'));
    }

    /**
     * The id of the Elementor element the node sits in: the nearest
     * data-id on the node or an ancestor, as Elementor renders every
     * element wrapper. Null outside Elementor markup (issue #464).
     */
    private static function element_id(\DOMNode $node): ?string
    {
        for ($p = $node; null !== $p; $p = $p->parentNode) {
            if ($p instanceof \DOMElement && $p->hasAttribute('data-id')) {
                $id = trim($p->getAttribute('data-id'));
                if ('' !== $id) {
                    return $id;
                }
            }
        }
        return null;
    }

    private static function wrapped_by_label(\DOMNode $node): bool
    {
        for ($p = $node->parentNode; null !== $p; $p = $p->parentNode) {
            if ('label' === strtolower($p->nodeName)) {
                return true;
            }
        }
        return false;
    }

    private static function ancestor_label_text(\DOMNode $node): string
    {
        for ($p = $node->parentNode; null !== $p; $p = $p->parentNode) {
            if ('label' === strtolower($p->nodeName)) {
                return trim((string) $p->textContent);
            }
        }
        return '';
    }

    private static function plain_text(\DOMDocument $dom): string
    {
        $body = $dom->getElementsByTagName('body')->item(0);
        $text = null !== $body ? (string) $body->textContent : (string) $dom->textContent;
        return trim(preg_replace('/\s+/', ' ', $text));
    }

    private static function word_count(string $text): int
    {
        if ('' === trim($text)) {
            return 0;
        }
        return count(preg_split('/\s+/', trim($text)) ?: []);
    }
}
