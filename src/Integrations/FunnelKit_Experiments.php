<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

use WPMCP\Safety\FunnelKit_Experiment_Snapshot;
use WPMCP\Safety\Snapshot_Store;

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
 * through wpmcp_funnelkit_experiments_active) every op here answers
 * funnelkit_pro_inactive.
 *
 * Issue #1481 adds set-funnelkit-experiment-winner, through POST
 * experiment/<id>/winner/<winner_id>, the route FunnelKit's own "Declare
 * winner" button calls. FunnelKit then duplicates the old control into a
 * new variant post, transfers the control to it, drafts every other
 * variant, copies the winner's content and settings into the control step
 * and completes the experiment. A funnel snapshot cannot put that back
 * exactly (new posts, copied meta, the experiment row), so the op is
 * destructive and not undoable: an unconfirmed call answers
 * confirmation_required with a preview that says so, and only confirm:true
 * in the call's own arguments runs it.
 *
 * Issue #1628 adds start-funnelkit-experiment and stop-funnelkit-experiment,
 * through POST experiment/<id>/start and experiment/<id>/pause, the routes
 * FunnelKit's own Start and Pause buttons call. FunnelKit has no route back
 * to draft, so each is snapshotted first as a 'funnelkit_experiment' image
 * (FunnelKit_Experiment_Snapshot: the experiment row and its control step's
 * _experiment_status meta) and rollback-operation puts that back exactly.
 * What a snapshot cannot hold is refused before anything is written: a first
 * start (activity still empty) runs FunnelKit's stats reset, which deletes
 * the variants' report view rows from the start day (or the last reset) on,
 * so it is refused while such rows exist. FunnelKit's own readiness answer
 * (variants, traffic, templates) is passed on as funnelkit_refused, and the
 * undo point of a refused call that changed nothing is voided.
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
        $base   = [ 'mode' => 'read', 'tier' => 'pro', 'capability' => 'manage_woocommerce', 'requires' => $gate ];
        $target = static fn (array $args): array => [ 'object_type' => FunnelKit_Experiment_Snapshot::TYPE, 'object_id' => absint(self::text($args['experiment_id'] ?? null)) ];
        // Experiments and funnels are rows of FunnelKit's own tables with no
        // per-row WordPress capability: they take manage_woocommerce, the
        // capability of FunnelKit's screens. A winner is a step page, a post
        // the caller must be able to edit (wpmcp-pro#1007).
        $row  = [ 'type' => 'entry', 'capability' => 'manage_woocommerce' ];
        $step = [ 'type' => 'post', 'own_type' => true, 'access' => 'write' ];

        return [
            'list-funnelkit-experiments' => $base + [
                'objects'      => [ 'funnel_id' => $row ],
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
            'set-funnelkit-experiment-winner' => [ 'mode' => 'destructive', 'undoable' => false ] + $base + [
                'objects'         => [ 'experiment_id' => $row, 'winner_id' => $step ],
                'description'     => 'Declare a FunnelKit A/B experiment\'s winning variant: FunnelKit copies it into the control step, drafts the other variants and completes the experiment. Cannot be undone; needs confirm:true',
                'input_schema'    => [ 'type' => 'object', 'properties' => [ 'experiment_id' => $id, 'winner_id' => $id ], 'required' => [ 'experiment_id', 'winner_id' ] ],
                'validate'        => static fn (array $args): ?array => self::winner_refusal($args),
                'confirm_preview' => static fn (array $args): array => self::winner_preview($args),
                'handler'         => static fn (array $args): array => self::set_winner($args),
            ],
            'start-funnelkit-experiment' => [ 'mode' => 'write' ] + $base + [
                'objects'      => [ 'experiment_id' => $row ],
                'description'  => 'Start (or resume) a FunnelKit A/B experiment through FunnelKit, which checks its variants and traffic first. Snapshotted; rollback puts it back exactly',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'experiment_id' => $id ], 'required' => [ 'experiment_id' ] ],
                'validate'     => static fn (array $args): ?array => self::run_refusal($args, 'start'),
                'snapshot'     => $target,
                'handler'      => static fn (array $args, array $context): array => self::run($args, $context, 'start'),
            ],
            'stop-funnelkit-experiment'  => [ 'mode' => 'write' ] + $base + [
                'objects'      => [ 'experiment_id' => $row ],
                'description'  => 'Pause a running FunnelKit A/B experiment through FunnelKit. Snapshotted; rollback puts it back exactly',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'experiment_id' => $id ], 'required' => [ 'experiment_id' ] ],
                'validate'     => static fn (array $args): ?array => self::run_refusal($args, 'stop'),
                'snapshot'     => $target,
                'handler'      => static fn (array $args, array $context): array => self::run($args, $context, 'stop'),
            ],
            'get-funnelkit-experiment'   => $base + [
                'objects'      => [ 'experiment_id' => $row ],
                'description'  => 'One FunnelKit A/B experiment: title, status, dates, control step, funnel and each variant\'s title, traffic, control, winner, active and view link',
                'input_schema' => [ 'type' => 'object', 'properties' => [ 'experiment_id' => $id ], 'required' => [ 'experiment_id' ] ],
                'handler'      => static fn (array $args): array => self::get_experiment(absint(self::text($args['experiment_id'] ?? null))),
            ],
        ];
    }

    /**
     * @param array<array-key,mixed> $args
     * @return array<string,mixed>
     */
    private static function list_experiments(array $args): array
    {
        $page      = max(1, absint(self::text($args['page'] ?? null)));
        $asked     = absint(self::text($args['per_page'] ?? null));
        $per_page  = min(self::MAX_PER_PAGE, $asked > 0 ? $asked : self::DEFAULT_PER_PAGE);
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

        $out = [ 'experiments' => [], 'page' => $page, 'per_page' => $per_page ];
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
     * Why a winner cannot be declared: no such experiment, already completed,
     * or a winner that is not one of its variants.
     *
     * @param array<array-key,mixed> $args
     * @return array{code:string,message:string,data:array<string,mixed>}|null
     */
    private static function winner_refusal(array $args): ?array
    {
        $experiment_id = absint(self::text($args['experiment_id'] ?? null));
        $winner_id     = absint(self::text($args['winner_id'] ?? null));
        $experiment    = self::read($experiment_id);
        if (null === $experiment) {
            return [ 'code' => 'experiment_not_found', 'message' => 'No FunnelKit A/B experiment has that id.', 'data' => [ 'experiment_id' => $experiment_id ] ];
        }
        if ('completed' === $experiment['status']) {
            return [ 'code' => 'experiment_completed', 'message' => 'This experiment is completed: FunnelKit has already declared its winner.', 'data' => [ 'experiment_id' => $experiment_id ] ];
        }
        $ids = array_column($experiment['variants'], 'id');
        if (! in_array($winner_id, $ids, true)) {
            return [
                'code'    => 'not_a_variant',
                'message' => sprintf('Step %d is not a variant of experiment %d.', $winner_id, $experiment_id),
                'data'    => [ 'experiment_id' => $experiment_id, 'winner_id' => $winner_id, 'variant_ids' => $ids ],
            ];
        }
        return null;
    }

    /**
     * What declaring the winner does, for the confirmation question.
     *
     * @param array<array-key,mixed> $args
     * @return array{message:string,data:array<string,mixed>}
     */
    private static function winner_preview(array $args): array
    {
        $experiment = self::read(absint(self::text($args['experiment_id'] ?? null)));
        $winner_id  = absint(self::text($args['winner_id'] ?? null));
        $winner     = null;
        $drafted    = [];
        foreach (null !== $experiment ? $experiment['variants'] : [] as $variant) {
            if ($winner_id === $variant['id']) {
                $winner = $variant;
            } elseif (! $variant['control']) {
                $drafted[] = $variant['id'];
            }
        }
        $control      = null !== $experiment ? (int) $experiment['control_step_id'] : 0;
        $title        = null !== $experiment ? $experiment['title'] : '';
        $winner_title = null !== $winner ? $winner['title'] : '';
        $message      = null !== $winner && $winner['control']
            ? sprintf('Declares the original (step %d) the winner of "%s": FunnelKit keeps it as the control step, drafts the other variants and completes the experiment.', $control, $title)
            : sprintf('Declares "%s" (step %d) the winner of "%s": FunnelKit copies it into the control step %d, keeps the old control as a drafted copy, drafts the other variants and completes the experiment.', $winner_title, $winner_id, $title, $control);

        return [
            'message' => $message . ' This cannot be undone: no snapshot is taken and rollback-operation cannot restore it.',
            'data'    => [
                'experiment_id'    => null !== $experiment ? $experiment['id'] : 0,
                'winner_id'        => $winner_id,
                'winner_title'     => $winner_title,
                'control_step_id'  => $control,
                'variants_drafted' => $drafted,
                'undoable'         => false,
            ],
        ];
    }

    /**
     * @param array<array-key,mixed> $args
     * @return array<string,mixed>
     */
    private static function set_winner(array $args): array
    {
        $experiment_id = absint(self::text($args['experiment_id'] ?? null));
        $winner_id     = absint(self::text($args['winner_id'] ?? null));
        $data          = FunnelKit_Writes::rest('POST', sprintf('/funnelkit-app/experiment/%d/winner/%d', $experiment_id, $winner_id));
        if (true !== ($data['status'] ?? null)) {
            FunnelKit_Writes::refuse('funnelkit_refused', FunnelKit_Writes::message($data, 'FunnelKit did not declare the winner.'), [ 'experiment_id' => $experiment_id, 'winner_id' => $winner_id ]);
        }
        $after = self::read($experiment_id);

        return [
            'experiment_id' => $experiment_id,
            'winner_id'     => $winner_id,
            'winner_title'  => sanitize_text_field(self::text($data['winner_title'] ?? null)),
            'status'        => null !== $after ? $after['status'] : null,
            'recoverable'   => false,
        ];
    }

    /**
     * Why an experiment cannot be started or stopped undoably: no such
     * experiment, completed, already in the state asked for, its row cannot
     * be snapshotted, or (a first start) FunnelKit's stats reset would delete
     * report rows the snapshot does not hold.
     *
     * @param array<array-key,mixed> $args
     * @return array{code:string,message:string,data:array<string,mixed>}|null
     */
    private static function run_refusal(array $args, string $action): ?array
    {
        $experiment_id = absint(self::text($args['experiment_id'] ?? null));
        $experiment    = self::read($experiment_id);
        $data          = [ 'experiment_id' => $experiment_id ];
        if (null === $experiment) {
            return [ 'code' => 'experiment_not_found', 'message' => 'No FunnelKit A/B experiment has that id.', 'data' => $data ];
        }
        $status = $experiment['status'];
        if ('completed' === $status) {
            return [ 'code' => 'experiment_completed', 'message' => 'This experiment is completed: FunnelKit has declared its winner, so it cannot be started or stopped.', 'data' => $data ];
        }
        if ('start' === $action && 'started' === $status) {
            return [ 'code' => 'experiment_already_started', 'message' => 'This experiment is already running.', 'data' => $data ];
        }
        if ('stop' === $action && 'started' !== $status) {
            return [ 'code' => 'experiment_not_started', 'message' => sprintf('Only a running experiment can be stopped; this one is %s.', $status), 'data' => $data + [ 'status' => $status ] ];
        }
        $before = FunnelKit_Experiment_Snapshot::capture($experiment_id)['data']['before'];
        if (null === $before) {
            return [ 'code' => 'experiment_not_undoable', 'message' => 'FunnelKit\'s experiment table could not be read, so this change could not be undone; it was not made.', 'data' => $data ];
        }
        if ('start' === $action && null === ($before['row']['activity'] ?? null)) {
            $rows = self::reset_rows($before['row']);
            if ($rows > 0) {
                return [
                    'code'    => 'experiment_start_not_undoable',
                    'message' => sprintf('Starting this experiment for the first time makes FunnelKit reset its stats, deleting %d report row(s) of its variants that an undo could not bring back. Start it from FunnelKit\'s A/B screen if that is intended.', $rows),
                    'data'    => $data + [ 'report_rows' => $rows ],
                ];
            }
        }
        return null;
    }

    /**
     * How many report view rows FunnelKit's first start stats reset would
     * delete: its variants' rows dated from the last reset (or today, the
     * start date) on, of any type (a superset of the types each step kind
     * resets, so the check never undercounts).
     *
     * @param array<string,?string> $row
     */
    private static function reset_rows(array $row): int
    {
        $db = $GLOBALS['wpdb'] ?? null;
        if (! $db instanceof \wpdb) {
            return 0;
        }
        $variants = json_decode($row['variants'] ?? '', true);
        $ids      = is_array($variants) ? array_values(array_filter(array_map('absint', array_keys($variants)), static fn (int $id): bool => $id > 0)) : [];
        if ([] === $ids) {
            return 0;
        }
        $reset = $row['last_reset_date'] ?? '';
        $from  = '' !== $reset && ! str_starts_with($reset, '0000-00-00') ? substr($reset, 0, 10) : current_time('Y-m-d');
        $table = $db->prefix . 'wfco_report_views';

        $suppress = $db->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- FunnelKit's own table, counted live before a write; the id list is one %d per id.
        $count = $db->get_var($db->prepare('SELECT COUNT(*) FROM %i WHERE date >= %s AND object_id IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')', $table, $from, ...$ids));
        $db->suppress_errors($suppress);
        return absint(self::text($count));
    }

    /**
     * Start or pause through FunnelKit's own route. A refusal that changed
     * nothing voids the undo point; anything that landed is recorded into it.
     *
     * @param array<array-key,mixed> $args
     * @param array<array-key,mixed> $context
     * @return array<string,mixed>
     */
    private static function run(array $args, array $context, string $action): array
    {
        $experiment_id = absint(self::text($args['experiment_id'] ?? null));
        $operation_id  = self::text($context['operation_id'] ?? null);
        $before        = FunnelKit_Experiment_Snapshot::capture($experiment_id);
        $data          = FunnelKit_Writes::rest('POST', sprintf('/funnelkit-app/experiment/%d/%s', $experiment_id, 'start' === $action ? 'start' : 'pause'));

        if (true !== ($data['status'] ?? null)) {
            if ('' !== $operation_id && FunnelKit_Experiment_Snapshot::capture($experiment_id) === $before) {
                Snapshot_Store::delete_operation($operation_id);
            } else {
                FunnelKit_Experiment_Snapshot::record($operation_id);
            }
            FunnelKit_Writes::refuse('funnelkit_refused', FunnelKit_Writes::message($data, 'start' === $action ? 'FunnelKit did not start the experiment.' : 'FunnelKit did not pause the experiment.'), [ 'experiment_id' => $experiment_id ]);
        }
        FunnelKit_Experiment_Snapshot::record($operation_id);
        $after = self::read($experiment_id);

        return [
            'experiment_id' => $experiment_id,
            'status'        => null !== $after ? $after['status'] : null,
            'date_started'  => null !== $after ? $after['date_started'] : null,
        ];
    }

    /**
     * One experiment from FunnelKit's single route, built from chosen fields,
     * or null when FunnelKit has none with that id.
     *
     * @return array{id:int,title:string,status:string,type:string,date_added:?string,date_started:?string,date_completed:?string,control_step_id:?int,funnel_id:?int,variant_count:int,variants:list<array{id:int,title:string,traffic:?float,control:bool,winner:bool,active:bool,view_url?:?string}>,description?:string}|null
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
