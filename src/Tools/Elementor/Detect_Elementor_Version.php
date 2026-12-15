<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Report the Elementor (and Elementor Pro) version and whether atomic elements
 * (Elementor 4.0+) are supported, so an agent can choose between the classic
 * widget/container tools and the atomic tools (add-flexbox, add-atomic-widget),
 * plus whether those atomic write tools are actually registered on this site.
 * Read-only.
 */
final class Detect_Elementor_Version
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function handle(array $args): array
    {
        $core = defined('ELEMENTOR_VERSION') ? ELEMENTOR_VERSION : 'unknown';
        $pro  = defined('ELEMENTOR_PRO_VERSION') ? ELEMENTOR_PRO_VERSION : null;

        $atomic = Atomic_Support::is_active();

        return [
            'elementor_version'     => $core,
            'elementor_pro_version' => $pro,
            'supports_atomic'       => $atomic,
            // What registration actually decided, read back off the Registrar
            // during the registration pass, so this field cannot claim a tool
            // is on the list when registration or governance dropped it
            // (issue #62); false when nothing registered them.
            'atomic_tools_registered' => Atomic_Support::tools_registered() ?? false,
            'recommended_mode'      => $atomic ? 'atomic' : 'legacy',
            // Read live from Elementor's registries (wpmcp-pro#809), so a
            // type a newer release adds is reported without a code change.
            'atomic_types'          => $atomic ? self::atomic_types() : ['widgets' => [], 'elements' => []],
        ];
    }

    /**
     * The atomic (v4) widget and element types this Elementor registers: an
     * e-* type that declares a props schema. Elements are the non-widget
     * types (e-flexbox, e-div-block, e-grid, ...); widgets are written with
     * add-atomic-widget, elements with add-atomic-widget too, or the
     * container tools.
     *
     * @return array{widgets: array<int, string>, elements: array<int, string>}
     */
    private static function atomic_types(): array
    {
        $out = ['widgets' => [], 'elements' => []];
        if (! class_exists('\\Elementor\\Plugin') || ! is_callable(['\\Elementor\\Plugin', 'instance'])) {
            return $out;
        }

        try {
            $plugin   = call_user_func(['\\Elementor\\Plugin', 'instance']);
            $managers = is_object($plugin) ? get_object_vars($plugin) : [];
            foreach (['widgets' => ['widgets_manager', 'get_widget_types'], 'elements' => ['elements_manager', 'get_element_types']] as $key => [$manager, $getter]) {
                $registry = $managers[ $manager ] ?? null;
                $types    = is_object($registry) && is_callable([$registry, $getter]) ? call_user_func([$registry, $getter]) : [];
                foreach (is_array($types) ? $types : [] as $name => $type) {
                    $name = (string) $name;
                    if (0 === strpos($name, 'e-') && is_object($type) && method_exists($type, 'get_props_schema')) {
                        $out[ $key ][] = $name;
                    }
                }
                sort($out[ $key ]);
            }
        } catch (\Throwable $e) {
            return ['widgets' => [], 'elements' => []];
        }

        return $out;
    }
}
