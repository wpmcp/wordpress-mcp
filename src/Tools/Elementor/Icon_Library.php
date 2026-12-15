<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only search over Elementor's icon libraries (wpmcp-pro#29), served
 * by list-widgets when its `icons` argument is given. Each hit is a ready
 * {value, library, label} row for an Elementor icon control, built the way
 * Elementor's icon picker builds it: displayPrefix (else the prefix without
 * its first dash), a space, then prefix plus the icon name.
 *
 * Libraries: the Font Awesome tabs (fa-solid, fa-regular, fa-brands) and
 * Elementor's own eicons, then whatever Icons_Manager::get_icon_manager_tabs()
 * reports on top (Elementor Pro custom icon sets, Font Awesome Pro). The
 * native tabs are built here as well because Icons_Manager drops them
 * outside the editor when inline font icons are on.
 *
 * Icon lists are read from local files only: a tab's fetchJson URL is
 * mapped to its file under the Elementor assets, uploads or wp-content
 * folder, never fetched over HTTP. A tab whose list cannot be read is
 * skipped. Small Elementor Pro custom sets carry their icons inline.
 * @api pro
 */
final class Icon_Library
{
    /** @api pro */
    public const DEFAULT_LIMIT = 20;
    /** @api pro */
    public const MAX_LIMIT     = 100;

    /** Largest icon list file read, in bytes. */
    private const MAX_FILE_BYTES = 2097152;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $tabs;

    /** @var array<string, list<string>> */
    private array $names = [];

    /**
     * @param array<string, array<string, mixed>>|null $tabs Tabs keyed by library name; null reads Elementor's.
     * @api pro
     */
    public function __construct(?array $tabs = null)
    {
        $this->tabs = $tabs;
    }

    /**
     * @return array<string, array<string, mixed>>
     * @api pro
     */
    public function tabs(): array
    {
        if (null === $this->tabs) {
            // Callers run behind the Elementor runtime requires (list-widgets,
            // the Elementor write tools); the native tabs are empty only
            // when Elementor is not loaded, so its icon manager is not asked.
            $tabs = self::native_tabs();
            if ([] !== $tabs) {
                $tabs = array_replace($tabs, (array) \Elementor\Icons_Manager::get_icon_manager_tabs());
            }
            $this->tabs = [];
            foreach ($tabs as $key => $tab) {
                if (! is_array($tab)) {
                    continue;
                }
                $name = is_string($tab['name'] ?? null) ? $tab['name'] : (string) $key;
                $row  = [];
                foreach ($tab as $field => $setting) {
                    $row[ (string) $field ] = $setting;
                }
                $row['name']         = $name;
                $this->tabs[ $name ] = $row;
            }
        }

        return $this->tabs;
    }

    /**
     * @return list<string> Library names that have at least one readable icon.
     * @api pro
     */
    public function libraries(): array
    {
        return array_values(array_filter(
            array_map('strval', array_keys($this->tabs())),
            fn (string $library): bool => [] !== $this->names($library)
        ));
    }

    /**
     * Search icon names (or full class values) across libraries. Exact
     * matches rank first, then names that start with the query, then names
     * that contain it; ties keep library and file order.
     *
     * @return array{icons: list<array{value: string, library: string, label: string}>, total: int, libraries: list<string>}|\WP_Error
     * @api pro
     */
    public function search(string $query, string $library = '', int $limit = self::DEFAULT_LIMIT): array|\WP_Error
    {
        $libraries = $this->libraries();
        if ('' !== $library && ! in_array($library, $libraries, true)) {
            return new \WP_Error(
                'unknown_icon_library',
                "Unknown icon library '{$library}'.",
                [ 'status' => 400, 'libraries' => $libraries ]
            );
        }

        $limit  = max(1, min(self::MAX_LIMIT, $limit));
        $needle = strtolower(trim($query));
        $ranked = [ [], [], [] ];

        foreach ('' === $library ? $libraries : [ $library ] as $name) {
            $tab    = $this->tabs()[ $name ];
            $prefix = strtolower(self::field($tab, 'prefix'));
            foreach ($this->names($name) as $icon) {
                $value = self::value($tab, $icon);
                $rank  = self::rank($needle, strtolower($icon), strtolower($value), $prefix);
                if (null !== $rank) {
                    $ranked[ $rank ][] = [ 'value' => $value, 'library' => $name, 'label' => self::label($icon) ];
                }
            }
        }

        $hits = array_merge($ranked[0], $ranked[1], $ranked[2]);

        return [
            'icons'     => array_slice($hits, 0, $limit),
            'total'     => count($hits),
            'libraries' => $libraries,
        ];
    }

    /**
     * The icon names of one library, in file order.
     *
     * @return list<string>
     * @api pro
     */
    public function names(string $library): array
    {
        if (! isset($this->names[ $library ])) {
            $tab                     = $this->tabs()[ $library ] ?? null;
            $this->names[ $library ] = is_array($tab) ? self::read_names($tab) : [];
        }

        return $this->names[ $library ];
    }

    /**
     * The class value Elementor's icon picker stores for an icon.
     *
     * @param array<string, mixed> $tab
     * @api pro
     */
    public static function value(array $tab, string $icon): string
    {
        $prefix  = self::field($tab, 'prefix');
        $display = self::field($tab, 'displayPrefix');
        if ('' === $display) {
            $display = (string) preg_replace('/-/', '', $prefix, 1);
        }

        return trim($display . ' ' . $prefix . $icon);
    }

    /** @param array<string, mixed> $tab */
    private static function field(array $tab, string $field): string
    {
        return is_string($tab[ $field ] ?? null) ? $tab[ $field ] : '';
    }

    private static function label(string $icon): string
    {
        return ucwords(str_replace('-', ' ', $icon));
    }

    private static function rank(string $needle, string $icon, string $value, string $prefix): ?int
    {
        if ('' === $needle) {
            return 2;
        }
        if ($needle === $icon || $needle === $value || $needle === $prefix . $icon) {
            return 0;
        }
        if (str_starts_with($icon, $needle)) {
            return 1;
        }

        return str_contains($icon, $needle) || str_contains($value, $needle) ? 2 : null;
    }

    /**
     * Font Awesome and eicons, built from the Elementor install on disk.
     *
     * @return array<string, array<string, string>>
     */
    private static function native_tabs(): array
    {
        $assets = defined('ELEMENTOR_ASSETS_PATH') ? constant('ELEMENTOR_ASSETS_PATH') : null;
        if (! is_string($assets) || '' === $assets) {
            return [];
        }

        $lib  = $assets . 'lib/';
        $tabs = [];
        foreach ([ 'regular' => 'far', 'solid' => 'fas', 'brands' => 'fab' ] as $style => $display) {
            $tabs[ 'fa-' . $style ] = [
                'name'          => 'fa-' . $style,
                'label'         => 'Font Awesome - ' . ucfirst($style),
                'prefix'        => 'fa-',
                'displayPrefix' => $display,
                'json_path'     => $lib . 'font-awesome/js/' . $style . '.js',
            ];
        }
        $tabs['eicons'] = [
            'name'      => 'eicons',
            'label'     => 'Elementor Icons',
            'prefix'    => 'eicon-',
            'json_path' => $lib . 'eicons/eicons.json',
        ];

        return $tabs;
    }

    /**
     * @param array<string, mixed> $tab
     * @return list<string>
     */
    private static function read_names(array $tab): array
    {
        if (is_array($tab['icons'] ?? null) && [] !== $tab['icons']) {
            return self::names_from($tab['icons']);
        }

        $path = '' !== self::field($tab, 'json_path')
            ? self::field($tab, 'json_path')
            : self::local_path(self::field($tab, 'fetchJson'));
        if (null === $path || 1 !== preg_match('/\.(js|json)$/', $path) || ! is_readable($path)) {
            return [];
        }
        $size = filesize($path);
        if (false === $size || $size > self::MAX_FILE_BYTES) {
            return [];
        }

        $data = json_decode((string) file_get_contents($path), true); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local icon list file
        if (! is_array($data)) {
            return [];
        }

        return self::names_from(is_array($data['icons'] ?? null) ? $data['icons'] : $data);
    }

    /**
     * Icon names from a list (["phone", ...]), a map keyed by name
     * ({"phone": {...}}) or a list of one-key maps.
     *
     * @param array<mixed> $icons
     * @return list<string>
     */
    private static function names_from(array $icons): array
    {
        $list  = array_is_list($icons);
        $names = [];
        foreach ($icons as $key => $icon) {
            if ($list && is_string($icon)) {
                $name = $icon;
            } elseif ($list && is_array($icon) && [] !== $icon) {
                $name = (string) array_key_first($icon);
            } else {
                $name = (string) $key;
            }
            $name = trim($name, ": \t");
            if ('' !== $name) {
                $names[] = $name;
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Map an icon list URL to its file under the Elementor assets, uploads
     * or wp-content folder. Anything else is not read.
     */
    private static function local_path(string $url): ?string
    {
        if ('' === $url) {
            return null;
        }

        $roots      = [];
        $assets_url = defined('ELEMENTOR_ASSETS_URL') ? constant('ELEMENTOR_ASSETS_URL') : null;
        $assets_dir = defined('ELEMENTOR_ASSETS_PATH') ? constant('ELEMENTOR_ASSETS_PATH') : null;
        if (is_string($assets_url) && is_string($assets_dir)) {
            $roots[] = [ $assets_url, $assets_dir ];
        }
        $uploads = wp_get_upload_dir();
        if (false === $uploads['error'] || '' === $uploads['error']) {
            $roots[] = [ trailingslashit($uploads['baseurl']), trailingslashit($uploads['basedir']) ];
        }
        $roots[] = [ trailingslashit(content_url()), trailingslashit(WP_CONTENT_DIR) ];

        $bare = self::without_scheme((string) preg_replace('/[?#].*$/s', '', $url));
        foreach ($roots as [ $root_url, $root_path ]) {
            $root_bare = self::without_scheme($root_url);
            if (! str_starts_with($bare, $root_bare)) {
                continue;
            }
            $path = realpath($root_path . substr($bare, strlen($root_bare)));
            $base = realpath($root_path);
            if (false !== $path && false !== $base && str_starts_with($path, trailingslashit($base))) {
                return $path;
            }
        }

        return null;
    }

    private static function without_scheme(string $url): string
    {
        return (string) preg_replace('#^https?:#i', '', $url);
    }
}
