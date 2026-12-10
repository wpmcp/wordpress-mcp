<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Adapter;

use WPMCP\Api\V1\Attribute\Provides;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetSmartFilters in WordPress (wpmcp-pro#329). Reads and writes go through
 * jet_smart_filters()->services->filter (get(), update()), the service its
 * own REST endpoint jet-smart-filters-api/v1/filter calls. The setting
 * definitions come from Jet_Smart_Filters_Admin_Data::settings(), loaded the
 * way that service loads it when the admin is not (a REST or MCP request).
 * Verified against JetSmartFilters 3.8.8.
 */
#[Provides(Filter_Store::class)]
final class Wp_Filter_Store implements Filter_Store
{
    /** Meta keys a filter may be found under in content. */
    private const CONTENT_META = [ '_elementor_data', '_bricks_page_content_2' ];

    private ?object $admin_data = null;

    public function present(): bool
    {
        return function_exists('jet_smart_filters');
    }

    /** @return array{total: int, items: list<array<string, mixed>>} */
    public function list(int $offset, int $limit, string $type = ''): array
    {
        $args = [
            'post_type'      => self::POST_TYPE,
            'post_status'    => [ 'publish', 'draft', 'pending', 'private' ],
            'posts_per_page' => $limit,
            'offset'         => $offset,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => false,
        ];
        if ('' !== $type) {
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- filters are a handful of posts; the type lives only in meta.
            $args['meta_query'] = [ [ 'key' => '_filter_type', 'value' => $type ] ];
        }
        $query = new \WP_Query($args);
        $items = [];
        foreach (is_array($query->posts) ? $query->posts : [] as $post) {
            if (! $post instanceof \WP_Post) {
                continue;
            }
            $items[] = [
                'id'          => $post->ID,
                'title'       => $post->post_title,
                'status'      => $post->post_status,
                'type'        => self::meta_text($post->ID, '_filter_type'),
                'data_source' => self::meta_text($post->ID, '_data_source'),
                'query_var'   => self::meta_text($post->ID, '_query_var'),
            ];
        }
        return [ 'total' => $query->found_posts, 'items' => $items ];
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        $service = $this->service();
        if (null === $service || '' === $this->status($id) || ! method_exists($service, 'get')) {
            return null;
        }
        $filter = $service->get($id);
        if (! is_array($filter)) {
            return null;
        }
        $out = [];
        foreach ($filter as $key => $value) {
            $out[ (string) $key ] = $value;
        }
        return $out;
    }

    /** @return list<int> */
    public function created_with(string $token): array
    {
        if ('' === $token) {
            return [];
        }
        $ids = get_posts([
            'post_type'        => self::POST_TYPE,
            'post_status'      => [ 'publish', 'draft', 'pending', 'private', 'future', 'trash' ],
            'numberposts'      => 10,
            'fields'           => 'ids',
            'orderby'          => 'ID',
            'order'            => 'ASC',
            'suppress_filters' => true,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one lookup per undo, by a unique token.
            'meta_key'         => self::CREATE_TOKEN_META,
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
            'meta_value'       => $token,
        ]);
        return array_values(array_map('intval', $ids));
    }

    public function status(int $id): string
    {
        $post = get_post($id);
        return $post instanceof \WP_Post && self::POST_TYPE === $post->post_type ? $post->post_status : '';
    }

    /** @return array<string, array<string, mixed>> */
    public function settings(): array
    {
        $data   = $this->admin_data();
        $groups = null !== $data && method_exists($data, 'settings') ? $data->settings() : [];
        $out    = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $settings = is_array($group) ? ($group['settings'] ?? []) : [];
            foreach (is_array($settings) ? $settings : [] as $key => $setting) {
                if (! is_array($setting)) {
                    continue;
                }
                $entry = [
                    'type'  => is_string($setting['type'] ?? null) ? $setting['type'] : 'text',
                    'title' => is_string($setting['title'] ?? null) ? $setting['title'] : (string) $key,
                ];
                $options = $setting['options'] ?? null;
                if (is_array($options) && [] !== $options) {
                    $entry['options'] = self::option_keys($options);
                }
                if (is_array($setting['conditions'] ?? null)) {
                    $entry['conditions'] = $setting['conditions'];
                }
                $out[ (string) $key ] = $entry;
            }
        }
        return $out;
    }

    /** @return array<string, string> */
    public function types(): array
    {
        $data  = $this->admin_data();
        $types = null !== $data && method_exists($data, 'types') ? $data->types() : [];
        $out   = [];
        foreach (is_array($types) ? $types : [] as $id => $type) {
            $label           = is_array($type) ? ($type['label'] ?? $id) : $type;
            $out[ (string) $id ] = is_scalar($label) ? (string) $label : (string) $id;
        }
        return $out;
    }

    /** @return array<string, string> */
    public function sources(): array
    {
        $data    = $this->admin_data();
        $sources = null !== $data && method_exists($data, 'sources') ? $data->sources() : [];
        $out     = [];
        foreach (is_array($sources) ? $sources : [] as $id => $label) {
            $out[ (string) $id ] = is_scalar($label) ? (string) $label : (string) $id;
        }
        return $out;
    }

    /** @param array<string, mixed> $changes */
    public function update(int $id, array $changes): bool
    {
        $service = $this->service();
        if (null === $service || ! method_exists($service, 'update')) {
            return false;
        }
        $result = $service->update($id, wp_slash($changes));
        return is_int($result) && $result > 0;
    }

    /**
     * Through JetSmartFilters' own bulk trash (services->filters->move_to_trash,
     * what its filter list's Move to Trash calls), which moves published
     * filters only.
     */
    public function trash(int $id): bool
    {
        $engine   = $this->engine();
        $services = null === $engine ? null : ($engine->services ?? null);
        $filters  = is_object($services) ? ($services->filters ?? null) : null;
        if (! is_object($filters) || ! method_exists($filters, 'move_to_trash')) {
            return false;
        }
        $moved = $filters->move_to_trash([ $id ]);
        clean_post_cache($id);
        return 1 === $moved;
    }

    /** @return list<array{id: int, title: string, type: string, status: string}> */
    public function usage(int $id, int $limit): array
    {
        global $wpdb;
        if (! $wpdb instanceof \wpdb) {
            return [];
        }
        $needles = [ '"filter_id":"' . $id . '"', '"filter_id":' . $id . ',', '"filter_id":' . $id . '}', '"filter_id":["' . $id . '"' ];
        $likes   = [];
        foreach ($needles as $needle) {
            $likes[] = '%' . $wpdb->esc_like($needle) . '%';
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a bounded content scan of posts and their page-builder meta.
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT DISTINCT p.ID FROM %i p LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key IN (%s, %s)
                WHERE p.post_type NOT IN (%s, %s) AND p.post_status <> %s
                AND (p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s OR p.post_content LIKE %s
                OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s)
                ORDER BY p.ID LIMIT %d',
                $wpdb->posts,
                $wpdb->postmeta,
                self::CONTENT_META[0],
                self::CONTENT_META[1],
                'revision',
                self::POST_TYPE,
                'trash',
                $likes[0],
                $likes[1],
                $likes[2],
                $likes[3],
                $likes[0],
                $likes[1],
                $likes[2],
                $likes[3],
                $limit
            )
        );
        // phpcs:enable
        $out = [];
        foreach ($ids as $found) {
            $post = get_post((int) $found);
            if ($post instanceof \WP_Post) {
                $out[] = [ 'id' => $post->ID, 'title' => $post->post_title, 'type' => $post->post_type, 'status' => $post->post_status ];
            }
        }
        return $out;
    }

    /**
     * The keys of a choice setting's options, a group's ({label, options})
     * included.
     *
     * @param array<mixed> $options
     * @return list<string>
     */
    private static function option_keys(array $options): array
    {
        $keys = [];
        foreach ($options as $key => $option) {
            if (is_array($option) && is_array($option['options'] ?? null)) {
                $keys = array_merge($keys, array_map(static fn (int|string $k): string => (string) $k, array_keys($option['options'])));
                continue;
            }
            $keys[] = (string) $key;
        }
        return $keys;
    }

    private static function meta_text(int $id, string $key): string
    {
        $value = get_post_meta($id, $key, true);
        return is_scalar($value) ? (string) $value : '';
    }

    private function engine(): ?object
    {
        if (! function_exists('jet_smart_filters')) {
            return null;
        }
        $engine = jet_smart_filters();
        return is_object($engine) ? $engine : null;
    }

    private function service(): ?object
    {
        $engine   = $this->engine();
        $services = null === $engine ? null : ($engine->services ?? null);
        $filter   = is_object($services) ? ($services->filter ?? null) : null;
        return is_object($filter) ? $filter : null;
    }

    /** JetSmartFilters' admin data, loaded as its filter service loads it outside wp-admin. */
    private function admin_data(): ?object
    {
        if (null !== $this->admin_data) {
            return $this->admin_data;
        }
        $engine = $this->engine();
        if (null === $engine) {
            return null;
        }
        $admin = $engine->admin ?? null;
        $data  = is_object($admin) ? ($admin->data ?? null) : null;
        if (! is_object($data)) {
            if (! class_exists('Jet_Smart_Filters_Admin_Data') && method_exists($engine, 'plugin_path')) {
                $file = $engine->plugin_path('admin/includes/data.php');
                if (is_string($file) && is_readable($file)) {
                    require_once $file;
                }
            }
            $data = class_exists('Jet_Smart_Filters_Admin_Data') ? new \Jet_Smart_Filters_Admin_Data() : null;
        }
        $this->admin_data = is_object($data) ? $data : null;
        return $this->admin_data;
    }
}
