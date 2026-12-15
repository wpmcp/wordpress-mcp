<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * List the active kit's Elementor 4 global variables (design tokens) in
 * editor order, soft-deleted ones excluded. The state_hash is the optimistic
 * lock every variable write requires as expected_hash. Read-only.
 */
final class List_Global_Variables
{
    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|\WP_Error
     */
    public function handle(array $args): array|\WP_Error
    {
        if (! Global_Variables_Store::is_supported()) {
            return new \WP_Error('unsupported', Atomic_Support::unavailable_reason('Global variables'));
        }

        $state = Global_Variables_Store::read();
        if (is_wp_error($state)) {
            return $state;
        }

        $variables = [];
        foreach ($state['variables'] as $variable) {
            $variables[] = self::shape($variable);
        }

        return [
            'kit_id'          => $state['kit_id'],
            'variables'       => $variables,
            'sizes_supported' => Global_Variables_Store::sizes_supported(),
            'state_hash'      => Global_Variables_Store::state_hash($state),
        ];
    }

    /**
     * Public shape of one stored variable.
     *
     * @param array<mixed> $variable
     * @return array<string, mixed>
     */
    public static function shape(array $variable): array
    {
        $elementor_type = \WPMCP\Integrations\Typed::str($variable['type'] ?? '');
        $friendly       = Global_Variable_Schema::type($elementor_type);

        return [
            'id'             => \WPMCP\Integrations\Typed::str($variable['id'] ?? ''),
            'label'          => \WPMCP\Integrations\Typed::str($variable['label'] ?? ''),
            'type'           => is_wp_error($friendly) ? $elementor_type : $friendly,
            'elementor_type' => $elementor_type,
            'value'          => $variable['value'] ?? '',
            'order'          => isset($variable['order']) ? \WPMCP\Integrations\Typed::int($variable['order']) : null,
        ];
    }
}
