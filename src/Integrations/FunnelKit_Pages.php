<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * FunnelKit step page reads (issues #1482, #1483, the rest of #1021): two
 * paid-tier reads on the theme dispatcher pair, through the routes Funnel
 * Builder's own step screens call, so FunnelKit's permission check and its
 * own view of the step answer:
 *  - get-funnelkit-checkout-fields: a checkout step's form, from
 *    funnelkit-app/funnel-checkout/<step_id>/form_fields: each form step's
 *    sections with their fields (key, label, type, required, enabled). The
 *    route also carries defaults, placeholders and option lists; none of
 *    those leave this read.
 *  - get-funnelkit-funnel-page: one step page (landing, optin, optin
 *    confirmation, checkout, thank you or post-purchase offer), from
 *    funnelkit-app/funnel-<type>/<step_id>/design: title, status, the page
 *    builder and template in use, the editor and view links, and the tool
 *    to read the page with next.
 *
 * Both routes ship in the free Funnel Builder (3.20 checked). The design
 * route names the template from Funnel Builder's remote template catalogue
 * (WooFunnels_Dashboard::get_all_templates()), as its own step screen does.
 * A post-purchase offer step has no page of its own (its pages are its
 * offers), and an offer page needs FunnelKit's post-purchase offers add-on,
 * which FunnelKit says itself when it is missing.
 */
final class FunnelKit_Pages
{
    /** Step page post type => [step type, the funnel-<type> route slug]. */
    private const PAGE_TYPES = [
        'wffn_landing'   => [ 'landing', 'landing' ],
        'wffn_optin'     => [ 'optin', 'optin' ],
        'wffn_oty'       => [ 'optin_ty', 'optin-confirmation' ],
        'wfacp_checkout' => [ 'wc_checkout', 'checkout' ],
        'wffn_ty'        => [ 'wc_thankyou', 'thankyou' ],
        'wfocu_offer'    => [ 'offer', 'offer' ],
    ];

    /** Every step post type FunnelKit uses => its step type. */
    private const STEP_TYPES = [
        'wffn_landing'   => 'landing',
        'wffn_optin'     => 'optin',
        'wffn_oty'       => 'optin_ty',
        'wfacp_checkout' => 'wc_checkout',
        'wfocu_funnel'   => 'wc_upsells',
        'wffn_ty'        => 'wc_thankyou',
        'wfocu_offer'    => 'offer',
    ];

    /** @return array<string,array<string,mixed>> */
    public static function operations(callable $requires): array
    {
        $base = [
            'mode'         => 'read',
            'tier'         => 'pro',
            'capability'   => 'manage_woocommerce',
            'requires'     => $requires,
            // A step page is a post: the caller must be able to read it (wpmcp-pro#1007).
            'objects'      => [ 'step_id' => [ 'type' => 'post', 'own_type' => true ] ],
            'input_schema' => [
                'type'       => 'object',
                'properties' => [ 'step_id' => [ 'type' => 'integer', 'minimum' => 1 ] ],
                'required'   => [ 'step_id' ],
            ],
        ];

        return [
            'get-funnelkit-checkout-fields' => $base + [
                'description' => 'A FunnelKit checkout step\'s form: each form step\'s sections and fields (key, label, type, required, enabled). No field values',
                'validate'    => static fn (array $args): ?array => self::step_refusal(self::step_id($args), [ 'wfacp_checkout' ]),
                'handler'     => static fn (array $args): array => self::checkout_fields(self::step_id($args)),
            ],
            'get-funnelkit-funnel-page'     => $base + [
                'description' => 'One FunnelKit step page (landing, optin, checkout, thank you or upsell offer): title, status, page builder, template, editor and view links, and the tool to read the page next',
                'validate'    => static fn (array $args): ?array => self::step_refusal(self::step_id($args), array_keys(self::PAGE_TYPES)),
                'handler'     => static fn (array $args): array => self::page(self::step_id($args)),
            ],
        ];
    }

    /**
     * A step that is not there, or is a step of another type than $post_types,
     * named by its real type.
     *
     * @param string[] $post_types
     * @return array{code:string,message:string,data:array<string,mixed>}|null
     */
    public static function step_refusal(int $step_id, array $post_types): ?array
    {
        $post = get_post($step_id);
        $type = $post instanceof \WP_Post ? (self::STEP_TYPES[ $post->post_type ] ?? null) : null;
        if (! $post instanceof \WP_Post || null === $type) {
            return [ 'code' => 'step_not_found', 'message' => 'No FunnelKit step has that id.', 'data' => [ 'step_id' => $step_id ] ];
        }
        if (in_array($post->post_type, $post_types, true)) {
            return null;
        }
        $wanted = [ 'wfacp_checkout' ] === $post_types ? 'a checkout step' : 'a step page';
        $hint   = 'wc_upsells' === $type ? ' An upsell step\'s pages are its offers: pass an offer id from get-funnelkit-funnel.' : '';

        return [
            'code'    => 'wrong_step_type',
            'message' => sprintf('Step %d has step type "%s", not %s.%s', $step_id, $type, $wanted, $hint),
            'data'    => [ 'step_id' => $step_id, 'step_type' => $type ],
        ];
    }

    /** @return array<string,mixed> */
    private static function checkout_fields(int $step_id): array
    {
        $data   = self::arr(FunnelKit_Writes::rest('GET', sprintf('/funnelkit-app/funnel-checkout/%d/form_fields', $step_id))['data'] ?? null);
        $fields = self::arr($data['fields'] ?? null);
        $active = array_map([ self::class, 'text' ], self::arr($fields['active_fields'] ?? null));

        $steps = [];
        foreach (self::arr($fields['fieldsets'] ?? null) as $form_step => $sections) {
            $out = [];
            foreach (self::arr($sections) as $section) {
                $section = self::arr($section);
                $rows    = [];
                foreach (self::arr($section['fields'] ?? null) as $field) {
                    $field = self::arr($field);
                    $id    = self::text($field['id'] ?? null);
                    if ('' === $id) {
                        continue;
                    }
                    $label  = self::text($field['label'] ?? null);
                    $rows[] = [
                        'key'      => sanitize_key($id),
                        'label'    => sanitize_text_field('' !== $label ? $label : self::text($field['data_label'] ?? null)),
                        'type'     => sanitize_key(self::text($field['type'] ?? null)),
                        'required' => in_array($field['required'] ?? false, [ true, 1, '1', 'true', 'yes' ], true),
                        'enabled'  => [] === $active || in_array($id, $active, true),
                    ];
                }
                $out[] = [ 'name' => sanitize_text_field(self::text($section['name'] ?? null)), 'fields' => $rows ];
            }
            $steps[] = [ 'form_step' => sanitize_key((string) $form_step), 'sections' => $out ];
        }

        $funnel_id = self::funnel_id($step_id);
        return [
            'step_id'    => $step_id,
            'funnel_id'  => $funnel_id > 0 ? $funnel_id : null,
            'form_steps' => $steps,
        ];
    }

    /** @return array<string,mixed> */
    private static function page(int $step_id): array
    {
        $post = get_post($step_id);
        if (! $post instanceof \WP_Post || ! isset(self::PAGE_TYPES[ $post->post_type ])) {
            FunnelKit_Writes::refuse('step_not_found', 'No FunnelKit step has that id.', [ 'step_id' => $step_id ]);
            return [];
        }
        [$type, $slug] = self::PAGE_TYPES[ $post->post_type ];
        $response      = FunnelKit_Writes::rest('GET', sprintf('/funnelkit-app/funnel-%s/%d/design', $slug, $step_id));
        $step          = self::arr(self::arr($response['data'] ?? null)['step'] ?? null);
        if ([] === $step) {
            FunnelKit_Writes::refuse('funnelkit_page_unavailable', FunnelKit_Writes::message($response, 'FunnelKit has no page details for this step.'), [ 'step_id' => $step_id, 'step_type' => $type ]);
        }
        $design    = self::arr($step['design'] ?? null);
        $template  = self::arr($step['template'] ?? null);
        $builder   = sanitize_key(self::text($design['selected_type'] ?? null));
        $edit      = self::text($step['edit_link'] ?? null);
        $edit      = '' !== $edit ? $edit : self::text($step['post_edit_link'] ?? null);
        $view      = self::text($step['view_link'] ?? null);
        $title     = self::text($step['post_title'] ?? null);
        $chosen    = self::text($design['selected'] ?? null);
        $funnel_id = self::funnel_id($step_id);

        return [
            'step_id'       => $step_id,
            'step_type'     => $type,
            'post_type'     => $post->post_type,
            'funnel_id'     => $funnel_id > 0 ? $funnel_id : null,
            'title'         => sanitize_text_field('' !== $title ? $title : $post->post_title),
            'status'        => get_post_status($post),
            'builder'       => '' !== $builder ? $builder : null,
            'builder_name'  => isset($design['builder_name']) ? sanitize_text_field(self::text($design['builder_name'])) : null,
            'template'      => '' !== $chosen ? sanitize_text_field($chosen) : null,
            'template_name' => isset($template['name']) ? sanitize_text_field(self::text($template['name'])) : null,
            'edit_url'      => '' !== $edit ? esc_url_raw($edit) : null,
            'view_url'      => '' !== $view ? esc_url_raw($view) : null,
            'next_tool'     => [ 'tool' => self::next_tool($builder), 'post_id' => $step_id ],
        ];
    }

    /** The tool that reads a page built with $builder. */
    private static function next_tool(string $builder): string
    {
        switch ($builder) {
            case 'elementor':
                return 'wpmcp/get-elementor-data';
            case 'gutenberg':
                return 'wpmcp/parse-blocks';
            default:
                return 'wpmcp/get-page-snapshot';
        }
    }

    /** The funnel a step is in; an offer is in its upsell step's funnel. */
    private static function funnel_id(int $step_id): int
    {
        if ('wfocu_offer' === get_post_type($step_id)) {
            $step_id = absint(self::text(get_post_meta($step_id, '_funnel_id', true)));
        }
        return $step_id > 0 ? absint(self::text(get_post_meta($step_id, '_bwf_in_funnel', true))) : 0;
    }

    /** @param array<array-key,mixed> $args */
    private static function step_id(array $args): int
    {
        return absint(self::text($args['step_id'] ?? null));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<array-key,mixed> */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
