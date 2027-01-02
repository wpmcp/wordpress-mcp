<?php

declare(strict_types=1);

namespace WPMCP\Tools\Migration;

use WPMCP\Tools\Elementor\Elementor_Host;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Replaces text in an Elementor element tree, in the settings a visitor
 * reads and nowhere else (wpmcp-pro#982).
 *
 * A setting counts as text when Elementor's own control for it is a text,
 * textarea or rich text control and its name does not say it holds something
 * else (an id, a class, a link, an email address, a key). For a widget
 * Elementor cannot describe, such as one whose add-on is switched off, only
 * the well known names in KNOWN count. Atomic widgets keep their text in
 * typed props, read the same way.
 *
 * Code widgets, global widgets (their text lives in the template) and
 * settings filled by a dynamic tag are left alone. Every place outside text
 * settings that would have matched is reported in `skipped`, and so are
 * matches inside the markup of a text (Markup_Ranges).
 */
final class Elementor_Text_Replacer
{
    /** Skipped places listed per tree; the rest are only counted. */
    public const MAX_SKIPPED = 50;

    private const CODE = 'Code widget: its code is never changed here.';
    private const GLOBAL = 'Global widget: its text lives in its template, so change it there.';
    private const DYNAMIC = 'Filled by a dynamic tag, so the stored text is not what the page shows.';
    private const NOT_TEXT = 'Not visible text (a link, id, class, style or other setting).';

    private const IN_MARKUP = 'Inside an HTML tag, style or shortcode of this text (a link, an image, a class), so it was left alone. To change an address, search for the address itself.';

    private const CODE_WIDGETS = [ 'html', 'shortcode', 'code-highlight', 'wp-widget-custom_html' ];

    private const TEXT_CONTROLS = [ 'text', 'textarea', 'wysiwyg' ];

    /** Setting names that hold text when Elementor cannot be asked. */
    private const KNOWN = [
        'title', 'text', 'editor', 'description', 'title_text', 'description_text', 'button_text', 'link_text', 'heading',
        'sub_heading', 'caption', 'prefix', 'suffix', 'inner_text', 'label', 'tab_title', 'tab_content', 'item_title',
        'alert_title', 'alert_description', 'testimonial_content', 'testimonial_name', 'testimonial_job',
    ];

    /** Names of text controls that hold something other than visible text. */
    private const OTHER_NAMES = '/^_|css|class|anchor|url|attributes|html|icon|align|size|color|font|animation|video_link'
        . '|(^|_)(id|ids|link|tag|tags|key|token|api|webhook|webhooks|sku|mail|email|number|username|subject|selector|separator|shortcode|address|format|container|query)(_|$)'
        . '|^(carousel|slides|menu|form|off_canvas|param|product|user)_name$'
        . '|^(field_value|field_options|highlight_lines|redirect_to|quantity|duration)$'
        . '|^(akismet|discord|slack|preview)_/';

    /** Names the pattern above catches that do hold visible text. */
    private const TEXT_NAMES = '/(^|_)(link_text|label_text)$|_link_text$/';

    /** Atomic prop types that hold rich text. */
    private const ATOMIC_HTML = [ 'html', 'html-v2', 'escaped-html' ];

    /** Atomic plain string props that are visible text; the others are options such as a tag name. */
    private const ATOMIC_STRINGS = [ 'title', 'paragraph', 'text', 'label', 'placeholder', 'caption', 'content' ];

    /** @var array<string, array<array-key, mixed>|null> */
    private array $controls = [];

    /** @var list<array{element_id: string, widget: string, setting: string, count: int, snippet: string}> */
    private array $matches = [];

    /** @var list<array{element_id: string, widget: string, setting: string, reason: string}> */
    private array $skipped = [];

    private int $skipped_total = 0;

    private string $element = '';

    private string $widget = '';

    /** @param \Closure(string, bool=): array{string, int, string, int} $replace Text, and whether to keep its markup, in; the new text, the match count, a snippet and the matches kept out. */
    public function __construct(private readonly \Closure $replace, private readonly Elementor_Host $host = new Elementor_Host())
    {
    }

    /**
     * @param array<array-key, mixed> $elements
     * @return array{elements: array<array-key, mixed>, matches: list<array{element_id: string, widget: string, setting: string, count: int, snippet: string}>, skipped: list<array{element_id: string, widget: string, setting: string, reason: string}>, skipped_total: int}
     */
    public function run(array $elements): array
    {
        $this->matches       = [];
        $this->skipped       = [];
        $this->skipped_total = 0;
        $elements            = $this->walk($elements);

        return [ 'elements' => $elements, 'matches' => $this->matches, 'skipped' => $this->skipped, 'skipped_total' => $this->skipped_total ];
    }

    /**
     * @param array<array-key, mixed> $elements
     * @return array<array-key, mixed>
     */
    private function walk(array $elements): array
    {
        foreach ($elements as $i => $element) {
            if (! is_array($element)) {
                continue;
            }
            $this->element = self::text($element['id'] ?? null);
            $is_widget     = 'widget' === ($element['elType'] ?? null);
            $this->widget  = self::text($element[ $is_widget ? 'widgetType' : 'elType' ] ?? null);
            if (is_array($element['settings'] ?? null)) {
                $element['settings'] = $this->settings($element['settings'], $is_widget);
            }
            if (is_array($element['elements'] ?? null)) {
                $element['elements'] = $this->walk($element['elements']);
            }
            $elements[ $i ] = $element;
        }

        return $elements;
    }

    /**
     * @param array<array-key, mixed> $settings
     * @return array<array-key, mixed>
     */
    private function settings(array $settings, bool $is_widget): array
    {
        $whole = match (true) {
            in_array($this->widget, self::CODE_WIDGETS, true) => self::CODE,
            'global' === $this->widget => self::GLOBAL,
            ! $is_widget => self::NOT_TEXT,
            default => null,
        };
        if (null !== $whole) {
            $this->skip($settings, '', $whole);
            return $settings;
        }

        return $this->fields($settings, $this->controls_of($this->widget), '');
    }

    /**
     * One level of settings: a widget's, or one repeater item's.
     *
     * @param array<array-key, mixed>      $settings
     * @param array<array-key, mixed>|null $controls
     * @return array<array-key, mixed>
     */
    private function fields(array $settings, ?array $controls, string $path): array
    {
        $dynamic = is_array($settings['__dynamic__'] ?? null) ? $settings['__dynamic__'] : [];
        foreach ($settings as $key => $value) {
            $name = (string) $key;
            $at   = $path . $name;
            if ('__dynamic__' === $name || isset($dynamic[ $name ])) {
                $this->skip($value, $at, self::DYNAMIC);
            } elseif (is_array($value) && isset($value['$$type'])) {
                $settings[ $key ] = $this->atomic($value, $name, $at);
            } elseif (is_array($value) && [] !== $value && array_is_list($value) && '' === $path) {
                $settings[ $key ] = $this->repeater($value, self::repeater_controls($controls[ $name ] ?? null), $at);
            } elseif (is_string($value) && self::is_text($name, $controls)) {
                $settings[ $key ] = $this->replaced($value, $at);
            } else {
                $this->skip($value, $at, self::NOT_TEXT);
            }
        }

        return $settings;
    }

    /**
     * @param list<mixed>                  $items
     * @param array<array-key, mixed>|null $controls
     * @return list<mixed>
     */
    private function repeater(array $items, ?array $controls, string $path): array
    {
        foreach ($items as $i => $item) {
            if (is_array($item)) {
                $items[ $i ] = $this->fields($item, $controls, $path . '.' . $i . '.');
            } else {
                $this->skip($item, $path . '.' . $i, self::NOT_TEXT);
            }
        }

        return $items;
    }

    /**
     * An atomic widget's typed prop.
     *
     * @param array<array-key, mixed> $prop
     * @return array<array-key, mixed>
     */
    private function atomic(array $prop, string $name, string $path): array
    {
        $type  = $prop['$$type'];
        $value = $prop['value'] ?? null;
        if (1 !== preg_match(self::OTHER_NAMES, $name)) {
            $content = is_array($value) ? ($value['content'] ?? null) : null;
            if ('html-v3' === $type && is_array($value) && is_array($content) && is_string($content['value'] ?? null)) {
                $content['value'] = $this->replaced($content['value'], $path);
                $value['content'] = $content;
                $prop['value']    = $value;
                return $prop;
            }
            if (is_string($value) && (in_array($type, self::ATOMIC_HTML, true) || ('string' === $type && in_array($name, self::ATOMIC_STRINGS, true)))) {
                $prop['value'] = $this->replaced($value, $path);
                return $prop;
            }
        }
        $this->skip($value, $path, 'dynamic' === $type ? self::DYNAMIC : self::NOT_TEXT);

        return $prop;
    }

    private function replaced(string $text, string $path): string
    {
        [$new, $count, $snippet, $kept] = ($this->replace)($text, true);
        if (0 < $kept) {
            $this->report($path, self::IN_MARKUP);
        }
        if (0 === $count || $new === $text) {
            return $text;
        }
        $this->matches[] = [ 'element_id' => $this->element, 'widget' => $this->widget, 'setting' => $path, 'count' => $count, 'snippet' => $snippet ];

        return $new;
    }

    /** Report every string under $value that the search matches and this class leaves alone. */
    private function skip(mixed $value, string $path, string $reason): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $child) {
                $this->skip($child, '' === $path ? (string) $key : $path . '.' . $key, $reason);
            }
            return;
        }
        if (! is_string($value) || 0 === ($this->replace)($value)[1]) {
            return;
        }
        $this->report($path, $reason);
    }

    private function report(string $path, string $reason): void
    {
        ++$this->skipped_total;
        if (count($this->skipped) < self::MAX_SKIPPED) {
            $this->skipped[] = [ 'element_id' => $this->element, 'widget' => $this->widget, 'setting' => $path, 'reason' => $reason ];
        }
    }

    /** @param array<array-key, mixed>|null $controls */
    private static function is_text(string $name, ?array $controls): bool
    {
        if (1 === preg_match(self::OTHER_NAMES, $name) && 1 !== preg_match(self::TEXT_NAMES, $name)) {
            return false;
        }
        $control = $controls[ $name ] ?? null;

        return is_array($control)
            ? in_array($control['type'] ?? null, self::TEXT_CONTROLS, true)
            : in_array($name, self::KNOWN, true);
    }

    /**
     * A widget type's controls, or null when Elementor does not know it.
     *
     * @return array<array-key, mixed>|null
     */
    private function controls_of(string $widget): ?array
    {
        if (! array_key_exists($widget, $this->controls)) {
            $controls                  = '' === $widget ? null : $this->host->call($this->host->installed_widget($widget), 'get_controls');
            $this->controls[ $widget ] = is_array($controls) ? $controls : null;
        }

        return $this->controls[ $widget ];
    }

    /**
     * A repeater's field controls by name, or null when they are unknown.
     *
     * @return array<array-key, mixed>|null
     */
    private static function repeater_controls(mixed $control): ?array
    {
        $fields = is_array($control) ? ($control['fields'] ?? null) : null;
        if (! is_array($fields)) {
            return null;
        }
        $out = [];
        foreach ($fields as $key => $field) {
            $name         = is_array($field) && is_string($field['name'] ?? null) ? $field['name'] : $key;
            $out[ $name ] = $field;
        }

        return $out;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
