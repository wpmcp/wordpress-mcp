<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\Tools\Builders\Elementor_Cache;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Persist a template's display conditions the way Elementor's own UI does.
 *
 * Elementor Pro's theme-builder conditions manager writes `_elementor_conditions`
 * and rebuilds its location cache. It only takes theme documents, so for any
 * other template (or an Elementor Pro without the manager) the same meta is
 * written directly in Elementor's slash-string format. Either way the
 * location cache is rebuilt afterwards (Elementor_Cache::
 * rebuild_theme_conditions()), since Elementor Pro renders from that cache,
 * never from the meta. The tools that call this refuse first when Elementor
 * Pro is not active (Elementor_Pro_Requirement).
 *
 * validate() checks each condition's type, name and sub-condition against the
 * names Elementor Pro's conditions manager registered (wpmcp-pro#764). Pro
 * skips a stored condition whose name it does not know, so a typo would be
 * stored and the template would silently never show. It also checks that an
 * id a condition names (include/singular/page/12) is an existing object of
 * the type the sub-condition expects (wpmcp-pro#766).
 * @api pro
 */
final class Template_Conditions
{
    /**
     * Test-only stand-in for Elementor Pro's get_conditions_config().
     *
     * @var array<mixed>|null
     */
    private static ?array $config_for_tests = null;

    /**
     * @param array<int,string>|null $names registered names, each with an empty config.
     *
     * @api pro
     */
    public static function set_names_for_tests(?array $names): void
    {
        self::$config_for_tests = null === $names ? null : array_fill_keys($names, []);
    }

    /**
     * @param array<mixed>|null $config keyed by condition name, the shape get_conditions_config() returns.
     *
     * @api pro
     */
    public static function set_config_for_tests(?array $config): void
    {
        self::$config_for_tests = $config;
    }

    /**
     * Elementor Pro's conditions config keyed by condition name (label,
     * sub_conditions, controls), or null when it cannot be read (no
     * conditions manager, or none registered yet).
     *
     * @return array<mixed>|null
     * @api pro
     */
    public static function config(): ?array
    {
        if (defined('WPMCP_TESTING') && WPMCP_TESTING && null !== self::$config_for_tests) {
            return self::$config_for_tests;
        }

        $manager = Elementor_Cache::theme_conditions_manager();
        if (null === $manager || ! method_exists($manager, 'get_conditions_config')) {
            return null;
        }

        try {
            $config = $manager->get_conditions_config();
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($config) && [] !== $config ? $config : null;
    }

    /**
     * The condition names Elementor Pro registered (general, archive,
     * singular, post, in_category, ...), or null when they cannot be read:
     * then only the type is checked.
     *
     * @param array<mixed>|null $config already read, to save a second read.
     * @return array<int,string>|null
     * @api pro
     */
    public static function registered_names(?array $config = null): ?array
    {
        $config = $config ?? self::config();
        if (null === $config) {
            return null;
        }

        $names = [];
        foreach (array_keys($config) as $name) {
            $names[] = (string) $name;
        }

        return $names;
    }

    /**
     * What the id of a sub-condition points at, read from the first of its
     * controls with an autocomplete: object post, tax or author, plus the
     * post_type or taxonomy its query narrows to. Null when the sub-condition
     * takes no id or the config cannot be read (wpmcp-pro#766).
     *
     * @param array<mixed>|null $config already read, to save a second read.
     * @return array{object:string,post_type:array<int,string>,taxonomy:string}|null
     * @api pro
     */
    public static function id_target(string $sub_name, ?array $config = null): ?array
    {
        $config   = $config ?? self::config();
        $entry    = $config[ $sub_name ] ?? null;
        $controls = is_array($entry) ? ($entry['controls'] ?? null) : null;
        if (! is_array($controls)) {
            return null;
        }

        foreach ($controls as $control) {
            $auto = is_array($control) ? ($control['autocomplete'] ?? null) : null;
            if (! is_array($auto) || ! is_string($auto['object'] ?? null)) {
                continue;
            }
            $query     = is_array($auto['query'] ?? null) ? $auto['query'] : [];
            $types     = $query['post_type'] ?? [];
            $post_type = [];
            foreach (is_array($types) ? $types : [$types] as $type) {
                if (is_string($type) && '' !== $type) {
                    $post_type[] = $type;
                }
            }
            $taxonomy = is_string($query['taxonomy'] ?? null) ? $query['taxonomy'] : '';

            return ['object' => $auto['object'], 'post_type' => $post_type, 'taxonomy' => $taxonomy];
        }

        return null;
    }

    /**
     * Refuse a condition Elementor Pro would skip or misread: a type other
     * than include or exclude (Pro reads anything but "include" as an
     * exclusion), or a name or sub-condition it never registered. The error
     * names the nearest valid condition.
     *
     * @param array<mixed> $conditions already-normalized slash strings.
     * @api pro
     */
    public static function validate(array $conditions): ?\WP_Error
    {
        $config = self::config();
        $names  = null === $config ? null : self::registered_names($config);

        foreach ($conditions as $condition) {
            if (! is_string($condition)) {
                continue;
            }
            $parts = explode('/', $condition);
            $fixed = $parts;
            $bad   = null;

            if (! in_array($parts[0], ['include', 'exclude'], true)) {
                $bad      = $parts[0];
                $fixed[0] = self::nearest($parts[0], ['include', 'exclude']);
            }
            if (null !== $names) {
                foreach ([1, 2] as $i) {
                    if (isset($parts[ $i ]) && ! in_array($parts[ $i ], $names, true)) {
                        $bad        = $bad ?? $parts[ $i ];
                        $fixed[ $i ] = self::nearest($parts[ $i ], $names);
                    }
                }
            }

            if (null === $bad) {
                $target = self::check_target($parts, $condition, $config);
                if (null !== $target) {
                    return $target;
                }
                continue;
            }

            $hint = implode('/', $fixed);
            return new \WP_Error(
                'unknown_condition',
                "Unknown display condition '{$bad}' in '{$condition}': Elementor Pro would skip it and the template would never show. Did you mean '{$hint}'? Nothing was written.",
                ['condition' => $condition, 'suggestion' => $hint]
            );
        }

        return null;
    }

    /**
     * Refuse a condition whose id (the fourth part) names nothing of the type
     * its sub-condition expects: a deleted or trashed post, a post of another
     * type, a term of another taxonomy, or no such user (wpmcp-pro#766).
     * Elementor Pro would store it and the template would never show there.
     *
     * @param array<int,string> $parts
     * @param array<mixed>|null $config
     */
    private static function check_target(array $parts, string $condition, ?array $config): ?\WP_Error
    {
        $raw = $parts[3] ?? '';
        if ('' === $raw || null === $config) {
            return null;
        }
        $target = self::id_target($parts[2] ?? '', $config);
        if (null === $target) {
            return null;
        }

        $id = ctype_digit($raw) ? (int) $raw : 0;
        if ('post' === $target['object']) {
            $expected = [] !== $target['post_type'] ? implode(' or ', $target['post_type']) : 'post';
            $post     = $id > 0 ? get_post($id) : null;
            $found    = $post instanceof \WP_Post && 'trash' !== $post->post_status
                && ([] === $target['post_type'] || in_array($post->post_type, $target['post_type'], true));
        } elseif ('tax' === $target['object']) {
            $expected = '' !== $target['taxonomy'] ? $target['taxonomy'] . ' term' : 'term';
            $term     = $id > 0 ? get_term($id) : null;
            $found    = $term instanceof \WP_Term && ('' === $target['taxonomy'] || $term->taxonomy === $target['taxonomy']);
        } elseif (in_array($target['object'], ['author', 'user'], true)) {
            $expected = 'author';
            $found    = $id > 0 && false !== get_userdata($id);
        } else {
            return null;
        }

        if ($found) {
            return null;
        }

        return new \WP_Error(
            'invalid_condition_target',
            "Display condition '{$condition}' points at {$raw}, which is not an existing {$expected}: Elementor Pro would store it and the template would never show there. Nothing was written.",
            ['condition' => $condition, 'id' => $raw, 'expected' => $expected]
        );
    }

    /** @param array<int,string> $candidates */
    private static function nearest(string $word, array $candidates): string
    {
        $best      = $candidates[0] ?? $word;
        $best_dist = PHP_INT_MAX;
        foreach ($candidates as $candidate) {
            $dist = levenshtein(strtolower($word), strtolower($candidate));
            if ($dist >= $best_dist) {
                continue;
            }
            $best      = $candidate;
            $best_dist = $dist;
        }

        return $best;
    }

    /**
     * @param array<int,string> $conditions already-normalized slash strings.
     * @api pro
     */
    public static function save(int $post_id, array $conditions): void
    {
        $manager = Elementor_Cache::theme_conditions_manager();
        $saved   = false;
        if (null !== $manager && method_exists($manager, 'save_conditions')) {
            $parts = array_map(static fn (string $c) => explode('/', $c), $conditions);
            $saved = (bool) $manager->save_conditions($post_id, $parts);
        }

        if (! $saved) {
            if ([] === $conditions) {
                delete_post_meta($post_id, '_elementor_conditions');
            } else {
                update_post_meta($post_id, '_elementor_conditions', $conditions);
            }
        }

        Elementor_Cache::rebuild_theme_conditions();
    }
}
