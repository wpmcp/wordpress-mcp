<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The summary get-widget-schema gives from a normalized widget schema
 * (wpmcp-pro#22), kept small for an agent's context: the Content and Style tab controls by tab, one row each (type,
 *   label, option keys when there are six or fewer or else their count,
 *   responsive, a repeater's field ids), every group control instance
 *   (typography, border, background, ...) folded into one row named after
 *   it, the fields of each group type given once in group_fields, and the
 *   Advanced tab (which every widget shares) as a control count and its
 *   section ids.
 */
final class Widget_Schema_View
{
    /** Option keys listed in a summary row up to this many; above it, their count. */
    private const INLINE_OPTIONS = 6;

    /** The tabs a summary lists control by control. */
    private const LISTED_TABS = [ 'content', 'style' ];

    private const SUMMARY_NOTE = 'Setting keys are the control ids. A group row stands for its fields: key = group name + "_" + field (group_fields). Responsive controls also take key + "_" + device for each breakpoint.';

    /**
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function summary(array $schema): array
    {
        $tabs         = [];
        $group_fields = [];
        $instances    = [];
        $advanced     = [ 'count' => 0, 'sections' => [] ];

        foreach (self::controls($schema) as $name => $row) {
            $tab = is_string($row['tab'] ?? null) ? $row['tab'] : 'content';
            if (! in_array($tab, self::LISTED_TABS, true)) {
                $advanced['count']++;
                $section = is_string($row['section'] ?? null) ? $row['section'] : '';
                if ('' !== $section && ! in_array($section, $advanced['sections'], true)) {
                    $advanced['sections'][] = $section;
                }
                continue;
            }

            if (is_string($row['group'] ?? null) && is_string($row['group_name'] ?? null) && is_string($row['group_field'] ?? null)) {
                $group    = $row['group'];
                $instance = $row['group_name'];
                $field    = [ 'type' => $row['type'] ?? 'text' ];
                if (isset($row['responsive'])) {
                    $field['responsive'] = $row['responsive'];
                }
                $group_fields[ $group ][ $row['group_field'] ] = $field;
                if (! isset($tabs[ $tab ][ $instance ])) {
                    $tabs[ $tab ][ $instance ] = [ 'group' => $group ];
                }
                if (! isset($tabs[ $tab ][ $instance ]['label']) && is_string($row['label'] ?? null) && 'popover_toggle' === ( $row['type'] ?? '' )) {
                    $tabs[ $tab ][ $instance ]['label'] = $row['label'];
                }
                $instances[ $tab ][ $instance ][] = $row['group_field'];
                continue;
            }

            $tabs[ $tab ][ $name ] = self::summary_row($row);
        }

        foreach ($instances as $tab => $by_instance) {
            foreach ($by_instance as $instance => $fields) {
                $group   = $tabs[ $tab ][ $instance ]['group'] ?? '';
                $group   = is_string($group) ? $group : '';
                $omitted = array_values(array_diff(array_map('strval', array_keys($group_fields[ $group ] ?? [])), $fields));
                if ([] !== $omitted) {
                    $tabs[ $tab ][ $instance ]['omitted'] = $omitted;
                }
            }
        }

        $out = [ 'controls' => $tabs ];
        if ([] !== $group_fields) {
            $out['group_fields'] = $group_fields;
        }
        if ($advanced['count'] > 0) {
            $out['advanced'] = $advanced;
        }
        $out['note'] = self::SUMMARY_NOTE;

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function summary_row(array $row): array
    {
        $out = [ 'type' => $row['type'] ?? 'text' ];
        if (is_string($row['label'] ?? null)) {
            $out['label'] = $row['label'];
        }
        if (is_array($row['options'] ?? null) && [] !== $row['options']) {
            $keys           = array_map('strval', array_keys($row['options']));
            $out['options'] = count($keys) <= self::INLINE_OPTIONS ? $keys : count($keys);
        }
        if (isset($row['responsive'])) {
            $out['responsive'] = $row['responsive'];
        }
        if (is_array($row['fields'] ?? null)) {
            $out['fields'] = array_map('strval', array_keys($row['fields']));
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $schema
     * @return array<string, array<string, mixed>>
     */
    private static function controls(array $schema): array
    {
        $controls = is_array($schema['controls'] ?? null) ? $schema['controls'] : [];
        $out      = [];
        foreach ($controls as $name => $row) {
            if (! is_array($row)) {
                continue;
            }
            $keyed = [];
            foreach ($row as $key => $value) {
                $keyed[ (string) $key ] = $value;
            }
            $out[ (string) $name ] = $keyed;
        }

        return $out;
    }
}
