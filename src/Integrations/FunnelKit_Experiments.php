<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * FunnelKit A/B experiment reads (issue #1479, part of #500): two paid-tier
 * reads on the theme dispatcher pair, through the routes Funnel Builder
 * Pro's own A/B screens call (its woofunnels-ab-tests module), so FunnelKit's
 * permission check and its own view of each experiment answer:
 *  - list-funnelkit-experiments: experiments newest first, optionally of one
 *    funnel or one status, each with its control step, start date and
 *    variants;
 *  - get-funnelkit-experiment: one experiment with its variants (traffic,
 *    control, winner, active) and their view links.
 *
 * Shape, as Funnel Builder Pro's BWFABT_REST_Experiment answers it
 * (namespace funnelkit-app):
 *  - GET experiment: { found_posts, items: [ { id, title, desc, status,
 *    type, date_added, date_started, date_completed } ] }, status already
 *    mapped to its label (Draft, Started, Paused, Completed). The route
 *    takes status (the number 1 to 4) and control (a step id). It also
 *    takes data=true, and with it DELETES every listed experiment that has
 *    no variants, so these reads never send data or default: each
 *    experiment's variants are read through GET experiment/<id> instead.
 *  - GET experiment/<id>: the stored experiment (id, title, desc, status
 *    label, type, date_added, date_started, date_completed, control, goal)
 *    with variants as a list, control first: { id, title, desc, traffic,
 *    control, winner, active, view_link, edit }. An id with no stored
 *    experiment still answers, with an empty type; that reads as not found.
 *
 * The funnel of an experiment is its control step's _bwf_in_funnel, or for
 * an upsell offer the funnel of the upsell step it sits in, as FunnelKit's
 * own list route finds it. Without the A/B module (BWFABT_Core, filterable
 * through wpmcp_funnelkit_experiments_active) both reads answer
 * funnelkit_pro_inactive.
 */
final class FunnelKit_Experiments
{
    public const DEFAULT_PER_PAGE = 20;
    public const MAX_PER_PAGE     = 50;

    /** Most experiments a funnel_id filter reads one by one. */
    public const MAX_SCAN = 200;

    /** Status name => FunnelKit's status number. */
    private const STATUSES = [
        'draft'     => 1,
        'started'   => 2,
        'paused'    => 3,
        'completed' => 4,
    ];

    /** Whether Funnel Builder Pro's A/B module is loaded, filterable through wpmcp_funnelkit_experiments_active. */
    public static function is_active(): bool
    {
        return (bool) apply_filters('wpmcp_funnelkit_experiments_active', class_exists('BWFABT_Core'));
    }

    /** @return array<string,array<string,mixed>> */
    public static function operations(callable $requires): array
    {
        $gate = static function () use ($requires) {
            $out = $requires();
            return true === $out ? Ops_Status_Packs::presence(self::is_active(), 'funnelkit_pro_inactive', 'FunnelKit Funnel Builder Pro') : $out;
        };
        $id   = [ 'type' => 'integer', 'minimum' => 1 ];
        $base = [ 'mode' => 'read', 'tier' => 'pro', 'capability' => 'manage_woocommerce', 'requires' => $gate ];

        return [
            'list-funnelkit-experiments' => $base + [
                'description'  => 'List FunnelKit A/B experiments newest first: title, status, type, start date, control step, funnel and variants with traffic. funnel_id and status filter; page and per_page (max 50) page it',
                'input_schema' => [
                    'type'       => 'object',
                    'properties' => [
                        'funnel_id' => $id,
                        'status'    => [ 'type' => 'string', 'enum' => array_keys(self::STATUSES) ],
                        'page'      => $id,
                        'per_page'  => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE ],
                    ],
                ],
                'handler'      => static fn (array $args): array => self::list_experiments($args),
            ],
            'get-funnelkit-experiment'   => $base + [
                'description'  => 'One FunnelKit A/B experiment: title, status, dates, control step, funnel and each variant\'s title, traffic, control, winner, active and view link',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'experiment_id' => $id ], 'required' => [ 'experiment_id' ] ],
                'handler'      => static fn (array $args): array => self::get_experiment(absint(self::text($args['experiment_id'] ?? null))),
            ],
        ];
    }

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>
     */
    private static function list_experiments(array $args): array
    {
        $page      = max(1, absint(self::text($args['page'] ?? null)));
        $per_page  = min(self::MAX_PER_PAGE, max(1, absint(self::text($args['per_page'] ?? null)) ?: self::DEFAULT_PER_PAGE));
        $funnel_id = absint(self::text($args['funnel_id'] ?? null));
        $status    = self::text($args['status'] ?? null);

        // Never data or default: with data=true FunnelKit deletes experiments that have no variants.
        $params = isset(self::STATUSES[ $status ]) ? [ 'status' => (string) self::STATUSES[ $status ] ] : [];
        $data   = FunnelKit_Writes::rest('GET', '/funnelkit-app/experiment', $params);
        $ids    = [];
        foreach (self::arr($data['items'] ?? null) as $item) {
            $item_id = absint(self::text(self::arr($item)['id'] ?? null));
            if ($item_id > 0) {
                $ids[] = $item_id;
            }
        }
        rsort($ids);

        $out = [ 'experiments' => [], 'total' => 0, 'page' => $page, 'per_page' => $per_page ];
        if ($funnel_id > 0) {
            $out['funnel_id'] = $funnel_id;
            $scanned          = array_slice($ids, 0, self::MAX_SCAN);
            if (count($ids) > self::MAX_SCAN) {
                $out['scanned']   = self::MAX_SCAN;
                $out['truncated'] = true;
            }
            $matching = [];
            foreach ($scanned as $experiment_id) {
                $experiment = self::read($experiment_id);
                if (null !== $experiment && $funnel_id === $experiment['funnel_id']) {
                    $matching[] = $experiment;
                }
            }
            $out['total']       = count($matching);
            $out['experiments'] = array_slice($matching, ($page - 1) * $per_page, $per_page);
            return $out;
        }

        $out['total'] = count($ids);
        foreach (array_slice($ids, ($page - 1) * $per_page, $per_page) as $experiment_id) {
            $experiment = self::read($experiment_id);
            if (null !== $experiment) {
                $out['experiments'][] = $experiment;
            }
        }
        return $out;
    }

    /** @return array<string,mixed> */
    private static function get_experiment(int $experiment_id): array
    {
        $experiment = self::read($experiment_id, true);
        if (null === $experiment) {
            FunnelKit_Writes::refuse('experiment_not_found', 'No FunnelKit A/B experiment has that id.', [ 'experiment_id' => $experiment_id ]);
            return [];
        }
        return $experiment;
    }

    /**
     * One experiment from FunnelKit's single route, built from chosen fields,
     * or null when FunnelKit has none with that id.
     *
     * @return array<string,mixed>|null
     */
    private static function read(int $experiment_id, bool $detail = false): ?array
    {
        if ($experiment_id < 1) {
            return null;
        }
        $data = FunnelKit_Writes::rest('GET', sprintf('/funnelkit-app/experiment/%d', $experiment_id));
        $type = sanitize_key(self::text($data['type'] ?? null));
        if ('' === $type) {
            return null;
        }

        $variants = [];
        foreach (self::arr($data['variants'] ?? null) as $variant) {
            $variant = self::arr($variant);
            $row     = [
                'id'      => absint(self::text($variant['id'] ?? null)),
                'title'   => sanitize_text_field(self::text($variant['title'] ?? null)),
                'traffic' => is_numeric($variant['traffic'] ?? null) ? (float) $variant['traffic'] : null,
                'control' => self::flag($variant['control'] ?? null),
                'winner'  => self::flag($variant['winner'] ?? null),
                'active'  => self::flag($variant['active'] ?? null),
            ];
            if ($detail) {
                $view            = self::text($variant['view_link'] ?? null);
                $row['view_url'] = '' !== $view ? esc_url_raw($view) : null;
            }
            $variants[] = $row;
        }

        $control = absint(self::text($data['control'] ?? null));
        $funnel  = $control > 0 ? self::funnel_id($control) : 0;
        $out     = [
            'id'              => $experiment_id,
            'title'           => sanitize_text_field(self::text($data['title'] ?? null)),
            'status'          => sanitize_key(self::text($data['status'] ?? null)),
            'type'            => $type,
            'date_added'      => self::date($data['date_added'] ?? null),
            'date_started'    => self::date($data['date_started'] ?? null),
            'date_completed'  => self::date($data['date_completed'] ?? null),
            'control_step_id' => $control > 0 ? $control : null,
            'funnel_id'       => $funnel > 0 ? $funnel : null,
            'variant_count'   => count($variants),
            'variants'        => $variants,
        ];
        if ($detail) {
            $out['description'] = sanitize_text_field(self::text($data['desc'] ?? null));
        }
        return $out;
    }

    /** The funnel a step is in; an upsell offer is in its upsell step's funnel. */
    private static function funnel_id(int $step_id): int
    {
        $funnel = absint(self::text(get_post_meta($step_id, '_bwf_in_funnel', true)));
        if ($funnel > 0) {
            return $funnel;
        }
        $upsell = absint(self::text(get_post_meta($step_id, '_funnel_id', true)));
        return $upsell > 0 ? absint(self::text(get_post_meta($upsell, '_bwf_in_funnel', true))) : 0;
    }

    /** A stored date as given, or null for FunnelKit's empty date. */
    private static function date(mixed $value): ?string
    {
        $value = sanitize_text_field(self::text($value));
        return '' === $value || str_starts_with($value, '0000-00-00') ? null : $value;
    }

    private static function flag(mixed $value): bool
    {
        return in_array($value, [ true, 1, '1', 'true', 'yes' ], true);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @return array<array-key,mixed> */
    private static function arr(mixed $value): array
    {
        return is_array($value) ? $value : (is_object($value) ? get_object_vars($value) : []);
    }
}
