<?php

namespace WPMCP\Tools\Builders;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one place wpmcp invalidates Elementor's derived caches.
 *
 * Lives with the builder storage helpers rather than the Elementor tools
 * because the always-loaded rollback path and the content tools call it,
 * and every build flavor ships this namespace.
 *
 * Elementor keeps derived data next to a document's `_elementor_data`: the
 * element render cache (Document::CACHE_META_KEY, `_elementor_element_cache`),
 * the generated post CSS (Post_CSS: `_elementor_css` meta plus, in external
 * mode, uploads/elementor/css/post-{id}.css) and, where the module exists,
 * the markdown render cache. Elementor's own Document::save() clears these
 * for the saved document; every other way of changing that data (a raw meta
 * write, a snapshot restore, a meta copy onto a new post) has to clear them
 * itself or the front end keeps serving what the page used to be.
 *
 * invalidate_document() is per document, which is what a builder save does.
 * clear_all() is Elementor's own site-wide purge, for data every document's
 * CSS depends on (the kit, v4 global classes).
 *
 * Both are no-ops when Elementor is not loaded: nothing will read these
 * caches, and Elementor purges everything itself when it is activated again.
 * @api pro
 */
final class Elementor_Cache
{
    /** Element render cache key, for when the Document class is not loadable. */
    private const RENDER_CACHE_META_KEY = '_elementor_element_cache';

    /** Post CSS meta key, for when Post_CSS cannot be built. */
    private const CSS_META_KEY = '_elementor_css';

    /** Test-only override of the availability probe. */
    private static ?bool $available_for_tests = null;

    /** @api pro */
    public static function set_available_for_tests(?bool $available): void
    {
        self::$available_for_tests = $available;
    }

    /** @api pro */
    public static function available(): bool
    {
        if (defined('WPMCP_TESTING') && WPMCP_TESTING && null !== self::$available_for_tests) {
            return self::$available_for_tests;
        }

        return class_exists('\\Elementor\\Plugin') && null !== \Elementor\Plugin::$instance;
    }

    /**
     * Drop one document's render cache and generated CSS so the next view rebuilds both from stored data.
     * A global widget's template drops them for the pages that show it too.
     *
     * @api pro
     */
    public static function invalidate_document(int $post_id): void
    {
        if ($post_id <= 0 || ! self::available()) {
            return;
        }

        self::drop($post_id);
        self::invalidate_global_widget_pages($post_id);
    }

    /**
     * Drop the caches of every document that shows a global widget (wpmcp-pro#1156).
     *
     * Elementor Pro builds a global widget's styles into the CSS of each page
     * that uses it. Its editor clears those pages when the widget is saved
     * there; Document::save() and a restore do not. The pages are read from
     * the stored layouts, since a restore can put Elementor Pro's own list of
     * them back to an older one.
     *
     * @api pro
     */
    public static function invalidate_global_widget_pages(int $template_id): void
    {
        /** @var \wpdb $wpdb */
        global $wpdb;
        if (! self::available() || 'widget' !== get_post_meta($template_id, '_elementor_template_type', true)) {
            return;
        }

        $key   = '%' . $wpdb->esc_like('"templateID":');
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a search inside stored layouts, which no API offers, read once per global widget write.
        $pages = $wpdb->get_col($wpdb->prepare(
            "SELECT post_id FROM %i WHERE meta_key = '_elementor_data' AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)",
            $wpdb->postmeta,
            $key . $template_id . ',%',
            $key . $template_id . '}%',
            $key . '"' . $template_id . '"%'
        ));
        foreach ($pages as $page) {
            self::drop((int) $page);
        }
    }

    private static function drop(int $post_id): void
    {
        $render_key = class_exists('\\Elementor\\Core\\Base\\Document')
            ? \Elementor\Core\Base\Document::CACHE_META_KEY
            : self::RENDER_CACHE_META_KEY;
        delete_post_meta($post_id, $render_key);

        if (class_exists('\\Elementor\\Modules\\MarkdownRender\\Module')) {
            delete_post_meta($post_id, \Elementor\Modules\MarkdownRender\Module::CACHE_META_KEY);
        }

        try {
            // Deletes the CSS file (external mode) and the `_elementor_css` meta.
            \Elementor\Core\Files\CSS\Post::create($post_id)->delete();
        } catch (\Throwable $e) {
            // Cache invalidation must never fail the write it follows.
            unset($e);
        }
        delete_post_meta($post_id, self::CSS_META_KEY);
    }

    /**
     * Elementor's site-wide purge: every generated CSS file, render cache and asset cache.
     *
     * @api pro
     */
    public static function clear_all(): void
    {
        if (! self::available() || ! isset(\Elementor\Plugin::$instance->files_manager)) {
            return;
        }

        \Elementor\Plugin::$instance->files_manager->clear_cache();
    }

    /**
     * Invalidate one document, then build its CSS again now, so the result can
     * be reported and the next view does not pay for it.
     *
     * @return array{status: string} Elementor's CSS status, or 'deferred' when
     *                               the rebuild failed and is left to the next view.
     * @api pro
     */
    public static function regenerate_document(int $post_id): array
    {
        self::invalidate_document($post_id);

        try {
            $css = \Elementor\Core\Files\CSS\Post::create($post_id);
            $css->update();
        } catch (\Throwable $e) {
            // Already invalidated: Elementor rebuilds it on the next view.
            return ['status' => 'deferred'];
        }

        return ['status' => (string) $css->get_meta('status')];
    }

    /**
     * Elementor Pro's theme-builder conditions manager, or null when Elementor
     * Pro is not loaded (or is too old to have one).
     * @api pro
     */
    public static function theme_conditions_manager(): ?object
    {
        if (! self::available() || ! class_exists('\\ElementorPro\\Plugin', false)) {
            return null;
        }

        try {
            $instance = ['\\ElementorPro\\Plugin', 'instance'];
            $pro      = is_callable($instance) ? call_user_func($instance) : null;
            $modules = is_object($pro) && isset($pro->modules_manager) ? $pro->modules_manager : null;
            if (! is_object($modules) || ! method_exists($modules, 'get_modules')) {
                return null;
            }
            $theme_builder = $modules->get_modules('theme-builder');
            if (! is_object($theme_builder) || ! method_exists($theme_builder, 'get_conditions_manager')) {
                return null;
            }
            $manager = $theme_builder->get_conditions_manager();
        } catch (\Throwable $e) {
            return null;
        }

        return is_object($manager) ? $manager : null;
    }

    /**
     * Rebuild Elementor Pro's display conditions cache from the stored
     * `_elementor_conditions` meta.
     *
     * Elementor Pro decides which header, footer, single, archive or popup a
     * request gets from the cached option elementor_pro_theme_builder_conditions,
     * never from the meta, and only its own conditions screen rebuilds it.
     * Every other change to that meta (a snapshot restore, a write made while
     * Elementor Pro was not loaded) leaves the front end on the old
     * conditions until this runs. Also drops the manager's per-request
     * location lookup, so the rest of this request sees the new conditions.
     *
     * @return bool false when Elementor Pro is not loaded or the rebuild failed.
     * @api pro
     */
    public static function rebuild_theme_conditions(): bool
    {
        $manager = self::theme_conditions_manager();
        if (null === $manager || ! method_exists($manager, 'get_cache')) {
            return false;
        }

        try {
            $cache = $manager->get_cache();
            if (! is_object($cache) || ! method_exists($cache, 'regenerate')) {
                return false;
            }
            $cache->regenerate();
            if (method_exists($manager, 'clear_location_cache')) {
                $manager->clear_location_cache();
            }
        } catch (\Throwable $e) {
            // A cache rebuild must never fail the write or restore it follows.
            return false;
        }

        return true;
    }
}
