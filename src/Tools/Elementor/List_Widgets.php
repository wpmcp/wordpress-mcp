<?php

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only: list Elementor registered widget types (name, title,
 * categories, icon, tier, availability) via Elementor's own widgets manager,
 * annotated from the curated catalog (issue #59): cataloged widgets carry
 * their one-line purpose, and searches match curated keywords as well as
 * name/title. Elementor Pro promotion placeholders are reported as
 * unavailable pro widgets, never as free ones.
 *
 * Rows say where a widget comes from (source, plugin) and whether it is an
 * atomic e-* element; `source`, `plugin` and `atomic` filter on those, and
 * counts_by_source tallies the rows returned (wpmcp-pro#478).
 *
 * With `icons` (a search string, '' for all) it searches Elementor's icon
 * libraries instead and returns {value, library, label} rows, filtered by
 * `library` and capped by `limit` (Icon_Library, wpmcp-pro#29).
 *
 * Never mutates anything, so this is not routed through the safety core.
 * Needs the Elementor runtime: the ability declares it in requires, and
 * the Registrar refuses with elementor_not_active when it is not loaded.
 */
class List_Widgets
{
    public function handle(array $args)
    {
        if (is_string($args['icons'] ?? null)) {
            return (new Icon_Library())->search(
                $args['icons'],
                is_string($args['library'] ?? null) ? $args['library'] : '',
                is_numeric($args['limit'] ?? null) ? (int) $args['limit'] : Icon_Library::DEFAULT_LIMIT
            );
        }

        $widget_types = \Elementor\Plugin::instance()->widgets_manager->get_widget_types();
        $catalog      = Widget_Catalog::summaries();
        $source       = is_string($args['source'] ?? null) ? $args['source'] : '';
        $plugin       = is_string($args['plugin'] ?? null) ? $args['plugin'] : '';

        $rows = [];
        foreach ($widget_types as $widget) {
            $row   = Widget_View::summary($widget);
            $entry = $catalog[ $row['name'] ] ?? null;

            $row['cataloged'] = null !== $entry;
            $row['purpose']   = $entry['purpose'] ?? null;

            if (! empty($args['tier']) && $row['tier'] !== $args['tier']) {
                continue;
            }

            if (! empty($args['category']) && ! in_array($args['category'], $row['categories'], true)) {
                continue;
            }

            if (is_bool($args['atomic'] ?? null) && $row['atomic'] !== $args['atomic']) {
                continue;
            }

            if ('' !== $source && $row['source'] !== $source) {
                continue;
            }

            if ('' !== $plugin && $row['plugin'] !== $plugin) {
                continue;
            }

            if (! empty($args['search']) && ! self::matches_search($row, (string) $args['search'])) {
                continue;
            }

            $rows[] = $row;
        }

        return [
            'widgets'          => $rows,
            'counts_by_source' => array_count_values(array_column($rows, 'source')),
        ];
    }

    private static function matches_search(array $row, string $search): bool
    {
        $needle = strtolower($search);

        if (
            false !== strpos(strtolower($row['name']), $needle)
            || false !== strpos(strtolower($row['title']), $needle)
        ) {
            return true;
        }

        $entry = Widget_Catalog::get($row['name']);
        foreach ($entry['keywords'] ?? [] as $keyword) {
            if (false !== strpos(strtolower($keyword), $needle)) {
                return true;
            }
        }

        return false;
    }
}
