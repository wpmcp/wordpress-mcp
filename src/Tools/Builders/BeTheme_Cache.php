<?php

namespace WPMCP\Tools\Builders;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * BeTheme (BeBuilder) presence, its layout row codec, and the one place
 * wpmcp rebuilds what BeTheme derives from a page's layout (issue #643).
 *
 * Lives apart from the content helpers because the always-loaded rollback
 * path calls it, and every build flavor ships this namespace, so it names
 * no other class of this namespace.
 *
 * Recorded from the BeTheme 29.0.5 source:
 *
 * - The layout is the `mfn-page-items` postmeta: a list of sections, each
 *   holding `wraps`, each wrap holding `items`; an item with `item_is_wrap`
 *   is a nested wrap holding `items` of its own. Every element carries a
 *   9 character hex `uid` (Mfn_Builder_Helper::unique_ID()). The row is
 *   stored either as the array itself (the default "Serialized" storage) or
 *   as base64(serialize(array)) when the theme option `builder-storage` is
 *   'encode'; every reader in the theme accepts both, and unserializes the
 *   encoded form with allowed_classes false, as this class does.
 * - On save the theme also writes a plain-text copy of the layout for SEO
 *   plugins (`mfn-page-items-seo`, Mfn_Builder_Admin::rankMath()) and the
 *   page's local styles (Mfn_Helper::preparePostUpdate(): the
 *   `mfn-page-local-style` row, a few rows it derives such as
 *   `mfn-page-fonts`, and the file uploads/betheme/css/post-<id>.css). Both
 *   classes are only loaded in wp-admin, so they are loaded here from the
 *   theme's own files when needed.
 *
 * refresh() rebuilds both from the stored layout. The rows are postmeta, so
 * a post snapshot restores them, but the CSS file is not, so a rollback
 * calls refresh() too. A no-op when BeTheme is not the active theme.
 *
 * Before BeTheme 27.0 (recorded from 26.7.5) the layout differs in three
 * ways, see item_key():
 *
 * - An item keeps its values under `fields`, not `attr` (sections and
 *   wraps use `attr` in both), and the front end renders an item from
 *   `fields` only. From 27.0 the front end renders `attr` and falls back to
 *   `fields` for an item that has no `attr`.
 * - A style field is a plain value under an id naming its selector and
 *   property, `style:<selector>:<property>`, not a css_* field holding
 *   {selector, style, val}.
 * - Mfn_Helper::preparePostUpdate() takes the nested layout and returns
 *   the page's styles for the caller to store and write out, and there is
 *   no Mfn_Builder_Admin::rankMath(): the classic builder's save builds
 *   the SEO copy from the item values itself. refresh() does the same.
 * @api pro
 */
final class BeTheme_Cache
{
    /** @api pro */
    public const META_KEY = 'mfn-page-items';

    /** @api pro */
    public const SEO_META_KEY = 'mfn-page-items-seo';

    /** @api pro */
    public const LOCAL_STYLE_META_KEY = 'mfn-page-local-style';

    /** @api pro */
    public const FONTS_META_KEY = 'mfn-page-fonts';

    /**
     * The first BeTheme release that keeps item values under `attr`.
     *
     * @api pro
     */
    public const ATTR_SINCE = '27.0';

    /** Item values the pre-27.0 classic save leaves out of the SEO copy. */
    private const LEGACY_SEO_SKIP = ['1', 'default', 'horizontal'];

    /**
     * Where the installed BeTheme keeps an item's values: 'attr' (27.0 and
     * later) or 'fields' (before). Read from the theme's own item
     * definitions, which sit under the same key; the theme version decides
     * only when the definitions cannot be loaded. 'attr' when BeTheme is
     * not active. Filterable as wpmcp_betheme_item_key.
     * @api pro
     */
    public static function item_key(): string
    {
        static $detected = null;
        $key = $detected ?? self::detect_item_key();
        if (self::plugin_active()) {
            $detected = $key;
        }
        $key = apply_filters('wpmcp_betheme_item_key', $key);

        return 'fields' === $key ? 'fields' : 'attr';
    }

    private static function detect_item_key(): string
    {
        if (! self::plugin_active()) {
            return 'attr';
        }
        $fields = self::builder_fields();
        if (null !== $fields && method_exists($fields, 'get_items')) {
            try {
                foreach ((array) call_user_func([$fields, 'get_items']) as $definition) {
                    if (is_array($definition) && isset($definition['attr'])) {
                        return 'attr';
                    }
                    if (is_array($definition) && isset($definition['fields'])) {
                        return 'fields';
                    }
                }
            } catch (\Throwable $e) {
                unset($e);
            }
        }
        $version = defined('MFN_THEME_VERSION') ? constant('MFN_THEME_VERSION') : null;
        if (is_string($version) && '' !== $version) {
            return version_compare($version, self::ATTR_SINCE, '<') ? 'fields' : 'attr';
        }

        return 'attr';
    }

    /**
     * The theme's builder field definitions (Mfn_Builder_Fields), loaded
     * once, or null when they cannot be (BeTheme not active).
     * @api pro
     */
    public static function builder_fields(): ?object
    {
        static $fields = null;
        if (null !== $fields) {
            return $fields;
        }
        if (! self::plugin_active()) {
            return null;
        }
        self::load_theme_class('Mfn_Builder_Fields', '/functions/builder/class-mfn-builder-fields.php');
        if (! class_exists('Mfn_Builder_Fields', false)) {
            return null;
        }
        try {
            $fields = new \Mfn_Builder_Fields();
        } catch (\Throwable $e) {
            return null;
        }

        return $fields;
    }

    /**
     * Whether BeTheme (with its builder) is the active theme on this request.
     *
     * @api pro
     */
    public static function plugin_active(): bool
    {
        $loaded = 'betheme' === get_template() && (class_exists('Mfn_Builder_Items', false) || class_exists('Mfn_Builder', false));

        return (bool) apply_filters('wpmcp_betheme_active', $loaded);
    }

    /**
     * The stored layout, decoded, or null when the page has none or the row
     * cannot be read as a layout.
     *
     * @return array<int|string,mixed>|null
     * @api pro
     */
    public static function decode(int $post_id): ?array
    {
        $raw = get_post_meta($post_id, self::META_KEY, true);
        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || '' === trim($raw)) {
            return null;
        }

        $bytes = base64_decode($raw, true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the theme's own 'encode' storage format.
        if (false === $bytes || '' === $bytes || ! is_serialized($bytes)) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- the theme's own encoded storage, read the way the theme reads it: no objects.
        $data = @unserialize($bytes, ['allowed_classes' => false]);

        return is_array($data) ? $data : null;
    }

    /**
     * 'encoded' (base64 of a serialized array), 'serialized' (the array), or 'none'.
     *
     * @api pro
     */
    public static function storage(int $post_id): string
    {
        $raw = get_post_meta($post_id, self::META_KEY, true);
        if (is_array($raw)) {
            return 'serialized';
        }

        return is_string($raw) && '' !== trim($raw) ? 'encoded' : 'none';
    }

    /**
     * Rebuild the SEO copy and the local styles from the stored layout, the
     * way the theme's own save does. Never fails the write it follows.
     * @api pro
     */
    public static function refresh(int $post_id): void
    {
        if ($post_id <= 0 || ! self::plugin_active()) {
            return;
        }

        $sections = self::decode($post_id);
        if ('fields' === self::item_key()) {
            self::refresh_legacy($post_id, $sections ?? []);
            return;
        }
        try {
            self::load_theme_class('Mfn_Builder_Admin', '/functions/builder/class-mfn-builder-admin.php');
            if (class_exists('Mfn_Builder_Admin', false)) {
                $seo = (new \Mfn_Builder_Admin(true))->rankMath(false, $sections ?? []);
                if (is_string($seo) && '' !== trim($seo)) {
                    update_post_meta($post_id, self::SEO_META_KEY, wp_slash($seo));
                } else {
                    delete_post_meta($post_id, self::SEO_META_KEY);
                }
            }

            if (null !== $sections && [] !== $sections) {
                self::load_theme_class('Mfn_Helper', '/functions/admin/class-mfn-helper.php');
                if (class_exists('Mfn_Helper', false)) {
                    \Mfn_Helper::preparePostUpdate(self::flatten($sections), $post_id);
                }
            }
        } catch (\Throwable $e) {
            // Derived rows are rebuilt on the next save in BeBuilder; they
            // must never fail the write or the rollback.
            unset($e);
        }
    }

    /**
     * refresh() before BeTheme 27.0, as its own saves do it: the styles
     * Mfn_Helper::preparePostUpdate() returns for the nested layout are
     * stored (fonts and local style rows) and written to the CSS file
     * (the visual builder's save), and the SEO copy is built from the item
     * values (the classic builder's save).
     *
     * @param array<int|string,mixed> $sections
     */
    private static function refresh_legacy(int $post_id, array $sections): void
    {
        try {
            $seo = self::legacy_seo($sections);
            if ('' !== trim($seo)) {
                update_post_meta($post_id, self::SEO_META_KEY, wp_slash($seo));
            } else {
                delete_post_meta($post_id, self::SEO_META_KEY);
            }

            if ([] === $sections) {
                return;
            }
            self::load_theme_class('Mfn_Helper', '/functions/admin/class-mfn-helper.php');
            if (! class_exists('Mfn_Helper', false)) {
                return;
            }
            $styles = \Mfn_Helper::preparePostUpdate($sections, $post_id);
            if (! is_array($styles)) {
                return;
            }
            unset($styles['sections']);
            $fonts = $styles['fonts'] ?? [];
            if (is_array($fonts) && [] !== $fonts) {
                update_post_meta($post_id, self::FONTS_META_KEY, wp_json_encode($fonts));
            } else {
                delete_post_meta($post_id, self::FONTS_META_KEY);
            }
            if ([] !== $styles) {
                update_post_meta($post_id, self::LOCAL_STYLE_META_KEY, wp_slash((string) wp_json_encode($styles)));
                \Mfn_Helper::generate_css($styles, $post_id);
            } else {
                delete_post_meta($post_id, self::LOCAL_STYLE_META_KEY);
            }
        } catch (\Throwable $e) {
            // As in refresh(): never fails the write or the rollback.
            unset($e);
        }
    }

    /**
     * The SEO copy the pre-27.0 classic save stores: each item's text
     * values, one per line, images and links as tags.
     *
     * @param array<int|string,mixed> $sections
     * @api pro
     */
    public static function legacy_seo(array $sections): string
    {
        $seo = '';
        foreach ($sections as $section) {
            foreach ((array) (is_array($section) ? ($section['wraps'] ?? []) : []) as $wrap) {
                foreach ((array) (is_array($wrap) ? ($wrap['items'] ?? []) : []) as $item) {
                    $values = is_array($item) ? ($item['fields'] ?? null) : null;
                    if (! is_array($values) || [] === $values) {
                        continue;
                    }
                    foreach ($values as $key => $value) {
                        if ('tabs' === $key && is_array($value)) {
                            foreach ($value as $tab) {
                                foreach ((array) $tab as $text) {
                                    $text = is_scalar($text) ? trim((string) $text) : '';
                                    if ('' !== $text && '1' !== $text) {
                                        $seo .= $text . "\n";
                                    }
                                }
                            }
                            continue;
                        }
                        $text = is_string($value) ? trim($value) : '';
                        if ('' === $text || in_array($text, self::LEGACY_SEO_SKIP, true)) {
                            continue;
                        }
                        if (in_array($key, ['image', 'src'], true)) {
                            $alt  = get_post_meta(attachment_url_to_postid($text), '_wp_attachment_image_alt', true);
                            $alt  = is_string($alt) ? $alt : '';
                            $seo .= '<img src="' . esc_url($text) . '" alt="' . esc_attr($alt) . '"/>' . "\n";
                        } elseif ('link' === $key) {
                            $seo .= '<a href="' . esc_url($text) . '">' . esc_html($text) . '</a>' . "\n";
                        } else {
                            $seo .= $text . "\n";
                        }
                    }
                    $seo .= "\n";
                }
            }
        }

        return $seo;
    }

    /**
     * Every section, wrap and item as a flat list without its children,
     * tagged with the `jsclass` the builder gives it: what the theme's local
     * style builder walks (as visual-builder-class.php's flatten does).
     *
     * @param array<int|string,mixed> $sections
     * @return array<int,array<string,mixed>>
     * @api pro
     */
    public static function flatten(array $sections): array
    {
        $flat = [];
        foreach ($sections as $section) {
            if (! is_array($section)) {
                continue;
            }
            foreach ((array) ($section['wraps'] ?? []) as $wrap) {
                if (is_array($wrap)) {
                    self::flatten_wrap($wrap, $flat);
                }
            }
            unset($section['wraps']);
            $section['jsclass'] = $section['jsclass'] ?? 'section';
            $flat[]             = $section;
        }

        return $flat;
    }

    /** @param array<int,array<string,mixed>> $flat */
    private static function flatten_wrap(array $wrap, array &$flat): void
    {
        foreach ((array) ($wrap['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            if (! empty($item['item_is_wrap'])) {
                self::flatten_wrap($item, $flat);
                continue;
            }
            $item['jsclass'] = $item['jsclass'] ?? (string) ($item['type'] ?? '');
            $flat[]          = $item;
        }
        unset($wrap['items']);
        $wrap['jsclass'] = 'wrap';
        $flat[]          = $wrap;
    }

    /**
     * Load one of the theme's wp-admin-only classes from its own file, the
     * path the theme itself requires it from, so a later require of the
     * theme's is a no-op.
     * @api pro
     */
    public static function load_theme_class(string $class, string $file): void
    {
        if (class_exists($class, false) || 'betheme' !== get_template()) {
            return;
        }
        $path = get_theme_file_path($file);
        if (is_readable($path)) {
            require_once $path;
        }
    }
}
