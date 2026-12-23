<?php

declare(strict_types=1);

namespace WPMCP\Tools\Elementor;

use WPMCP\MCP\Ability;
use WPMCP\MCP\Registrar;
use WPMCP\Tools\Compose\Page_Composers;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The free Elementor reads (wpmcp-pro#30): the
 * builder version, theme-builder templates and which one wins, dynamic tags,
 * and the v4 global classes and variables. Every site can inspect its
 * Elementor setup; every Elementor write stays in the edition slot. Registered from Plugin::register_elementor_abilities(), so the group
 * switch still applies. It also adds the elementor dialect to build-page,
 * whose dry run previews a builder page on every site.
 */
final class Elementor_Read_Abilities
{
    public static function register(Registrar $registrar): void
    {
        add_filter(Page_Composers::FILTER, [ Elementor_Page_Composer::class, 'add' ]);

        $detect_elementor_version = new Detect_Elementor_Version();

        $registrar->register(new Ability(
            'wpmcp/detect-elementor-version',
            'free',
            'Report Elementor and Elementor Pro versions, supports_atomic (atomic elements experiment active) and atomic_tools_registered: the four atomic write tools exist only then, so check first',
            [
                'type'       => 'object',
                'properties' => [],
            ],
            [$detect_elementor_version, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $list_theme_templates = new List_Theme_Templates();

        $registrar->register(new Ability(
            'wpmcp/list-theme-templates',
            'free',
            'List Elementor library templates with display conditions: theme types (header, footer, ...) by default, one template_type, or types (section, popup, ...); conditions=true lists the valid ones',
            [
                'type'       => 'object',
                'properties' => [
                    'template_type' => [ 'type' => 'string' ],
                    'types'         => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                    'conditions'    => [ 'type' => 'boolean' ],
                ],
            ],
            [$list_theme_templates, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $get_theme_template = new Get_Theme_Template();

        $registrar->register(new Ability(
            'wpmcp/get-theme-template',
            'free',
            'Read one Elementor library template: its type, display conditions and element count',
            [
                'type'       => 'object',
                'properties' => [
                    'post_id' => [ 'type' => 'integer' ],
                ],
                'required'   => [ 'post_id' ],
            ],
            [$get_theme_template, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $resolve_theme_template = new Resolve_Theme_Template();

        $registrar->register(new Ability(
            'wpmcp/resolve-theme-template',
            'free',
            'Which Elementor theme-builder template wins for a location (header, footer, single, archive, ...): each candidate with conditions, specificity and matching excludes, plus the winner. post_type/post_id resolve a real target, else only specificity counts',
            [
                'type'       => 'object',
                'properties' => [
                    'location'  => [ 'type' => 'string' ],
                    'post_type' => [ 'type' => 'string', 'description' => 'Target post type' ],
                    'post_id'   => [ 'type' => 'integer', 'description' => 'Target post' ],
                ],
                'required'   => [ 'location' ],
            ],
            [$resolve_theme_template, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $list_dynamic_tags = new List_Dynamic_Tags();

        $registrar->register(new Ability(
            'wpmcp/list-dynamic-tags',
            'free',
            'List registered Elementor dynamic tags, optionally by group (most come from Elementor Pro). fields=true: ACF fields usable as sources, with their tag',
            [
                'type'       => 'object',
                'properties' => [
                    'group'  => [ 'type' => 'string' ],
                    'fields' => [ 'type' => 'boolean' ],
                ],
            ],
            [$list_dynamic_tags, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $list_global_classes = new List_Global_Classes();

        $registrar->register(new Ability(
            'wpmcp/list-global-classes',
            'free',
            'List Elementor v4 global CSS classes of the active kit in stored order (empty if unused), with the state_hash class writes need as expected_hash. usage=true: posts using each',
            [
                'type'       => 'object',
                'properties' => [
                    'usage' => [ 'type' => 'boolean' ],
                ],
            ],
            [$list_global_classes, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));

        $list_global_variables = new List_Global_Variables();

        $registrar->register(new Ability(
            'wpmcp/list-global-variables',
            'free',
            'List Elementor v4 global variables (color, font, size tokens) with the state_hash writes need as expected_hash. usage=true: posts using each',
            [
                'type'       => 'object',
                'properties' => [
                    'usage' => [ 'type' => 'boolean' ],
                ],
            ],
            [$list_global_variables, 'handle'],
            'edit_posts',
            'elementor',
            'read'
        ));
    }
}
