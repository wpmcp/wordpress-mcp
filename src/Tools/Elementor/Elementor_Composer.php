<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Builder-dialect composition: turn a validated build-page node tree
 * (see Page_Spec) into an `_elementor_data` element tree. A pure transform -
 * ids come from Element_Id (Elementor's own 7-char hex format), container
 * settings and widget_settings are carried over verbatim as data (Elementor
 * interprets them when rendering; nothing is evaluated here), and the
 * result is written by Build_Page through the same single-operation safety
 * path as the Gutenberg dialect.
 */
final class Elementor_Composer
{
    /**
     * Widget nodes naming an Elementor 4.x atomic type (e-heading, e-button,
     * ...) run their widget_settings through the SAME Atomic_Props mapper the
     * add-atomic-* tools use, so a page composed in one call and a page built
     * widget-by-widget end up with byte-identical typed props (issue #137).
     * Every rename, rewrap and refusal is reported back to Build_Page, which
     * surfaces it in the dry-run report and in the build result. `errors`
     * (a value the installed Elementor rejects, or a schema that could not be
     * read) make Build_Page refuse the real build before anything is written.
     *
     * @param array<array<mixed>> $sections Normalized top-level nodes from Page_Spec.
     * @return array{elements: list<array<mixed>>, count: int, coerced: list<string>, warnings: list<string>, errors: list<string>}
     */
    public static function compose(array $sections): array
    {
        $count    = 0;
        $coerced  = [];
        $warnings = [];
        $errors   = [];
        $elements = [];

        foreach (array_values($sections) as $i => $node) {
            $elements[] = self::element($node, 'content[' . $i . ']', $count, $coerced, $warnings, $errors);
        }

        return ['elements' => $elements, 'count' => $count, 'coerced' => $coerced, 'warnings' => $warnings, 'errors' => $errors];
    }

    /**
     * @param array<mixed> $node
     * @param list<string> $coerced
     * @param list<string> $warnings
     * @param list<string> $errors
     * @return array<mixed>
     */
    private static function element(array $node, string $path, int &$count, array &$coerced, array &$warnings, array &$errors): array
    {
        $count++;
        $node_settings = is_array($node['settings'] ?? null) ? $node['settings'] : [];

        if ('widget' === $node['type']) {
            $widget_type = is_scalar($node_settings['widget'] ?? null) ? (string) $node_settings['widget'] : '';
            $settings    = (array) ($node_settings['widget_settings'] ?? []);

            if (Atomic_Prop_Schema::known($widget_type) || null !== Atomic_Prop_Schema::failure($widget_type)) {
                // build-page composes, it does not gate: an atomic node on a
                // builder that cannot render atomic elements is still written,
                // but the caller is told rather than left to discover a blank
                // section. The atomic write tools refuse outright instead
                // (Atomic_Element::require_supported in the edition); build-page has classic
                // siblings in the same tree that must still land.
                if (! Atomic_Support::is_active()) {
                    $warnings[] = $path . ': "' . $widget_type . '" is an Elementor 4.0+ atomic widget, and this builder cannot render atomic elements. It was written as composed, but will not display until '
                        . (Atomic_Support::is_switched_off()
                            ? 'atomic elements are turned on. ' . Atomic_Support::HOW_TO_ENABLE
                            : 'Elementor 4 is active with atomic elements on.');
                }

                $mapped   = Atomic_Props::map($widget_type, $settings);
                $settings = $mapped['settings'];

                foreach ($mapped['coerced'] as $note) {
                    $coerced[] = $path . ': ' . $note;
                }
                foreach ($mapped['warnings'] as $warning) {
                    $warnings[] = $path . ': ' . $warning;
                }
                foreach ($mapped['errors'] as $error) {
                    $errors[] = $path . ': ' . $error;
                }
            }

            return [
                'id'         => Element_Id::generate(),
                'elType'     => 'widget',
                'widgetType' => $widget_type,
                'settings'   => Classic_Dimensions::normalize($settings),
                'elements'   => [],
            ];
        }

        $children = [];
        foreach (array_values(is_array($node['children'] ?? null) ? $node['children'] : []) as $i => $child) {
            if (! is_array($child)) {
                continue;
            }
            $children[] = self::element($child, $path . '.children[' . $i . ']', $count, $coerced, $warnings, $errors);
        }

        // An Elementor 4 atomic container (wpmcp-pro#819): typed props from
        // the live schema, stored as the v4 editor stores it.
        if (in_array($node['type'], ['e-flexbox', 'e-div-block'], true)) {
            $type = 'e-flexbox' === $node['type'] ? 'e-flexbox' : 'e-div-block';
            if (! Atomic_Support::is_active()) {
                $warnings[] = $path . ': "' . $type . '" is an Elementor 4.0+ atomic container, and this builder cannot render atomic elements. It was written as composed, but will not display until '
                    . (Atomic_Support::is_switched_off()
                        ? 'atomic elements are turned on. ' . Atomic_Support::HOW_TO_ENABLE
                        : 'Elementor 4 is active with atomic elements on.');
            }
            $mapped = Atomic_Props::map($type, $node_settings);
            foreach ($mapped['coerced'] as $note) {
                $coerced[] = $path . ': ' . $note;
            }
            foreach ($mapped['warnings'] as $warning) {
                $warnings[] = $path . ': ' . $warning;
            }
            foreach ($mapped['errors'] as $error) {
                $errors[] = $path . ': ' . $error;
            }
            $container             = Atomic_Props::container($type, $mapped['settings']);
            $container['elements'] = $children;

            return $container;
        }

        return [
            'id'       => Element_Id::generate(),
            'elType'   => $node['type'],
            'settings' => Classic_Dimensions::normalize($node_settings),
            'elements' => $children,
        ];
    }
}
