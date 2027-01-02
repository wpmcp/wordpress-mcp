<?php

namespace WPMCP\Admin;

use WPMCP\Admin\History\Change_Summary;
use WPMCP\Admin\History\Entry;
use WPMCP\Admin\History\Operation;
use WPMCP\Admin\History\State;
use WPMCP\Admin\History\Step;
use WPMCP\MCP\Request_Log;
use WPMCP\Safety\Snapshot;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\List_Operations;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The WPMCP home screen (admin.php?page=wpmcp): every change an AI app made
 * through WPMCP, newest first, grouped by day, each with what changed, where,
 * by whom and through which app, and a Restore button while it can still be
 * undone.
 *
 * What changed is read from the snapshots WPMCP already keeps (see
 * History\Change_Summary); nothing new is recorded for this screen. Several
 * edits in a row to the same item in one session fold into one entry that
 * opens to show each edit with its own Restore.
 */
class History_Page
{
    /** How many changes the screen lists; the Audit Log has the rest. */
    public const LIMIT = 50;

    /** Edits to one item this close together, in one session, fold into one entry. */
    private const GROUP_WINDOW = 900;

    /** Object types whose live state is read to describe the newest change to them. */
    private const LIVE_TYPES = [ 'post', 'option' ];

    /**
     * DOM id for one operation's row, so another screen can deep-link
     * straight to its undo point (the Requests tab on Audit_Log_Page does
     * this for rows that took a snapshot, issue #134). Sanitized because it
     * lands in an id attribute and a URL fragment.
     */
    public static function row_anchor(string $operation_id): string
    {
        return 'wpmcp-op-' . preg_replace('/[^A-Za-z0-9_-]/', '', $operation_id);
    }

    /**
     * What an undone row shows in place of its Restore button (issue #593).
     * The stored UTC time is shown in the site time zone, named, the same
     * way as the When column and the Audit Log.
     */
    public static function undone_label(string $rolled_back_at): string
    {
        /* translators: %s: date, time and time zone the change was undone. */
        return sprintf(__('Undone %s', 'wpmcp'), Audit_Log_Page::site_time($rolled_back_at));
    }

    public function render(): void
    {
        $result = (new List_Operations())->handle(['limit' => self::LIMIT]);
        $ops    = self::operations($result['operations'] ?? null);
        $total  = is_int($result['total_count'] ?? null) ? $result['total_count'] : count($ops);

        echo '<div class="wrap wpmcp-history">';
        $this->render_header();
        echo '<hr class="wp-header-end">';

        if ([] === $ops) {
            $this->render_empty();
            Delete_Undo_Points::render();
            echo '</div>';
            return;
        }

        $entries = $this->entries($ops);
        $this->render_bar($ops, $total);

        echo '<ol class="wpmcp-history__days">';
        foreach ($this->by_day($entries) as $day) {
            echo '<li class="wpmcp-history__day">';
            echo '<h2 class="wpmcp-history__day-label">' . esc_html($day['label']) . '<span>' . esc_html($day['date']) . '</span></h2>';
            echo '<ol class="wpmcp-history__entries">';
            foreach ($day['entries'] as $entry) {
                $this->render_entry($entry);
            }
            echo '</ol></li>';
        }
        echo '</ol>';

        echo '<p class="wpmcp-history__empty-filter" hidden>' . esc_html__('No changes match this filter.', 'wpmcp') . '</p>';

        if ($total > count($ops)) {
            printf(
                '<p class="wpmcp-history__more">%s <a href="%s">%s</a></p>',
                /* translators: %d: number of changes shown. */
                esc_html(sprintf(__('This screen shows the latest %d changes.', 'wpmcp'), count($ops))),
                esc_url(admin_url('admin.php?page=' . Audit_Log_Page::SLUG)),
                esc_html__('See the full record in the Audit Log', 'wpmcp')
            );
        }

        Delete_Undo_Points::render();
        echo '</div>';
        // The Restore buttons and filters are wired by
        // src/Admin/assets/history.js, which Screen_Assets loads on this
        // screen only, with history.css.
    }

    private function render_header(): void
    {
        echo '<header class="wpmcp-history__head">';
        echo '<div class="wpmcp-history__titlebar">';
        echo self::mark(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a constant SVG built in this class.
        echo '<h1>' . esc_html__('Agent history', 'wpmcp') . '</h1>';
        echo '<nav class="wpmcp-history__links" aria-label="' . esc_attr__('Related screens', 'wpmcp') . '">';
        printf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=' . Audit_Log_Page::SLUG)), esc_html__('Audit Log', 'wpmcp'));
        printf('<a href="%s">%s</a>', esc_url(admin_url('admin.php?page=' . Connection_Page::SLUG)), esc_html__('Connection', 'wpmcp'));
        echo '</nav></div>';
        echo '<p class="wpmcp-history__lead">'
            . esc_html__('Every change an AI app makes to this site through WPMCP is listed here, newest first: what it changed, where, and who it acted for. WPMCP keeps a copy of each item before changing it, so Restore puts that item back the way it was before the change.', 'wpmcp')
            . '</p>';
        echo '</header>';
    }

    private function render_empty(): void
    {
        echo '<div class="wpmcp-history__empty">';
        echo '<h2>' . esc_html__('No changes yet', 'wpmcp') . '</h2>';
        echo '<p>' . esc_html__('When an AI app connected to this site edits a page, a setting or a menu, the change appears here with a way to undo it.', 'wpmcp') . '</p>';
        printf('<a class="wpmcp-history__button" href="%s">%s</a>', esc_url(admin_url('admin.php?page=' . Connection_Page::SLUG)), esc_html__('Connect an AI app', 'wpmcp'));
        echo '</div>';
    }

    /**
     * @param list<Operation> $ops
     */
    private function render_bar(array $ops, int $total): void
    {
        $restorable = 0;
        $undone     = 0;
        foreach ($ops as $op) {
            if (State::Restorable === $op->state()) {
                ++$restorable;
            } elseif (State::Undone === $op->state()) {
                ++$undone;
            }
        }

        echo '<div class="wpmcp-history__bar">';
        echo '<p class="wpmcp-history__summary">';
        echo esc_html(
            $total > count($ops)
                /* translators: 1: total changes, 2: changes shown, 3: changes that can be restored. */
                ? sprintf(__('%1$d changes in total. The latest %2$d are below; %3$d of them can be restored.', 'wpmcp'), $total, count($ops), $restorable)
                /* translators: 1: changes shown, 2: changes that can be restored. */
                : sprintf(_n('%1$d change; %2$d can be restored.', '%1$d changes; %2$d can be restored.', count($ops), 'wpmcp'), count($ops), $restorable)
        );
        echo '</p>';
        echo '<div class="wpmcp-history__filters" role="group" aria-label="' . esc_attr__('Show', 'wpmcp') . '">';
        $filters = [
            'all'        => [ __('All', 'wpmcp'), count($ops) ],
            'restorable' => [ __('Can be restored', 'wpmcp'), $restorable ],
            'undone'     => [ __('Undone', 'wpmcp'), $undone ],
        ];
        foreach ($filters as $key => [ $label, $count ]) {
            printf(
                '<button type="button" class="wpmcp-history__filter" data-filter="%s" aria-pressed="%s">%s <span>%d</span></button>',
                esc_attr($key),
                'all' === $key ? 'true' : 'false',
                esc_html($label),
                absint($count)
            );
        }
        echo '</div></div>';
    }

    private function render_entry(Entry $entry): void
    {
        $steps = $entry->steps;
        $first = $entry->newest();
        $group = $entry->is_group();
        $plan  = $entry->is_plan_run();

        printf(
            '<li class="wpmcp-history__entry%s" data-state="%s"%s>',
            $group ? ' is-group' . ($plan ? ' is-plan' : '') : '',
            esc_attr($entry->state()->value),
            $group ? '' : ' id="' . esc_attr(self::row_anchor($first->op->operation_id)) . '"'
        );
        $this->render_time($first->op);

        echo '<div class="wpmcp-history__body">';
        if ($group) {
            echo '<details class="wpmcp-history__group"><summary>';
        }

        if ($plan) {
            // A run-plan run (wordpress-mcp#1134): one action, undone as one.
            echo '<p class="wpmcp-history__action"><strong>' . esc_html__('Ran a plan', 'wpmcp') . '</strong>';
            /* translators: %d: number of changes the plan run made. */
            echo '<span class="wpmcp-history__count">' . esc_html(sprintf(_n('%d step', '%d steps', count($steps), 'wpmcp'), count($steps))) . '</span>';
            echo '</p>';
            $this->render_meta($first->op, $first->client);
        } else {
            echo '<p class="wpmcp-history__action"><strong>' . esc_html(Change_Summary::action($first->op->tool_name)) . '</strong>';
            if ($group) {
                /* translators: %d: number of edits folded into this entry. */
                echo '<span class="wpmcp-history__count">' . esc_html(sprintf(_n('%d edit', '%d edits', count($steps), 'wpmcp'), count($steps))) . '</span>';
            }
            echo '</p>';

            $this->render_target($first->op);

            // One edit: its own change. Several: the net change from before the
            // oldest to after the newest, so the summary names each part once.
            $this->render_details($group ? $entry->net : $first->details);
            $this->render_meta($first->op, $first->client);
        }

        if ($group) {
            echo '<span class="wpmcp-history__toggle" aria-hidden="true"></span></summary>';
            echo '<ol class="wpmcp-history__steps">';
            foreach ($steps as $step) {
                printf('<li class="wpmcp-history__step" id="%s" data-state="%s">', esc_attr(self::row_anchor($step->op->operation_id)), esc_attr($step->state()->value));
                $this->render_time($step->op);
                echo '<div class="wpmcp-history__step-body">';
                if ($plan) {
                    echo '<p class="wpmcp-history__action"><strong>' . esc_html(Change_Summary::action($step->op->tool_name)) . '</strong></p>';
                    $this->render_target($step->op);
                }
                $this->render_details($step->details, __('No visible difference recorded', 'wpmcp'));
                echo '</div>';
                // A plan run's steps are undone together, by the run's one Restore.
                if (! $plan) {
                    $this->render_restore($step->op);
                }
                echo '</li>';
            }
            echo '</ol></details>';
        }
        echo '</div>';

        if ($plan) {
            $this->render_plan_restore($entry);
        } elseif (! $group) {
            $this->render_restore($first->op);
        } else {
            echo '<div class="wpmcp-history__actions"></div>';
        }
        echo '</li>';
    }

    private function render_time(Operation $op): void
    {
        $ts = $op->timestamp();
        echo '<div class="wpmcp-history__time">';
        if (null !== $ts) {
            printf(
                '<time datetime="%s" title="%s">%s</time>',
                esc_attr(gmdate('c', $ts)),
                esc_attr(Audit_Log_Page::site_time($op->created_at)),
                esc_html((string) wp_date(self::option_text('time_format', 'H:i'), $ts))
            );
        }
        echo '</div>';
    }

    private function render_target(Operation $op): void
    {
        $type = $op->object_type;
        $id   = $op->object_id;
        $ref  = $op->object_ref;

        echo '<p class="wpmcp-history__target">';
        if (in_array($type, [ 'post', 'post_create' ], true) && $id > 0) {
            $post = get_post($id);
            if ($post instanceof \WP_Post) {
                $type_object = get_post_type_object($post->post_type);
                $singular    = null !== $type_object ? ($type_object->labels->singular_name ?? null) : null;
                $kind        = is_string($singular) ? $singular : $post->post_type;
                $title       = wp_strip_all_tags(get_the_title($post));
                $title       = '' === $title ? __('(no title)', 'wpmcp') : $title;
                echo '<span class="wpmcp-history__kind">' . esc_html($kind) . '</span> ';
                $edit = get_edit_post_link($post, 'raw');
                if (is_string($edit) && '' !== $edit) {
                    printf('<a href="%s">%s</a>', esc_url($edit), esc_html($title));
                } else {
                    echo '<span>' . esc_html($title) . '</span>';
                }
                $view = is_post_type_viewable($post->post_type) && 'publish' === $post->post_status ? get_permalink($post) : false;
                if (is_string($view)) {
                    printf(' <a class="wpmcp-history__view" href="%s">%s</a>', esc_url($view), esc_html__('View', 'wpmcp'));
                }
                echo '</p>';
                return;
            }
            /* translators: %d: post id. */
            echo '<span class="wpmcp-history__kind">' . esc_html__('Post', 'wpmcp') . '</span> ' . esc_html(sprintf(__('#%d (no longer exists)', 'wpmcp'), $id)) . '</p>';
            return;
        }
        if ('option' === $type) {
            $name = '' !== $ref ? $ref : (string) $id;
            echo '<span class="wpmcp-history__kind">' . esc_html__('Setting', 'wpmcp') . '</span> ' . esc_html(Change_Summary::option_label($name));
            echo '</p>';
            return;
        }

        $label = List_Operations::object_label([ 'object_id' => $id, 'object_ref' => $ref ]);
        echo '<span class="wpmcp-history__kind">' . esc_html(ucwords(str_replace([ '_', '-' ], ' ', $type))) . '</span> ' . esc_html($label);
        echo '</p>';
    }

    /**
     * @param list<string> $lines
     */
    private function render_details(array $lines, string $fallback = ''): void
    {
        if ([] === $lines) {
            if ('' !== $fallback) {
                echo '<p class="wpmcp-history__nodetail">' . esc_html($fallback) . '</p>';
            }
            return;
        }
        echo '<ul class="wpmcp-history__details">';
        foreach ($lines as $line) {
            echo '<li>' . esc_html($line) . '</li>';
        }
        echo '</ul>';
    }

    private function render_meta(Operation $op, string $client): void
    {
        $user = get_userdata($op->user_id);
        echo '<p class="wpmcp-history__meta">';
        if ($user instanceof \WP_User) {
            /* translators: %s: the WordPress user the AI app acted as. */
            echo '<span>' . esc_html(sprintf(__('As %s', 'wpmcp'), $user->display_name)) . '</span>';
        }
        if ('' !== $client) {
            /* translators: %s: the AI app's name. */
            echo '<span>' . esc_html(sprintf(__('Through %s', 'wpmcp'), $client)) . '</span>';
        }
        echo '<span class="wpmcp-history__tool" title="' . esc_attr__('The WPMCP tool the app called', 'wpmcp') . '">' . esc_html(Change_Summary::short_tool($op->tool_name)) . '</span>';
        echo '</p>';
    }

    private function render_restore(Operation $op): void
    {
        echo '<div class="wpmcp-history__actions">';
        if ($op->rollback_available) {
            printf(
                '<button class="button wpmcp-restore" data-op="%s" data-nonce="%s" title="%s">%s</button>',
                esc_attr($op->operation_id),
                esc_attr(wp_create_nonce('wpmcp_restore')),
                esc_attr__('Put this item back the way it was before this change', 'wpmcp'),
                esc_html__('Restore', 'wpmcp')
            );
        } elseif (null !== $op->rolled_back_at) {
            // Already undone (issue #593): restoring it again would
            // overwrite every change made since.
            $at = $op->rolled_back_at;
            $ts = strtotime($at . ' UTC');
            printf(
                '<span class="wpmcp-history__undone" title="%s">%s</span>',
                esc_attr(self::undone_label($at)),
                esc_html(false === $ts ? __('Undone', 'wpmcp') : sprintf(
                    /* translators: %s: date and time the change was undone. */
                    __('Undone %s', 'wpmcp'),
                    (string) wp_date(self::option_text('date_format', 'j F') . ' ' . self::option_text('time_format', 'H:i'), $ts)
                ))
            );
        }
        echo '</div>';
    }

    /**
     * A plan run's one Restore (wordpress-mcp#1134): it undoes the whole run
     * through rollback-session with the plan run id, as the Audit Log's
     * Undo session button does, while any step can still be undone.
     */
    private function render_plan_restore(Entry $entry): void
    {
        echo '<div class="wpmcp-history__actions">';
        $state = $entry->state();
        if (State::Restorable === $state) {
            printf(
                '<button class="button wpmcp-restore" data-session="%s" data-nonce="%s" title="%s">%s</button>',
                esc_attr($entry->plan_run()),
                esc_attr(wp_create_nonce(Restore_Controller::SESSION_ACTION)),
                esc_attr__('Undo every change this plan made, newest first', 'wpmcp'),
                esc_html__('Restore', 'wpmcp')
            );
        } elseif (State::Undone === $state) {
            echo '<span class="wpmcp-history__undone">' . esc_html__('Undone', 'wpmcp') . '</span>';
        }
        echo '</div>';
    }

    /**
     * The rows of List_Operations::handle(), typed. Mixed because handle()
     * returns an untyped array; anything that is not a row is skipped.
     *
     * @return list<Operation>
     */
    private static function operations(mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $ops = [];
        foreach ($rows as $row) {
            $op = Operation::from_row($row);
            if (null !== $op) {
                $ops[] = $op;
            }
        }

        return $ops;
    }

    /** A text option, or $fallback when it is not a string. */
    private static function option_text(string $name, string $fallback): string
    {
        $value = get_option($name, $fallback);

        return is_string($value) ? $value : $fallback;
    }

    /**
     * Operations, newest first, folded into entries with what each changed.
     *
     * @param list<Operation> $ops
     * @return list<Entry>
     */
    private function entries(array $ops): array
    {
        $clients   = $this->clients();
        $snapshots = [];
        foreach ($ops as $op) {
            $row = Snapshot_Store::get_by_operation($op->operation_id);
            $snapshots[ $op->operation_id ] = is_array($row) && is_array($row['snapshot'] ?? null) ? $row['snapshot'] : null;
        }

        $steps = [];
        foreach ($ops as $i => $op) {
            $before  = $snapshots[ $op->operation_id ] ?? null;
            $after   = $this->after_state($ops, $i, $snapshots);
            $steps[] = new Step(
                $op,
                $before,
                $after,
                'post_create' === $op->object_type ? [] : Change_Summary::details($before, $after),
                $clients[ $op->operation_id ] ?? ''
            );
        }

        /** @var list<non-empty-list<Step>> $groups */
        $groups = [];
        $last   = null;
        foreach ($steps as $step) {
            $key = $step->op->group_key();
            $at  = $step->op->timestamp() ?? 0;
            if (null !== $last && [] !== $groups && $last['key'] === $key && abs($last['at'] - $at) <= self::GROUP_WINDOW) {
                $groups[ count($groups) - 1 ][] = $step;
            } else {
                $groups[] = [ $step ];
            }
            $last = [ 'key' => $key, 'at' => $at ];
        }

        $entries = [];
        foreach ($groups as $group) {
            $entry  = new Entry($group);
            $oldest = $entry->oldest();
            $entries[] = $entry->is_group() && ! $entry->is_plan_run() && 'post_create' !== $oldest->op->object_type
                ? new Entry($group, Change_Summary::details($oldest->before, $entry->newest()->after))
                : $entry;
        }

        return $entries;
    }

    /**
     * The item's state just after operation $i: the snapshot the next newer
     * change to it took, or the live item when there is none.
     *
     * @param list<Operation>                  $ops
     * @param array<string, array<mixed>|null> $snapshots
     * @return array<mixed>|null
     */
    private function after_state(array $ops, int $i, array $snapshots): ?array
    {
        $op = $ops[ $i ];
        for ($j = $i - 1; $j >= 0; --$j) {
            if ($ops[ $j ]->same_item($op)) {
                return $snapshots[ $ops[ $j ]->operation_id ] ?? null;
            }
        }
        if (! in_array($op->object_type, self::LIVE_TYPES, true)) {
            return null;
        }
        try {
            $live = Snapshot::capture($op->object_type, 'option' === $op->object_type && '' !== $op->object_ref ? $op->object_ref : (string) $op->object_id);
            // An item gone since (deleted outside WPMCP, or by a change older
            // than this list) says nothing about what this change did.
            if ('post' === $op->object_type && ! (is_array($live['data'] ?? null) && is_array($live['data']['post'] ?? null))) {
                return null;
            }

            return $live;
        } catch (\Throwable $e) {
            unset($e);
            return null;
        }
    }

    /**
     * The AI app behind each operation, from the request log. A row recorded
     * with just a user, address or authentication method names no app.
     *
     * @return array<string, string>
     */
    private function clients(): array
    {
        $map = [];
        foreach (Request_Log::list() as $row) {
            $op     = is_string($row['operation_id'] ?? null) ? $row['operation_id'] : '';
            $client = is_string($row['client'] ?? null) ? $row['client'] : '';
            if (
                '' === $op || in_array($client, ['', 'cookie', 'application_password', 'cli'], true)
                || str_starts_with($client, 'user:') || str_starts_with($client, 'ip:')
            ) {
                continue;
            }
            $map[ $op ] = $client;
        }

        return $map;
    }

    /**
     * Entries in site-time days, newest first.
     *
     * @param list<Entry> $entries
     * @return list<array{label: string, date: string, entries: list<Entry>}>
     */
    private function by_day(array $entries): array
    {
        $days  = [];
        $today = wp_date('Y-m-d');
        $yday  = wp_date('Y-m-d', time() - DAY_IN_SECONDS);
        foreach ($entries as $entry) {
            $ts  = $entry->newest()->op->timestamp() ?? 0;
            $key = (string) wp_date('Y-m-d', $ts);
            if (! isset($days[ $key ])) {
                $label = $key === $today ? __('Today', 'wpmcp') : ($key === $yday ? __('Yesterday', 'wpmcp') : (string) wp_date('l', $ts));
                $days[ $key ] = [
                    'label'   => $label,
                    'date'    => (string) wp_date('j F Y', $ts),
                    'entries' => [],
                ];
            }
            $days[ $key ]['entries'][] = $entry;
        }

        return array_values($days);
    }

    /** The WPMCP undo arc, small, beside the screen title. Decorative. */
    private static function mark(): string
    {
        return '<svg class="wpmcp-history__mark" viewBox="0 0 400 400" aria-hidden="true" focusable="false">'
            . '<path d="M212 372 A172 172 0 0 1 188 28" fill="none" stroke="currentColor" stroke-width="34" stroke-linecap="round" />'
            . '<path d="M176 -8 L262 39 L176 86 Z" fill="currentColor" />'
            . '</svg>';
    }
}
