<?php

namespace WPMCP\Integrations;

use WPMCP\Safety\Snapshot;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * ACF options page values for the acf dispatcher pair (issue #291).
 *
 * Options pages are an ACF Pro feature, so both ops declare a 'requires'
 * check: on free ACF they stay in the catalog flagged dependency_met:false
 * and refuse cleanly instead of reaching an undefined function. Values are
 * read and written with get_fields() / update_field() against the page's
 * own post_id (usually "options"); a read keeps only the fields of the
 * groups located on that page, and a write is snapshotted as an
 * 'acf_options' target covering every option row under the named fields.
 */
class ACF_Options
{
    /** 'requires' check: the options page API is loaded. */
    public static function requirement()
    {
        if (function_exists('acf_get_options_pages') && function_exists('acf_get_options_page')) {
            return true;
        }
        $refusal            = Plugin_Refusal::make('acf_options_unavailable', 'ACF Pro');
        $refusal['message'] = 'Options pages need ACF Pro. ' . $refusal['message'];
        return $refusal;
    }

    /** Every options page, or one page's values when 'page' names its menu slug. */
    public static function get(array $args): array
    {
        if (! isset($args['page'])) {
            $pages = [];
            // @phpstan-ignore function.notFound (ACF Pro is not in the analysis stubs; requirement() checked it.)
            foreach (self::visible((array) acf_get_options_pages()) as $slug => $page) {
                $pages[] = [
                    'page'       => (string) $slug,
                    'page_title' => (string) ($page['page_title'] ?? ''),
                    'post_id'    => (string) ($page['post_id'] ?? 'options'),
                ];
            }
            return [ 'pages' => $pages ];
        }

        $slug = is_scalar($args['page']) ? (string) $args['page'] : '';
        // @phpstan-ignore function.notFound (ACF Pro is not in the analysis stubs; requirement() checked it.)
        return self::read_page($slug, acf_get_options_page($slug));
    }

    /**
     * One page's values, given the page as acf_get_options_page() returns
     * it. Split out of get() so the read runs without ACF Pro in tests.
     *
     * @return array{page: string, post_id: string, fields: array<array-key, mixed>}
     */
    public static function read_page(string $slug, mixed $page): array
    {
        // A named page needs its own capability (wpmcp-pro#344).
        $refusal = self::refusal_for($page, $slug);
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- refusals are JSON tool errors surfaced by Integration_Dispatcher, never rendered as HTML; esc_html() would turn the quoted slug into &quot; entities.
            throw new Operation_Refused($refusal['code'], $refusal['message'], $refusal['data'] ?? []);
        }
        $stored  = is_array($page) ? ($page['post_id'] ?? '') : '';
        $post_id = is_scalar($stored) && '' !== (string) $stored ? (string) $stored : 'options';
        $fields  = get_fields($post_id);
        return [
            'page'    => $slug,
            'post_id' => $post_id,
            'fields'  => is_array($fields) ? array_intersect_key($fields, self::page_field_names($slug)) : [],
        ];
    }

    /**
     * The names of the fields in the field groups located on one options
     * page, matched the way ACF Pro picks the groups it shows there.
     * Pages often share a post_id (ACF Pro's default is "options" for every
     * page), so get_fields() on it also returns other pages' values; a read
     * keeps only these, and a page the caller may open never hands out a
     * field of a page they may not (wpmcp-pro#751).
     *
     * @return array<string, true>
     */
    private static function page_field_names(string $slug): array
    {
        $names = [];
        // @phpstan-ignore function.notFound (ACF is not in the analysis stubs; requirement() checked it.)
        foreach ((array) acf_get_field_groups([ 'options_page' => $slug ]) as $group) {
            // @phpstan-ignore function.notFound (ACF is not in the analysis stubs; requirement() checked it.)
            foreach ((array) acf_get_fields($group) as $field) {
                $name = is_array($field) && is_string($field['name'] ?? null) ? $field['name'] : '';
                if ('' !== $name) {
                    $names[ $name ] = true;
                }
            }
        }
        return $names;
    }

    /**
     * Refuse an unknown page, or one the caller may not open, before any
     * read or snapshot (wpmcp-pro#344).
     *
     * @param array<array-key, mixed> $args
     * @return array{code: string, message: string, data?: array<string, mixed>}|null
     */
    public static function validate(array $args): ?array
    {
        $slug = isset($args['page']) && is_scalar($args['page']) ? (string) $args['page'] : '';
        // @phpstan-ignore function.notFound (ACF Pro is not in the analysis stubs; requirement() checked it.)
        return self::refusal_for(acf_get_options_page($slug), $slug)
            ?? ACF_Schema::write_refusal((array) $args['fields'], self::post_id($slug), [ 'options_page' => $slug ]);
    }

    /**
     * The refusal for an options page as acf_get_options_page() returns it:
     * not_found when there is no such page, capability_missing when the
     * caller lacks the page's own capability (what ACF asks before it shows
     * the page; edit_posts when the page names none), else null.
     *
     * @return array{code: string, message: string, data?: array<string, mixed>}|null
     */
    public static function refusal_for(mixed $page, string $slug): ?array
    {
        if (! is_array($page)) {
            return [
                'code'    => 'not_found',
                'message' => sprintf('No ACF options page has the menu slug "%s".', $slug),
            ];
        }
        $capability = self::page_capability($page);
        if (current_user_can($capability)) {
            return null;
        }
        return [
            'code'    => 'capability_missing',
            'message' => sprintf('The ACF options page "%s" needs the %s capability, which your account does not have.', $slug, $capability),
            'data'    => [ 'status' => 403, 'capability' => $capability, 'page' => $slug ],
        ];
    }

    /**
     * The options pages the caller may open, keyed as given.
     *
     * @param array<array-key, mixed> $pages
     * @return array<array-key, array<array-key, mixed>>
     */
    public static function visible(array $pages): array
    {
        $out = [];
        foreach ($pages as $slug => $page) {
            if (is_array($page) && current_user_can(self::page_capability($page))) {
                $out[ $slug ] = $page;
            }
        }
        return $out;
    }

    /** @param array<array-key, mixed> $page */
    private static function page_capability(array $page): string
    {
        $capability = isset($page['capability']) && is_string($page['capability']) ? $page['capability'] : '';
        return '' === $capability ? 'edit_posts' : $capability;
    }

    /** The 'acf_options' snapshot target: the page's post_id and the field names the write touches. */
    public static function target(array $args): array
    {
        $post_id = self::post_id((string) $args['page']);
        $names   = [];
        foreach (array_keys((array) $args['fields']) as $selector) {
            $field   = ACF_Schema::resolve_field((string) $selector, $post_id, [ 'options_page' => (string) $args['page'] ]);
            $names[] = is_array($field) && '' !== (string) ($field['name'] ?? '') ? (string) $field['name'] : (string) $selector;
        }
        return [
            'object_type' => 'acf_options',
            'object_id'   => Snapshot::acf_options_id($post_id, $names),
        ];
    }

    /** Write the values with update_field() and return the page's values after the write. */
    public static function update(array $args): array
    {
        $post_id = self::post_id((string) $args['page']);
        foreach ((array) $args['fields'] as $selector => $value) {
            update_field((string) $selector, $value, $post_id);
        }
        return self::get([ 'page' => $args['page'] ]) + ACF_Schema::write_warnings((array) $args['fields'], $post_id, [ 'options_page' => (string) $args['page'] ]);
    }

    /** The ACF post_id an options page stores its values under. */
    private static function post_id(string $page): string
    {
        $found = acf_get_options_page($page);
        return is_array($found) && '' !== (string) ($found['post_id'] ?? '') ? (string) $found['post_id'] : 'options';
    }
}
