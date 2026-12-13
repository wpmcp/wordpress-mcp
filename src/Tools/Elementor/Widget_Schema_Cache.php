<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Persistent store for normalized widget schemas (wpmcp-pro#22).
 *
 * One transient per widget name holds the schema and the environment key it
 * was built under (Widget_Schema::env_key: Elementor and Elementor Pro
 * versions, active plugin versions, theme, breakpoints, locale and a
 * generation counter). A read under another key is a miss, so a changed
 * environment never serves a stale schema, and the store never holds more
 * than one entry per widget name. Plugin activation, deactivation, any
 * upgrade and a theme switch bump the generation, which turns every entry
 * stale at once.
 */
final class Widget_Schema_Cache
{
    public const PREFIX = 'wpmcp_wschema_';

    public const GENERATION_OPTION = 'wpmcp_widget_schema_generation';

    /**
     * Every widget name an entry was ever written for, so uninstall can name
     * each entry without loading Elementor (wpmcp-pro#292). Written only
     * when a schema is built for a name not on it, a cache miss, never on a
     * hit. At most MAX_NAMES; beyond that a name goes unlisted and its entry
     * simply expires.
     */
    public const NAMES_OPTION = 'wpmcp_widget_schema_names';

    public const MAX_NAMES = 2000;

    private const TTL = WEEK_IN_SECONDS;

    /** Hooks after which no cached schema may be trusted. */
    public const INVALIDATING_HOOKS = [ 'activated_plugin', 'deactivated_plugin', 'upgrader_process_complete', 'switch_theme' ];

    /**
     * Post meta holding a custom widget spec (Widget_Spec_Store). A write to
     * it changes that widget's controls, which no environment key sees, so
     * creating, updating, restoring or deleting a spec turns the cache stale
     * (wpmcp-pro#275).
     */
    public const SPEC_META_KEY = '_wpmcp_widget_spec';

    /** Post meta hooks that carry SPEC_META_KEY writes. */
    private const META_HOOKS = [ 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ];

    /** Hook invalidate() to every change that can alter a widget's controls; true for chaining in a boot expression. */
    public function register_hooks(): bool
    {
        foreach (self::INVALIDATING_HOOKS as $hook) {
            add_action($hook, [ $this, 'invalidate' ], 10, 0);
        }
        foreach (self::META_HOOKS as $hook) {
            add_action($hook, [ $this, 'invalidate_on_spec_meta' ], 10, 3);
        }

        return true;
    }

    /**
     * The cached schema for a widget, or null when there is none built
     * under this environment key.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $widget, string $key): ?array
    {
        $entry = get_transient(self::PREFIX . md5($widget));
        if (! is_array($entry) || ($entry['key'] ?? null) !== $key || ! is_array($entry['schema'] ?? null)) {
            return null;
        }

        /** @var array<string, mixed> $schema */
        $schema = $entry['schema'];

        return $schema;
    }

    /** @param array<string, mixed> $schema */
    public function put(string $widget, string $key, array $schema): void
    {
        // The key is spelled out as PREFIX . md5() so the data registry guard
        // resolves it to the wpmcp_ transient prefix uninstall removes
        // (wpmcp-pro#282).
        \WPMCP\Transients::set(self::PREFIX . md5($widget), [ 'key' => $key, 'schema' => $schema ], self::TTL);
        $this->remember($widget);
    }

    /** Add $widget to NAMES_OPTION when it is not on it yet. */
    private function remember(string $widget): void
    {
        $names = get_option(self::NAMES_OPTION, []);
        $names = is_array($names) ? $names : [];
        if (in_array($widget, $names, true) || count($names) >= self::MAX_NAMES) {
            return;
        }
        $names[] = $widget;
        update_option(self::NAMES_OPTION, $names, false);
    }

    public function generation(): int
    {
        $value = get_option(self::GENERATION_OPTION, 0);

        return is_numeric($value) ? (int) $value : 0;
    }

    /** Turn every cached schema stale. */
    public function invalidate(): void
    {
        update_option(self::GENERATION_OPTION, $this->generation() + 1, false);
    }

    /** Turn every cached schema stale when a custom widget spec changes. */
    public function invalidate_on_spec_meta(mixed $meta_ids, mixed $object_id, mixed $meta_key): void
    {
        if (self::SPEC_META_KEY === $meta_key) {
            $this->invalidate();
        }
    }
}
