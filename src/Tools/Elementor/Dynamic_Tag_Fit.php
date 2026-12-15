<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Whether a dynamic tag fits the control it is bound to (wpmcp-pro#769).
 *
 * A registered tag fits when the widget's control has dynamic support and
 * shares at least one category with the tag (text, url, image, ...), the
 * match the Elementor editor makes. A tag this site does not register is
 * stored as before (a Pro-only tag bound on a free install) with a warning,
 * or refused with strict. A control or widget this site cannot read is not
 * judged.
 * @api pro
 */
final class Dynamic_Tag_Fit
{
    /**
     * @param array<mixed> $element the element the tag is bound on.
     * @return \WP_Error|array<int,string> the refusal, or the warnings to return.
     * @api pro
     */
    public static function check(array $element, string $setting_key, string $tag_name, bool $strict): \WP_Error|array
    {
        $tag = self::tag($tag_name);
        if (null === $tag) {
            if ($strict) {
                return new \WP_Error('unknown_tag', "'{$tag_name}' is not a dynamic tag registered on this site (list-dynamic-tags lists them). strict refuses it; nothing was written.");
            }

            return ["'{$tag_name}' is not a dynamic tag registered on this site: stored, but Elementor renders it only once a plugin registers it."];
        }

        $control = self::control($element, $setting_key);
        if (null === $control) {
            return [];
        }
        $dynamic = self::dynamic_settings($control);
        if (! $dynamic['active']) {
            return new \WP_Error('control_not_dynamic', "Setting '{$setting_key}' has no dynamic tag support in this widget, so Elementor would ignore the binding. Nothing was written.");
        }

        $fits = $dynamic['categories'];
        $has  = List_Dynamic_Tags::categories($tag);
        if ([] === $fits || [] === $has || [] !== array_intersect($fits, $has)) {
            return [];
        }

        return new \WP_Error(
            'tag_category_mismatch',
            sprintf("Tag '%s' (%s) does not fit setting '%s', which takes %s tags. Nothing was written.", $tag_name, implode(', ', $has), $setting_key, implode(', ', $fits)),
            ['tag_categories' => $has, 'control_categories' => $fits]
        );
    }

    /** The registered tag, or null. */
    private static function tag(string $name): ?object
    {
        $host    = new Elementor_Host();
        $manager = $host->service('dynamic_tags');
        $host->call($manager, 'get_tags');
        if (! is_array($host->call($manager, 'get_tag_info', $name))) {
            return null;
        }
        $tag = $host->call($manager, 'create_tag', null, $name, []);

        return is_object($tag) ? $tag : null;
    }

    /**
     * The widget's control for $setting_key as the editor builds it, or null.
     *
     * @param array<mixed> $element
     * @return array<mixed>|null
     */
    private static function control(array $element, string $setting_key): ?array
    {
        $type   = $element['widgetType'] ?? null;
        $widget = is_string($type) && '' !== $type ? ( new Elementor_Host() )->installed_widget($type) : null;
        if (null === $widget) {
            return null;
        }

        try {
            $controls = ( new Widget_Schema_Builder() )->editor_controls($widget);
        } catch (\Throwable $e) {
            return null;
        }
        $control = $controls[ $setting_key ] ?? null;

        return is_array($control) ? $control : null;
    }

    /**
     * The control's dynamic settings over its control type's defaults, the
     * way the editor merges them: active, and the categories it takes.
     *
     * @param array<mixed> $control
     * @return array{active:bool,categories:array<int,string>}
     */
    private static function dynamic_settings(array $control): array
    {
        $own      = is_array($control['dynamic'] ?? null) ? $control['dynamic'] : [];
        $host     = new Elementor_Host();
        $type     = $control['type'] ?? null;
        $instance = is_string($type) ? $host->call($host->service('controls_manager'), 'get_control', $type) : null;
        $setting  = is_object($instance) ? $host->call($instance, 'get_settings', 'dynamic') : null;
        $defaults = is_array($setting) ? $setting : [];
        $merged = array_merge($defaults, $own);

        $categories = [];
        foreach (is_array($merged['categories'] ?? null) ? $merged['categories'] : [] as $category) {
            if (is_string($category) && '' !== $category) {
                $categories[] = $category;
            }
        }

        return ['active' => (bool) ($merged['active'] ?? false), 'categories' => $categories];
    }
}
