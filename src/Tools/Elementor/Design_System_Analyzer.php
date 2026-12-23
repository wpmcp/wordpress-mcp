<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\Tools\Context\Elementor_Snapshot_Walk;
use WPMCP\Tools\Context\Elementor_Token_Scan;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Site-wide Elementor design-system report behind get-global-settings
 * `analyze: true` (wpmcp-pro#26). Read only: it never writes a post, meta
 * or option.
 *
 * One call scans at most a page cap of Elementor pages (offset `cursor`,
 * `next_cursor` while more remain), skipping the kit, revisions, trashed and
 * auto-draft posts. Per batch it reports:
 *
 * - hard_coded: colours and fonts set as literals instead of kit globals,
 *   with post and element ids (#772, Elementor_Token_Scan per page);
 * - usage / unused: how often each kit colour and typography token is bound
 *   through `__globals__`, and the tokens nothing binds (#777);
 * - near_duplicates: colours in use (kit and literal) closer than a CIE76
 *   delta E of 3, each group with the token or colour to keep (#788);
 * - font_sizes / spacing: the size and spacing values in use with their
 *   units and counts (#789).
 *
 * Elementor 4 atomic elements keep those values in typed styles, read by
 * Atomic_Style_Scan (wordpress-mcp#1905).
 *
 * guide() turns the same scan into a compact text guide capped near 6 KB (#790).
 *
 * @phpstan-type Row array{post_id:int, element_id:string, setting:string, value:string}
 * @phpstan-type Group array{colors:list<string>, use:string}
 * @phpstan-type Scan array{pages:int, hard:list<Row>, usage:array<string,array<string,int>>, near:list<Group>, sizes:array<string,int>, spacing:array<string,int>, next:?int}
 */
final class Design_System_Analyzer
{
    /** Pages per call; the `wpmcp_design_scan_page_cap` filter can lower or raise it (1 to 500). */
    private const PAGE_CAP = 50;

    /** Hard-coded rows returned per call; hard_coded_total gives the full count. */
    private const MAX_ROWS = 200;

    /** Distinct colours compared for near duplicates (the comparison is quadratic). */
    private const MAX_COLOURS = 400;

    /** CIE76 delta E under which two colours read as the same colour. */
    private const DELTA_E = 3.0;

    /** Guide size cap in bytes. */
    private const GUIDE_BYTES = 6000;

    /** @return array<string,mixed> */
    public static function report(int $kit_id, int $cursor): array
    {
        $scan   = self::scan($kit_id, $cursor);
        $unused = [];
        foreach ($scan['usage'] as $group => $counts) {
            $unused[$group] = array_keys(array_filter($counts, static fn (int $n): bool => 0 === $n));
        }

        $out = [
            'pages_scanned'   => $scan['pages'],
            'hard_coded'      => array_slice($scan['hard'], 0, self::MAX_ROWS),
            'usage'           => array_map([self::class, 'object'], $scan['usage']),
            'unused'          => $unused,
            'near_duplicates' => $scan['near'],
            'font_sizes'      => self::object($scan['sizes']),
            'spacing'         => self::object($scan['spacing']),
        ];
        if (count($scan['hard']) > self::MAX_ROWS) {
            $out['hard_coded_total'] = count($scan['hard']);
        }
        if (null !== $scan['next']) {
            $out['next_cursor'] = $scan['next'];
        }
        return $out;
    }

    /**
     * A compact text guide: palette with roles, typography, type and
     * spacing scales, the global class catalogue and three rules, cut at
     * about 6 KB with a note when longer.
     *
     * @return array{guide:string, truncated:bool, next_cursor?:int}
     */
    public static function guide(int $kit_id, int $cursor): array
    {
        $scan  = self::scan($kit_id, $cursor);
        $kit   = Elementor_Kit_Data::view($kit_id);
        $lines = ["Design guide, Elementor kit {$kit_id}", 'Palette (bind as globals/colors?id=<id>):'];
        foreach (self::tokens($kit, 'colors') as $token) {
            $id      = self::str($token['_id'] ?? '');
            $uses    = $scan['usage']['colors'][$id] ?? 0;
            $lines[] = "- {$id} (" . self::str($token['title'] ?? '') . '): ' . self::str($token['color'] ?? '') . ", {$uses} uses";
        }
        $lines[] = 'Typography (bind as globals/typography?id=<id>):';
        foreach (self::tokens($kit, 'typography') as $token) {
            $size    = is_array($token['typography_font_size'] ?? null) ? self::measure($token['typography_font_size']['size'] ?? '', $token['typography_font_size']['unit'] ?? 'px') : '';
            $parts   = array_filter([self::str($token['typography_font_family'] ?? ''), self::str($token['typography_font_weight'] ?? ''), $size], static fn (string $p): bool => '' !== $p);
            $lines[] = '- ' . self::str($token['_id'] ?? '') . ' (' . self::str($token['title'] ?? '') . ')' . ([] === $parts ? '' : ': ' . implode(' ', $parts));
        }
        $lines[] = 'Type scale in use: ' . self::scale($scan['sizes']);
        $lines[] = 'Spacing in use: ' . self::scale($scan['spacing']);

        $classes = Global_Classes_Store::read();
        if (is_array($classes) && [] !== $classes['items']) {
            $labels = [];
            foreach ([] !== $classes['order'] ? $classes['order'] : array_keys($classes['items']) as $id) {
                $labels[] = self::str($classes['items'][$id]['label'] ?? $id);
            }
            $lines[] = 'Global classes: ' . implode(', ', $labels);
        }
        foreach ($scan['near'] as $group) {
            $lines[] = 'Near duplicates: ' . implode(' ', $group['colors']) . ", use {$group['use']}";
        }
        if ([] !== $scan['hard']) {
            $lines[] = 'Hard-coded: ' . count($scan['hard']) . ' colour or font settings bypass the globals (analyze lists them)';
        }
        $lines[] = 'Rules:';
        $lines[] = '1. Bind colours and fonts to the kit globals above; never set a literal value.';
        $lines[] = '2. Take font sizes and spacing from the scales above; add a step only when none fits.';
        $lines[] = '3. Reuse a global class or kit style before styling one element on its own.';

        $out  = ['guide' => implode("\n", $lines), 'truncated' => false];
        if (strlen($out['guide']) > self::GUIDE_BYTES) {
            $note = "\n[guide truncated at about 6 KB; analyze without format returns the full report]";
            $cut  = substr($out['guide'], 0, self::GUIDE_BYTES - strlen($note));
            $nl   = strrpos($cut, "\n");
            $out  = ['guide' => (false === $nl ? $cut : substr($cut, 0, $nl)) . $note, 'truncated' => true];
        }
        if (null !== $scan['next']) {
            $out['next_cursor'] = $scan['next'];
        }
        return $out;
    }

    /** @return Scan */
    private static function scan(int $kit_id, int $cursor): array
    {
        $cursor = max(0, $cursor);
        $filter = apply_filters('wpmcp_design_scan_page_cap', self::PAGE_CAP);
        $cap    = max(1, min(500, is_numeric($filter) ? (int) $filter : self::PAGE_CAP));
        $ids    = self::page_ids($kit_id, $cursor, $cap + 1);
        $more   = count($ids) > $cap;
        $ids    = array_slice($ids, 0, $cap);

        $kit     = Elementor_Kit_Data::view($kit_id);
        $usage   = ['colors' => self::token_ids($kit, 'colors'), 'typography' => self::token_ids($kit, 'typography')];
        $hard    = [];
        $sizes   = [];
        $spacing = [];

        // The kit's own bindings (button colours and the like) are uses too;
        // counted once, on the first batch.
        if (0 === $cursor) {
            self::count_bindings(Elementor_Kit_Data::settings($kit_id), $usage);
        }

        foreach ($ids as $post_id) {
            if (! current_user_can('read_post', $post_id)) {
                continue;
            }
            $tree     = Elementor_Page_Data::get($post_id);
            $elements = Elementor_Snapshot_Walk::elements($tree);
            $atomic   = Atomic_Style_Scan::scan($tree);
            foreach ($atomic['hard'] as $row) {
                $hard[] = ['post_id' => $post_id, 'element_id' => $row['element_id'], 'setting' => $row['setting'], 'value' => $row['value']];
            }
            self::count_measures($atomic['sizes'], $sizes);
            self::count_measures($atomic['spacing'], $spacing);
            foreach (Elementor_Token_Scan::hard_coded($elements) as $row) {
                $hard[] = ['post_id' => $post_id, 'element_id' => $row['element_id'], 'setting' => $row['setting'], 'value' => $row['value']];
            }
            foreach ($elements as $element) {
                self::count_bindings($element['settings'], $usage);
                self::collect_scales($element['settings'], $sizes, $spacing);
            }
        }
        arsort($sizes);
        arsort($spacing);

        return [
            'pages'   => count($ids),
            'hard'    => $hard,
            'usage'   => $usage,
            'near'    => self::near_duplicates($kit, $hard),
            'sizes'   => $sizes,
            'spacing' => $spacing,
            'next'    => $more ? $cursor + $cap : null,
        ];
    }

    /** @return list<int> Elementor-built post ids, kit and revisions excluded, trashed and auto-drafts skipped. */
    private static function page_ids(int $kit_id, int $offset, int $limit): array
    {
        $query = new \WP_Query([
            'post_type'              => array_values(array_diff(get_post_types(), ['revision'])),
            'post_status'            => array_values(array_diff(get_post_stati(), ['trash', 'auto-draft', 'inherit'])),
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Elementor marks the pages it builds only in postmeta; bounded by posts_per_page (page cap, at most 501) and fields=ids.
            'meta_query'             => [['key' => '_elementor_edit_mode', 'value' => 'builder']],
            'post__not_in'           => [$kit_id],
            'orderby'                => 'ID',
            'order'                  => 'ASC',
            'posts_per_page'         => $limit,
            'offset'                 => $offset,
            'fields'                 => 'ids',
            'no_found_rows'          => true,
            // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- site-wide design-system scan: a language filter (Polylang, WPML) or another plugin's posts_* filter must not hide Elementor pages from the report.
            'suppress_filters'       => true,
            'update_post_term_cache' => false,
        ]);
        $ids = [];
        foreach ((array) $query->posts as $post) {
            $ids[] = $post instanceof \WP_Post ? $post->ID : $post;
        }
        return $ids;
    }

    /**
     * The kit's system and custom tokens of one group, entries that are arrays only.
     *
     * @param array<mixed> $kit
     * @return list<array<mixed>>
     */
    private static function tokens(array $kit, string $group): array
    {
        $out = [];
        foreach (['system_' . $group, 'custom_' . $group] as $key) {
            if (! is_array($kit[$key] ?? null)) {
                continue;
            }
            foreach ($kit[$key] as $token) {
                if (is_array($token) && isset($token['_id']) && is_scalar($token['_id'])) {
                    $out[] = $token;
                }
            }
        }
        return $out;
    }

    /**
     * @param array<mixed> $kit
     * @return array<string,int> Every kit token id of the group at 0.
     */
    private static function token_ids(array $kit, string $group): array
    {
        $out = [];
        foreach (self::tokens($kit, $group) as $token) {
            $out[self::str($token['_id'] ?? '')] = 0;
        }
        return $out;
    }

    /**
     * Count `__globals__` bindings (globals/colors?id=x, globals/typography?id=x).
     *
     * @param array<mixed> $settings
     * @param array<string,array<string,int>> $usage
     */
    private static function count_bindings(array $settings, array &$usage): void
    {
        if (! is_array($settings['__globals__'] ?? null)) {
            return;
        }
        foreach ($settings['__globals__'] as $ref) {
            if (is_string($ref) && 1 === preg_match('#^globals/(colors|typography)\?id=([A-Za-z0-9_-]+)$#', $ref, $m)) {
                $usage[$m[1]][$m[2]] = ($usage[$m[1]][$m[2]] ?? 0) + 1;
            }
        }
    }

    /**
     * Font sizes (`*font_size*` sliders) and spacing (margin and padding
     * sides, gaps) in use, as "<size><unit>" => count. Zero is skipped: it is
     * no step of a scale.
     *
     * @param array<mixed> $settings
     * @param array<string,int> $sizes
     * @param array<string,int> $spacing
     */
    private static function collect_scales(array $settings, array &$sizes, array &$spacing): void
    {
        foreach ($settings as $key => $value) {
            if (! is_string($key) || ! is_array($value)) {
                continue;
            }
            $unit = $value['unit'] ?? 'px';
            if (1 === preg_match('/(^|_)font_size(_|$)/', $key)) {
                $measure = self::measure($value['size'] ?? '', $unit);
                if ('' !== $measure) {
                    $sizes[$measure] = ($sizes[$measure] ?? 0) + 1;
                }
                continue;
            }
            if (1 === preg_match('/(^|_)(margin|padding)(_|$)/', $key)) {
                $values = [$value['top'] ?? '', $value['right'] ?? '', $value['bottom'] ?? '', $value['left'] ?? ''];
            } elseif (1 === preg_match('/(^|_)(gap|gaps|space_between)(_|$)/', $key)) {
                $values = isset($value['column']) || isset($value['row']) ? [$value['column'] ?? '', $value['row'] ?? ''] : [$value['size'] ?? ''];
            } else {
                continue;
            }
            foreach ($values as $raw) {
                $measure = self::measure($raw, $unit);
                if ('' !== $measure) {
                    $spacing[$measure] = ($spacing[$measure] ?? 0) + 1;
                }
            }
        }
    }

    /**
     * @param list<array{mixed, mixed}> $measures size and unit
     * @param array<string,int> $counts
     */
    private static function count_measures(array $measures, array &$counts): void
    {
        foreach ($measures as [$size, $unit]) {
            $measure = self::measure($size, $unit);
            if ('' !== $measure) {
                $counts[$measure] = ($counts[$measure] ?? 0) + 1;
            }
        }
    }

    /** "16px" from 16 and px; '' for empty, non-numeric or zero sizes. */
    private static function measure(mixed $size, mixed $unit): string
    {
        if (! is_numeric($size) || 0.0 === (float) $size) {
            return '';
        }
        $unit = is_string($unit) && '' !== $unit ? $unit : 'px';
        return (string) ($size + 0) . $unit;
    }

    /** @param array<string,int> $counts */
    private static function scale(array $counts): string
    {
        if ([] === $counts) {
            return 'none';
        }
        $out = [];
        foreach ($counts as $measure => $n) {
            $out[] = "{$measure} x{$n}";
        }
        return implode(', ', $out);
    }

    /**
     * Groups of colours in use closer than DELTA_E, each with what to keep:
     * the kit token id when the group holds one, else its most used colour.
     *
     * @param array<mixed> $kit
     * @param list<Row> $hard
     * @return list<Group>
     */
    private static function near_duplicates(array $kit, array $hard): array
    {
        /** @var array<string,array{token:?string, uses:int}> $colours */
        $colours = [];
        foreach (self::tokens($kit, 'colors') as $token) {
            $hex = self::hex(self::str($token['color'] ?? ''));
            if (null !== $hex && ! isset($colours[$hex])) {
                $colours[$hex] = ['token' => self::str($token['_id'] ?? ''), 'uses' => 0];
            }
        }
        foreach ($hard as $row) {
            $hex = self::hex($row['value']);
            if (null === $hex) {
                continue;
            }
            $colours[$hex] ??= ['token' => null, 'uses' => 0];
            ++$colours[$hex]['uses'];
        }
        $colours = array_slice($colours, 0, self::MAX_COLOURS, true);
        $hexes   = array_map('strval', array_keys($colours));
        $count   = count($hexes);
        if ($count < 2) {
            return [];
        }

        $labs   = array_map(static fn (string $hex): array => self::lab($hex), $hexes);
        $parent = range(0, $count - 1);
        $find   = static function (int $i) use (&$parent): int {
            while ($parent[$i] !== $i) {
                $i = $parent[$i] = $parent[$parent[$i]];
            }
            return $i;
        };
        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                [$a, $b] = [$labs[$i], $labs[$j]];
                if (sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2) < self::DELTA_E) {
                    $parent[$find($j)] = $find($i);
                }
            }
        }

        $groups = [];
        foreach ($hexes as $i => $hex) {
            $groups[$find($i)][] = $hex;
        }
        $out = [];
        foreach ($groups as $members) {
            if (count($members) < 2) {
                continue;
            }
            $use = null;
            foreach ($members as $hex) {
                if (null !== $colours[$hex]['token']) {
                    $use = $colours[$hex]['token'];
                    break;
                }
            }
            if (null === $use) {
                usort($members, static fn (string $x, string $y): int => $colours[$y]['uses'] <=> $colours[$x]['uses']);
                $use = $members[0];
            }
            $out[] = ['colors' => $members, 'use' => $use];
        }
        return $out;
    }

    /** "#RRGGBB" for a hex or rgb() colour (opaque only), else null. */
    private static function hex(string $value): ?string
    {
        $value = strtoupper(trim($value));
        if (1 === preg_match('/^#([0-9A-F])([0-9A-F])([0-9A-F])$/', $value, $m)) {
            return "#{$m[1]}{$m[1]}{$m[2]}{$m[2]}{$m[3]}{$m[3]}";
        }
        if (1 === preg_match('/^#([0-9A-F]{6})(FF)?$/', $value, $m)) {
            return '#' . $m[1];
        }
        if (1 === preg_match('/^RGBA?\(\s*(\d{1,3})\s*[,\s]\s*(\d{1,3})\s*[,\s]\s*(\d{1,3})\s*(?:[,\/]\s*1(?:\.0+)?\s*)?\)$/', $value, $m)) {
            return sprintf('#%02X%02X%02X', min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3]));
        }
        return null;
    }

    /** @return array{0:float,1:float,2:float} CIE L*a*b* (D65) of an sRGB "#RRGGBB". */
    private static function lab(string $hex): array
    {
        $rgb = [];
        foreach ([1, 3, 5] as $at) {
            $c     = (int) hexdec(substr($hex, $at, 2)) / 255;
            $rgb[] = $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }
        [$r, $g, $b] = $rgb;
        $f = array_map(
            static fn (float $t): float => $t > 0.008856 ? $t ** (1 / 3) : 7.787 * $t + 16 / 116,
            [
                ($r * 0.4124 + $g * 0.3576 + $b * 0.1805) / 0.95047,
                $r * 0.2126 + $g * 0.7152 + $b * 0.0722,
                ($r * 0.0193 + $g * 0.1192 + $b * 0.9505) / 1.08883,
            ]
        );
        return [116 * $f[1] - 16, 500 * ($f[0] - $f[1]), 200 * ($f[1] - $f[2])];
    }

    private static function str(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * An empty map as a JSON object, not a list.
     *
     * @param array<string,int> $map
     * @return array<string,int>|\stdClass
     */
    private static function object(array $map): array|\stdClass
    {
        return [] === $map ? new \stdClass() : $map;
    }
}
