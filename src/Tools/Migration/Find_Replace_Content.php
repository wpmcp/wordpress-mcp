<?php

namespace WPMCP\Tools\Migration;

use WPMCP\Safety\Kses_Safety;
use WPMCP\Safety\Mutation_Failed;
use WPMCP\Safety\Post_Write_Refused;
use WPMCP\Safety\Safe_Mutation;
use WPMCP\Safety\Save_Filters;
use WPMCP\Safety\Session_Id;
use WPMCP\Safety\Snapshot_Store;
use WPMCP\Tools\Backup\Url_Rewriter;
use WPMCP\Tools\Builders\Builder_Detector;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Content\Code_Posts;
use WPMCP\Tools\Content\Content_Guard;
use WPMCP\Tools\Meta\Meta_Write_Policy;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Site-wide find-and-replace across post content, and optionally titles,
 * excerpts and selected post meta. Preview-only by default.
 *
 * The sibling of rewrite-site-urls, scoped to posts so that, unlike that
 * pass, it can be fully snapshot-backed: every changed post is written
 * through Safe_Mutation under ONE session id handed back to the caller, so
 * rollback-session undoes the whole pass. That is the caller's session_id
 * when one is given, so the pass joins that chat's session and is undone with
 * its other writes, and a new id otherwise (issue #1255). The pass runs with
 * pruning held and snapshot pruning keeps a named session whole (issue #439),
 * so a pass larger than Snapshot_Store::history_limit() is still undone in
 * full; it used to be refused outright (issue #442).
 *
 * Replacement inside meta reuses Url_Rewriter::transform(), the same
 * serialization-aware walk the URL rewrite uses: serialized values are
 * decoded, replaced leaf by leaf (never in array keys) and reserialized with
 * correct lengths, and a value holding an object or failing to decode is
 * skipped and reported. JSON meta is replaced as text and kept only if the
 * result still decodes. Block-editor content is kept only if every block
 * comment's attribute JSON still decodes. Posts whose page a builder
 * renders from its own meta (every builder Builder_Detector knows except
 * the shortcode builders below) have their content skipped and reported:
 * the builder overwrites or ignores post_content, so a replacement there is
 * lost or does nothing. Divi 4, WPBakery, Avada and
 * Flatsome keep their source in post_content as shortcodes; their content is
 * replaced only when every shortcode tag, its order and its attribute names
 * survive and no quote is added to or removed from a tag, so a replacement
 * can never break out of an attribute value.
 *
 * Bounded: the before and after copies the scan keeps
 * have a byte budget (MAX_PLAN_BYTES, filterable down only through
 * wpmcp_find_replace_max_bytes), and the scan and the apply each a time
 * budget (half of max_execution_time, 30 seconds without one; filter
 * wpmcp_find_replace_time_budget). A scan past either budget is truncated.
 * An apply past its time budget stops between posts and reports how many
 * are left; the same call again with the returned session_id carries on, so
 * one rollback-session still undoes the whole pass. The rerun, and its dry
 * run, skip the posts the same replacement already changed in that session;
 * a different replacement in the same session is a new pass (issue #693).
 *
 * builders:["elementor"] is a pass of its own over Elementor's layouts
 * (Elementor_Find_Replace): text settings only, applied page by page with
 * the hashes its dry run returned.
 *
 * Every refusal (empty search, protected meta, unsafe regex, a truncated
 * scan, too many posts without confirm:true) happens before the first write.
 */
class Find_Replace_Content
{
    /** Posts an apply may change before confirm:true is required. */
    public const CONFIRM_THRESHOLD = 10;

    public const DEFAULT_MAX_MATCHES = 500;
    public const MAX_MATCHES_CEILING = 5000;

    private const MAX_SEARCH_LENGTH = 1000;
    private const MAX_REGEX_LENGTH  = 200;

    /** Backtracking budget while a caller-supplied regex runs. */
    private const REGEX_BACKTRACK_LIMIT = 100000;

    private const BATCH_SIZE   = 200;
    private const SNIPPETS_MAX = 3;
    private const SNIPPET_PAD  = 40;

    private const FIELDS = ['content' => 'post_content', 'title' => 'post_title', 'excerpt' => 'post_excerpt'];

    private const STATUSES = ['publish', 'draft', 'pending', 'private', 'future'];

    /** Builder_Detector answers whose content WordPress itself renders. */
    private const CONTENT_EDITORS = ['classic', 'gutenberg'];

    /** Builders whose source is shortcodes in post_content (Divi 5 is blocks there). */
    private const SHORTCODE_BUILDERS = ['divi', 'wpbakery', 'avada', 'flatsome'];

    /** Display names for the skip reason; any other slug is shown as is. */
    private const BUILDER_NAMES = [
        'elementor'       => 'Elementor',
        'bricks'          => 'Bricks',
        'beaver-builder'  => 'Beaver Builder',
        'breakdance'      => 'Breakdance',
        'oxygen'          => 'Oxygen',
        'oxygen-classic'  => 'Oxygen (classic)',
        'thrive'          => 'Thrive Architect',
        'cornerstone'     => 'Cornerstone',
        'betheme'         => 'BeTheme BeBuilder',
        'brizy'           => 'Brizy',
        'siteorigin'      => 'SiteOrigin Page Builder',
        'kirki'           => 'Kirki',
        'visual-composer' => 'Visual Composer',
    ];

    /** Bytes of before and after copies one scan may hold. */
    public const MAX_PLAN_BYTES = 33554432;

    /** Seconds per phase when PHP has no max_execution_time. */
    private const DEFAULT_TIME_BUDGET = 30;

    /** One shortcode tag: an optional slash, the name, then up to the first ]. */
    private const SHORTCODE_TAG = '/\[(\/?)([A-Za-z_][A-Za-z0-9_-]*)(?![A-Za-z0-9_-])([^\]]*)\]/';

    private string $pattern = '';
    private bool $regex     = false;
    private string $replace = '';

    public function __construct(
        private readonly Kses_Safety $kses = new Kses_Safety(),
        private readonly Builder_Meta_Keys $builder_keys = new Builder_Meta_Keys()
    ) {
    }

    public function handle(array $args): array
    {
        $search        = (string) ($args['search'] ?? '');
        $this->replace = (string) ($args['replace'] ?? '');
        $this->regex   = true === ($args['regex'] ?? false);
        $case          = false !== ($args['case_sensitive'] ?? true);
        // Only a literal false turns the dry run off.
        $dry_run     = false !== ($args['dry_run'] ?? true);
        $confirm     = true === ($args['confirm'] ?? null);
        $max_matches = max(1, min(self::MAX_MATCHES_CEILING, (int) ($args['max_matches'] ?? self::DEFAULT_MAX_MATCHES)));

        if ('' === $search) {
            throw new \InvalidArgumentException('search must not be empty.');
        }
        if (strlen($search) > self::MAX_SEARCH_LENGTH) {
            throw new \InvalidArgumentException(sprintf('search is limited to %d bytes.', (int) self::MAX_SEARCH_LENGTH));
        }
        if (! $this->regex && $case && $search === $this->replace) {
            throw new \InvalidArgumentException('search and replace are identical; nothing would change.');
        }

        $this->pattern = $this->build_pattern($search, $case);

        $fields     = $this->fields($args);
        $meta_keys  = $this->meta_keys($args, $fields);
        $post_types = $this->post_types($args);
        $statuses   = $this->statuses($args);
        $post_ids   = array_values(array_filter(array_map('intval', (array) ($args['post_ids'] ?? [])), static fn (int $id): bool => $id > 0));

        // The dry run joins the session too, so a preview of a resumed pass
        // counts only the posts the rerun would still change (#693).
        $joined = $this->joins_session($args);
        if ($this->wants_elementor($args)) {
            $scope = new Elementor_Page_Scope($post_types, $statuses, $post_ids, $joined);
            return [ 'dry_run' => $dry_run, 'builder' => 'elementor', 'regex' => $this->regex, 'case_sensitive' => $case ]
                + $this->elementor_pass($scope, $args, $dry_run, $confirm, $max_matches);
        }
        $backtrack = ini_get('pcre.backtrack_limit');
        if ($this->regex) {
            // phpcs:ignore WordPress.PHP.IniSet.Risky -- lowered (never raised) for the duration of one caller-supplied regex pass and restored below.
            ini_set('pcre.backtrack_limit', (string) self::REGEX_BACKTRACK_LIMIT);
        }
        try {
            $scan = $this->scan($search, $case, $fields, $meta_keys, $post_types, $statuses, $post_ids, $max_matches, $joined);
        } finally {
            if ($this->regex && false !== $backtrack) {
                // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the value read above.
                ini_set('pcre.backtrack_limit', $backtrack);
            }
        }

        $out = [
            'dry_run'          => $dry_run,
            'regex'            => $this->regex,
            'case_sensitive'   => $case,
            'posts_scanned'    => $scan['scanned'],
            'posts_matched'    => count($scan['plans']),
            'total_matches'    => $scan['total'],
            'truncated'        => $scan['truncated'],
            'truncated_reason' => $scan['reason'],
            'byte_budget'      => $this->byte_budget(),
            'matches'          => array_map(static fn (array $p): array => $p['report'], array_values($scan['plans'])),
            'skipped'          => $scan['skipped'],
        ];

        if ($dry_run) {
            return $out;
        }

        $this->assert_can_apply($scan, $confirm, $max_matches);

        $session_id = $joined ?? wp_generate_uuid4();
        $applied    = [];
        $failed     = [];
        $remaining  = count(array_filter($scan['plans'], static fn (array $p): bool => [] !== $p['writes']));
        $deadline   = microtime(true) + $this->time_budget('apply');
        // Held so no write of the pass prunes an earlier one; the next write
        // after it prunes by whole sessions and keeps this one intact.
        Snapshot_Store::hold_pruning(function () use ($scan, $session_id, $deadline, &$applied, &$failed, &$remaining): void {
            foreach ($scan['plans'] as $post_id => $plan) {
                if ([] === $plan['writes']) {
                    continue;
                }
                // Stop between posts once the budget is spent; at least one
                // post is written per call, so a rerun always progresses.
                if (([] !== $applied || [] !== $failed) && microtime(true) >= $deadline) {
                    break;
                }
                $remaining--;
                /** @var array{post: array<string, array{from: string, to: string}>, meta: array<int, array{from: string, to: string}>} $writes */
                $writes = $plan['writes'];
                $result = $this->apply_post($post_id, $writes, $session_id);
                if (isset($result['error'])) {
                    $failed[] = ['post_id' => $post_id, 'reason' => $result['error']] + (isset($result['operation_id']) ? ['operation_id' => $result['operation_id']] : []);
                    continue;
                }
                $applied[] = ['post_id' => (int) $post_id, 'operation_id' => $result['operation_id']];
            }
        });

        $out['session_id']  = $session_id;
        $out['applied']     = $applied;
        $out['failed']      = $failed;
        $out['complete']    = 0 === $remaining;
        $out['remaining']   = $remaining;
        $out['recoverable'] = true;
        $out['note']        = null === $joined
            ? 'wpmcp/rollback-session with this session_id restores every changed post.'
            : 'wpmcp/rollback-session with this session_id restores every changed post, with the other writes recorded under it.';
        if (0 < $remaining) {
            $out['note'] = sprintf(
                'Stopped at the time budget with %d posts left to change. Run the same call again with session_id %s to continue; ',
                $remaining,
                $session_id
            ) . $out['note'];
        }

        return $out;
    }

    /**
     * Whether this call is the Elementor pass, builders:["elementor"]
     * (wpmcp-pro#982). It searches Elementor layouts only, so each page keeps
     * one undo point; fields and meta_keys belong to the normal pass.
     *
     * @param array<array-key, mixed> $args
     */
    private function wants_elementor(array $args): bool
    {
        $builders = (array) ($args['builders'] ?? []);
        if ([] === $builders) {
            return false;
        }
        if (['elementor'] !== array_values(array_unique($builders, SORT_REGULAR))) {
            throw new \InvalidArgumentException('builders takes only ["elementor"].');
        }
        if ([] !== (array) ($args['fields'] ?? []) || [] !== (array) ($args['meta_keys'] ?? [])) {
            throw new \InvalidArgumentException('builders searches Elementor layouts only; use a separate call, without builders, for fields or meta_keys.');
        }
        return true;
    }

    /**
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private function elementor_pass(Elementor_Page_Scope $scope, array $args, bool $dry_run, bool $confirm, int $max_matches): array
    {
        $search  = is_string($args['search'] ?? null) ? $args['search'] : '';
        $markup  = Markup_Ranges::is_wanted_by($search);
        $replace = function (string $text, bool $visible_only = false) use ($markup): array {
            $snippets = [];
            [$new, $count, $inside] = $this->replace_text($text, $snippets, $visible_only && ! $markup ? Markup_Ranges::of($text) : null);
            return [$new, $count, $snippets[0] ?? '', $inside];
        };
        $pass   = new Elementor_Find_Replace($replace, $this->replacement() + ['builder' => 'elementor'], $this->kses);
        $hashes = [];
        foreach ((array) ($args['hashes'] ?? []) as $post_id => $hash) {
            if (is_int($post_id) && 0 < $post_id && is_string($hash)) {
                $hashes[ $post_id ] = $hash;
            }
        }
        if (! $dry_run && [] === $hashes) {
            throw new \InvalidArgumentException('Run the dry run first, then pass its hashes to apply it.');
        }

        $backtrack = ini_get('pcre.backtrack_limit');
        if ($this->regex) {
            // phpcs:ignore WordPress.PHP.IniSet.Risky -- lowered (never raised) for the duration of one caller-supplied regex pass and restored below.
            ini_set('pcre.backtrack_limit', (string) self::REGEX_BACKTRACK_LIMIT);
        }
        try {
            return $dry_run
                ? $pass->preview($scope, $max_matches, $this->time_budget('scan'))
                : $pass->apply($scope, $hashes, $confirm, $this->time_budget('apply'));
        } finally {
            if ($this->regex && false !== $backtrack) {
                // phpcs:ignore WordPress.PHP.IniSet.Risky -- restores the value read above.
                ini_set('pcre.backtrack_limit', $backtrack);
            }
        }
    }

    /**
     * Compile the search into one PCRE. A plain search is quoted, so
     * matching and counting share a single engine for both modes. \x01 is
     * the delimiter because no printable character is safe to reserve in a
     * caller-written pattern.
     */
    private function build_pattern(string $search, bool $case): string
    {
        $flags = $case ? '' : 'i';

        if (! $this->regex) {
            return "\x01" . preg_quote($search, "\x01") . "\x01u" . $flags;
        }

        if (strlen($search) > self::MAX_REGEX_LENGTH) {
            throw new \InvalidArgumentException(sprintf('A regex search is limited to %d characters.', (int) self::MAX_REGEX_LENGTH));
        }
        if (false !== strpos($search, "\x01")) {
            throw new \InvalidArgumentException('The regex contains a control character this tool reserves.');
        }
        // A quantified group whose body itself ends in a quantifier, e.g.
        // (a+)+ or (\w+\s?)*, is the classic catastrophic-backtracking
        // shape. Refused up front; the lowered backtrack limit catches the
        // rest at run time.
        if (preg_match('/[+*?}]\)[+*{]/', $search)) {
            throw new \InvalidArgumentException('Nested quantifiers such as (a+)+ are refused: they can backtrack catastrophically.');
        }

        $pattern = "\x01" . $search . "\x01u" . $flags;
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- an invalid caller pattern is reported as a refusal below, not as a PHP warning.
        $valid = @preg_match($pattern, '');
        if (false === $valid) {
            throw new \InvalidArgumentException('The regex does not compile.');
        }
        if (1 === $valid) {
            throw new \InvalidArgumentException('The regex matches an empty string, which would insert the replacement everywhere.');
        }

        return $pattern;
    }

    /** @return array<int, string> */
    private function fields(array $args): array
    {
        $fields = array_values(array_unique(array_map('strval', (array) ($args['fields'] ?? ['content']))));
        if ([] === $fields) {
            $fields = ['content'];
        }
        $known = array_merge(array_keys(self::FIELDS), ['meta']);
        foreach ($fields as $field) {
            if (! in_array($field, $known, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown field "%s"; use content, title, excerpt or meta.', esc_html($field)));
            }
        }
        return $fields;
    }

    /** @return array<int, string> */
    private function meta_keys(array $args, array $fields): array
    {
        $keys = array_values(array_unique(array_filter(array_map('strval', (array) ($args['meta_keys'] ?? [])), 'strlen')));
        if ([] !== $keys) {
            $guard = Content_Guard::check_meta(array_flip($keys));
            if (true !== $guard) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Content_Guard escapes the key it interpolates; the rest is plugin literal.
                throw new \InvalidArgumentException($guard);
            }
            Code_Posts::assert_meta_writable(null, $keys);
            $this->builder_keys->assert_writable($keys);
        }
        if (in_array('meta', $fields, true) && [] === $keys) {
            throw new \InvalidArgumentException('fields includes meta, so meta_keys must name the keys to search.');
        }
        return in_array('meta', $fields, true) ? $keys : [];
    }

    /** @return array<int, string> */
    private function post_types(array $args): array
    {
        $types = array_values(array_unique(array_map('strval', (array) ($args['post_types'] ?? ['post', 'page']))));
        foreach ($types as $type) {
            if (! Content_Guard::is_writable_post_type($type) || ! Content_Guard::is_agent_readable_post_type($type)) {
                throw new \InvalidArgumentException(sprintf('Post type "%s" is unknown or not writable here.', esc_html($type)));
            }
        }
        if ([] === $types) {
            throw new \InvalidArgumentException('post_types must name at least one post type.');
        }
        return $types;
    }

    /** @return array<int, string> */
    private function statuses(array $args): array
    {
        $statuses = array_values(array_unique(array_map('strval', (array) ($args['statuses'] ?? self::STATUSES))));
        foreach ($statuses as $status) {
            if (! in_array($status, self::STATUSES, true)) {
                throw new \InvalidArgumentException(sprintf('Status "%s" is not searchable; use %s.', esc_html($status), esc_html(implode(', ', self::STATUSES))));
            }
        }
        if ([] === $statuses) {
            throw new \InvalidArgumentException('statuses must name at least one status.');
        }
        return $statuses;
    }

    /**
     * Walk the scoped posts by primary key and plan every change in memory.
     *
     * @param array<int, string> $fields
     * @param array<int, string> $meta_keys
     * @param array<int, string> $post_types
     * @param array<int, string> $statuses
     * @param array<int, int> $post_ids
     * @return array{scanned: int, total: int, truncated: bool, reason: ?string, plans: array<int, array{report: array<string, mixed>, writes: array<string, mixed>}>, skipped: array<int, array{post_id: int, field: string, reason: string, builder?: string}>}
     */
    private function scan(string $search, bool $case, array $fields, array $meta_keys, array $post_types, array $statuses, array $post_ids, int $max_matches, ?string $session_id): array
    {
        global $wpdb;

        $columns = [];
        foreach (self::FIELDS as $field => $column) {
            if (in_array($field, $fields, true)) {
                $columns[ $field ] = $column;
            }
        }

        $where  = [];
        $params = [];
        $where[] = 'post_type IN (' . implode(', ', array_fill(0, count($post_types), '%s')) . ')';
        $params  = array_merge($params, $post_types);
        $where[] = 'post_status IN (' . implode(', ', array_fill(0, count($statuses), '%s')) . ')';
        $params  = array_merge($params, $statuses);
        if ([] !== $post_ids) {
            $where[] = 'ID IN (' . implode(', ', array_fill(0, count($post_ids), '%d')) . ')';
            $params  = array_merge($params, $post_ids);
        }
        // On resume the replacement may still match. Exclude completed posts
        // before scanning so they consume neither the match nor the time budget.
        // Only posts this same replacement changed count as completed: the
        // session is often a chat's (#1255), and another replacement in it is
        // a new pass over every post it matches (#693).
        if (null !== $session_id) {
            $where[] = "ID NOT IN (SELECT object_id FROM %i WHERE session_id = %s AND tool_name = 'find-replace-content' AND object_type = 'post' AND args_hash = %s AND rolled_back_at IS NULL AND after_hash IS NOT NULL)";
            $params[] = Snapshot_Store::table_name();
            $params[] = $session_id;
            $params[] = hash('sha256', (string) wp_json_encode($this->replacement()));
        }
        // A plain search with no meta in scope can be narrowed in SQL. The
        // prefilter only has to be a superset; the PCRE decides.
        if (! $this->regex && [] === $meta_keys && [] !== $columns) {
            $needle = '%' . $wpdb->esc_like($case ? $search : mb_strtolower($search)) . '%';
            $likes  = [];
            foreach ($columns as $column) {
                $likes[]  = $case ? "`{$column}` LIKE %s" : "LOWER(`{$column}`) LIKE %s";
                $params[] = $needle;
            }
            $where[] = '(' . implode(' OR ', $likes) . ')';
        }
        $where_sql = implode(' AND ', $where);

        $plans     = [];
        $skipped   = [];
        $total     = 0;
        $scanned   = 0;
        $truncated = false;
        $reason    = null;
        $last      = 0;
        $bytes     = 0;
        $budget    = $this->byte_budget();
        $deadline  = microtime(true) + $this->time_budget('scan');

        while (! $truncated) {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where_sql holds only placeholders and column names from the FIELDS const map.
            $sql = "SELECT ID, post_type, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID > %d AND {$where_sql} ORDER BY ID ASC LIMIT %d";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- a batched site-wide scan must read the live rows; every value is bound by prepare().
            $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge([$last], $params, [self::BATCH_SIZE])), ARRAY_A);
            if (empty($rows)) {
                break;
            }

            $meta_rows = $this->meta_rows(array_map(static fn (array $r): int => (int) $r['ID'], $rows), $meta_keys);

            foreach ($rows as $row) {
                // Checked before each post after the first, so a scan that
                // reaches its last post in time is never reported truncated.
                if (0 < $scanned && microtime(true) >= $deadline) {
                    $truncated = true;
                    $reason    = 'time';
                    break;
                }
                $post_id = (int) $row['ID'];
                $last    = $post_id;
                $scanned++;

                $plan = $this->plan_post($row, $columns, $meta_rows[ $post_id ] ?? [], $skipped);
                if (null === $plan) {
                    continue;
                }

                $bytes += $this->plan_bytes($plan['writes']);
                if ($bytes > $budget) {
                    // The plan that crosses the budget is not kept.
                    $truncated = true;
                    $reason    = 'bytes';
                    break;
                }

                $plans[ $post_id ] = $plan;
                $total            += $plan['report']['count'];
                if ($total > $max_matches) {
                    $truncated = true;
                    $reason    = 'max_matches';
                    break;
                }
            }
            unset($rows, $meta_rows);
        }

        return [
            'scanned'   => $scanned,
            'total'     => $total,
            'truncated' => $truncated,
            'reason'    => $reason,
            'plans'     => $plans,
            'skipped'   => $skipped,
        ];
    }

    /**
     * Raw meta rows (serialized strings as stored) for a batch of posts.
     *
     * @param array<int, int>    $post_ids
     * @param array<int, string> $keys
     * @return array<int, array<int, array{id: int, key: string, value: string}>>
     */
    private function meta_rows(array $post_ids, array $keys): array
    {
        if ([] === $keys || [] === $post_ids) {
            return [];
        }

        global $wpdb;
        $sql = sprintf(
            "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (%s) AND meta_key IN (%s) ORDER BY meta_id ASC",
            implode(', ', array_fill(0, count($post_ids), '%d')),
            implode(', ', array_fill(0, count($keys), '%s'))
        );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- raw stored values are required so serialized lengths are handled exactly; every value is bound by prepare().
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge($post_ids, $keys)), ARRAY_A);

        $out = [];
        foreach ((array) $rows as $r) {
            $out[ (int) $r['post_id'] ][] = [
                'id'    => (int) $r['meta_id'],
                'key'   => (string) $r['meta_key'],
                'value' => (string) $r['meta_value'],
            ];
        }
        return $out;
    }

    /**
     * Plan the replacement for one post, or null when nothing matched.
     *
     * @param array<string, string> $row
     * @param array<string, string> $columns
     * @param array<int, array{id: int, key: string, value: string}> $meta
     * @param array<int, array{post_id: int, field: string, reason: string, builder?: string}> $skipped
     * @return array{report: array<string, mixed>, writes: array<string, mixed>}|null
     */
    private function plan_post(array $row, array $columns, array $meta, array &$skipped): ?array
    {
        $post_id  = (int) $row['ID'];
        $counts   = [];
        $snippets = [];
        $writes   = ['post' => [], 'meta' => []];
        $builder  = null;

        foreach ($columns as $field => $column) {
            if ('content' === $field) {
                // A theme layout's code is neither shown nor changed (#893).
                $post = get_post($post_id);
                $code = $post instanceof \WP_Post ? Code_Posts::content_note($post) : null;
                if (null !== $code) {
                    $skipped[] = $this->skip($post_id, $field, $code);
                    continue;
                }
            }
            $original = (string) $row[ $column ];
            [$new, $count] = $this->replace_text($original, $snippets);
            if (0 === $count) {
                continue;
            }
            $counts[ $field ] = $count;

            if ('content' === $field) {
                $builder = $builder ?? $this->builder($post_id);
                if (! in_array($builder, self::CONTENT_EDITORS, true) && ! in_array($builder, self::SHORTCODE_BUILDERS, true)) {
                    $skipped[] = $this->skip($post_id, $field, sprintf(
                        'The %s builder renders this page from its own data and overwrites or ignores post_content, so a replacement here would be lost; nothing was changed. Edit the page with the builder tools (update-builder-content).',
                        self::BUILDER_NAMES[ $builder ] ?? $builder
                    ), $builder);
                    continue;
                }
                if (! $this->block_attributes_intact($original, $new)) {
                    $skipped[] = $this->skip($post_id, $field, 'The replacement would break block attribute JSON.');
                    continue;
                }
                if (in_array($builder, self::SHORTCODE_BUILDERS, true) && ! $this->shortcodes_intact($original, $new)) {
                    $skipped[] = $this->skip($post_id, $field, 'The replacement would change this page\'s shortcode structure (a tag added or removed, an attribute renamed, or a quote or ] inside an attribute value), which the builder would misread; nothing was changed.', $builder);
                    continue;
                }
            }
            $writes['post'][ $column ] = ['from' => $original, 'to' => $new];
        }

        foreach ($meta as $m) {
            $label = 'meta:' . $m['key'];
            $plan  = $this->plan_meta($m['value'], $snippets);
            if (0 === $plan['count']) {
                continue;
            }
            $counts[ $label ] = ($counts[ $label ] ?? 0) + $plan['count'];
            $refusal          = Meta_Write_Policy::refusal($m['key'], $row['post_type'], $post_id);
            if (null !== $refusal) {
                $skipped[] = $this->skip($post_id, $label, $refusal->get_error_message());
                continue;
            }
            if (null !== $plan['skip']) {
                $skipped[] = $this->skip($post_id, $label, $plan['skip']);
                continue;
            }
            // The row is written raw, and a value that is serialized data is
            // unserialized when it is read.
            $refusal = $this->kses->serialized_refusal($m['value'], $plan['to'], 'replacement');
            if (null !== $refusal) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Post_Write_Refused escapes the message it is given.
                throw new Post_Write_Refused($refusal);
            }
            $writes['meta'][ $m['id'] ] = ['from' => $m['value'], 'to' => $plan['to']];
        }

        if ([] === $counts) {
            return null;
        }

        if ([] === $writes['post'] && [] === $writes['meta']) {
            $writes = [];
        }

        return [
            'report' => [
                'post_id'   => $post_id,
                'post_type' => (string) $row['post_type'],
                'title'     => (string) $row['post_title'],
                'count'     => array_sum($counts),
                'fields'    => $counts,
                'snippets'  => $snippets,
            ],
            'writes' => $writes,
        ];
    }

    /**
     * @param array<int, string> $snippets
     * @return array{count: int, to: string, skip: ?string}
     */
    private function plan_meta(string $value, array &$snippets): array
    {
        if (is_serialized($value)) {
            $rewriter = new Url_Rewriter();
            $count    = 0;
            $to       = $rewriter->transform(
                $value,
                function (string $leaf) use (&$count, &$snippets): string {
                    [$new, $n] = $this->replace_text($leaf, $snippets);
                    $count    += $n;
                    return $new;
                },
                false
            );
            if (0 < $count) {
                return ['count' => $count, 'to' => (string) $to, 'skip' => null];
            }
            // The walk found nothing, but the text might still match inside
            // a value the rewriter declined to decode. Report that.
            $scratch = [];
            [, $raw] = $this->replace_text($value, $scratch);
            if (0 === $raw) {
                return ['count' => 0, 'to' => $value, 'skip' => null];
            }
            $reason = $rewriter->would_rewrite(maybe_unserialize($value))
                ? 'Serialized value does not decode; left untouched.'
                : 'Serialized value holds an object; left untouched rather than risk corrupting it.';
            return ['count' => $raw, 'to' => $value, 'skip' => $reason];
        }

        [$to, $count] = $this->replace_text($value, $snippets);
        if (0 === $count) {
            return ['count' => 0, 'to' => $value, 'skip' => null];
        }
        if ($this->is_json($value) && ! $this->is_json($to)) {
            return ['count' => $count, 'to' => $value, 'skip' => 'The replacement would make this JSON value invalid.'];
        }
        return ['count' => $count, 'to' => $to, 'skip' => null];
    }

    /**
     * Replace every match in one string, collecting context snippets.
     *
     * With $keep, matches that touch one of its ranges stay as they are and
     * are counted apart.
     *
     * @param array<int, string> $snippets
     * @return array{0: string, 1: int, 2: int} the new text, matches replaced, matches kept
     */
    private function replace_text(string $text, array &$snippets, ?Markup_Ranges $keep = null): array
    {
        if ('' === $text) {
            return [$text, 0, 0];
        }

        $pattern = $this->pattern;
        if (! preg_match('//u', $text)) {
            // Not valid UTF-8: the u modifier would reject the whole
            // subject, so fall back to byte matching for this one value.
            $pattern = (string) preg_replace('/\x01u([i]?)$/', "\x01$1", $pattern);
        }

        $count = preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE);
        if (false === $count || PREG_NO_ERROR !== preg_last_error()) {
            throw new \RuntimeException('The search pattern failed while scanning (' . esc_html(preg_last_error_msg()) . '); nothing was written. Simplify the pattern or narrow the scope.');
        }
        if (0 === $count) {
            return [$text, 0, 0];
        }

        $kept = [];
        foreach ($found[0] as [$match, $offset]) {
            if (null !== $keep && $keep->overlap($offset, strlen($match))) {
                $kept[ $offset ] = true;
                continue;
            }
            if (count($snippets) >= self::SNIPPETS_MAX) {
                continue;
            }
            $start      = max(0, $offset - self::SNIPPET_PAD);
            $length     = strlen($match) + ($offset - $start) + self::SNIPPET_PAD;
            $snippet    = substr($text, $start, $length);
            $snippets[] = function_exists('mb_scrub') ? mb_scrub($snippet, 'UTF-8') : $snippet;
        }

        if ([] !== $kept) {
            $new = '';
            $at  = 0;
            preg_match_all($pattern, $text, $sets, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            foreach ($sets as $set) {
                [$match, $offset] = $set[0];
                $new             .= substr($text, $at, $offset - $at) . (isset($kept[ $offset ]) ? $match : $this->replacement_for(array_column($set, 0)));
                $at               = $offset + strlen($match);
            }
            $new .= substr($text, $at);
        } elseif ($this->regex) {
            $new = preg_replace($pattern, $this->replace, $text);
        } else {
            $literal = $this->replace;
            $new     = preg_replace_callback($pattern, static fn (): string => $literal, $text);
        }
        if (null === $new) {
            throw new \RuntimeException('The search pattern failed while replacing; nothing was written.');
        }

        return [$new, $count - count($kept), count($kept)];
    }

    /**
     * What preg_replace() would put in place of one match.
     *
     * @param list<string> $groups The match and its groups.
     */
    private function replacement_for(array $groups): string
    {
        if (! $this->regex) {
            return $this->replace;
        }

        return (string) preg_replace_callback(
            '/\\\\([\\\\$])|(?:\\\\|\$)(\d{1,2})|\$\{(\d{1,2})\}/',
            static fn (array $ref): string => '' !== $ref[1] ? $ref[1] : ($groups[ (int) ($ref[3] ?? $ref[2]) ] ?? ''),
            $this->replace
        );
    }

    private function is_json(string $value): bool
    {
        $trim = ltrim($value);
        if ('' === $trim || ('{' !== $trim[0] && '[' !== $trim[0])) {
            return false;
        }
        json_decode($value);
        return JSON_ERROR_NONE === json_last_error();
    }

    /**
     * Whether every block comment attribute object that decoded before the
     * replacement still decodes after it.
     */
    private function block_attributes_intact(string $before, string $after): bool
    {
        if (false === strpos($before, '<!-- wp:')) {
            return true;
        }
        $re = '/<!--\s+wp:[a-z0-9_\/-]+\s+(\{.*?\})\s+\/?-->/s';
        preg_match_all($re, $before, $old);
        preg_match_all($re, $after, $new);
        if (count($old[1]) !== count($new[1])) {
            return false;
        }
        foreach ($new[1] as $i => $json) {
            if (null !== json_decode($old[1][ $i ], true) && null === json_decode($json, true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Which builder authored the post, as Builder_Detector answers. The
     * detection loads the post's whole meta; a scan of many posts drops it
     * again unless it was cached before, so builder layouts do not pile up.
     */
    private function builder(int $post_id): string
    {
        $cached  = false !== wp_cache_get($post_id, 'post_meta');
        $builder = Builder_Detector::detect($post_id);
        if (! $cached) {
            wp_cache_delete($post_id, 'post_meta');
        }
        return $builder;
    }

    /**
     * Whether a shortcode builder would read the replaced content the same
     * way: every tag kept in order with its attribute names, and the same
     * number of quotes in each tag, so no value gained or lost a delimiter.
     */
    private function shortcodes_intact(string $before, string $after): bool
    {
        return $this->shortcode_signature($before) === $this->shortcode_signature($after);
    }

    /** @return list<string> */
    private function shortcode_signature(string $content): array
    {
        if (false === strpos($content, '[')) {
            return [];
        }
        preg_match_all(self::SHORTCODE_TAG, $content, $tags, PREG_SET_ORDER);
        $out = [];
        foreach ($tags as $tag) {
            $atts  = '' === trim($tag[3]) ? [] : shortcode_parse_atts($tag[3]);
            $out[] = $tag[1] . $tag[2]
                . '|' . implode(',', array_keys($atts))
                . '|' . substr_count($tag[3], '"') . '|' . substr_count($tag[3], "'");
        }
        return $out;
    }

    /** @param array<string, mixed> $writes */
    private function plan_bytes(array $writes): int
    {
        $bytes = 0;
        foreach (['post', 'meta'] as $kind) {
            $rows = $writes[ $kind ] ?? [];
            foreach (is_array($rows) ? $rows : [] as $w) {
                foreach (['from', 'to'] as $side) {
                    $copy   = is_array($w) ? ($w[ $side ] ?? '') : '';
                    $bytes += is_string($copy) ? strlen($copy) : 0;
                }
            }
        }
        return $bytes;
    }

    /** MAX_PLAN_BYTES, or less when a site filters it down; never more. */
    private function byte_budget(): int
    {
        $filtered = apply_filters('wpmcp_find_replace_max_bytes', self::MAX_PLAN_BYTES);
        return is_numeric($filtered) ? max(0, min(self::MAX_PLAN_BYTES, (int) $filtered)) : self::MAX_PLAN_BYTES;
    }

    /** Seconds the scan or the apply may run: half of max_execution_time, or 30. */
    private function time_budget(string $phase): float
    {
        $limit    = (int) ini_get('max_execution_time');
        $default  = $limit > 0 ? $limit / 2 : (float) self::DEFAULT_TIME_BUDGET;
        $filtered = apply_filters('wpmcp_find_replace_time_budget', $default, $phase);
        return is_numeric($filtered) ? max(0.0, (float) $filtered) : $default;
    }

    /** @return array{post_id: int, field: string, reason: string, builder?: string} */
    private function skip(int $post_id, string $field, string $reason, ?string $builder = null): array
    {
        $out = ['post_id' => $post_id, 'field' => $field, 'reason' => $reason];
        if (null !== $builder) {
            $out['builder'] = $builder;
        }
        return $out;
    }

    /**
     * The caller's session_id, when one is given: the pass records under it
     * and so joins that chat's session. Null asks for a new one. A session
     * another user started is refused here, before anything is written, since
     * Snapshot_Store would refuse every write of the pass into it.
     *
     * @param array<mixed> $args
     * @throws Mutation_Failed When the session belongs to another user.
     */
    private function joins_session(array $args): ?string
    {
        $session = Session_Id::given($args);
        if (null === $session) {
            return null;
        }
        Snapshot_Store::assert_session_writable($session);
        return $session;
    }

    private function assert_can_apply(array $scan, bool $confirm, int $max_matches): void
    {
        if ('bytes' === $scan['reason']) {
            throw new \InvalidArgumentException(sprintf(
                'The planned changes exceed the %s byte budget of one pass; a partial pass is not applied. Narrow the scope (post_ids, post_types, statuses or fields).',
                esc_html((string) $this->byte_budget())
            ));
        }
        if ('time' === $scan['reason']) {
            throw new \InvalidArgumentException(
                'The scan ran out of its time budget before it reached every post; a partial pass is not applied. Narrow the scope (post_ids, post_types, statuses or fields).'
            );
        }
        if ($scan['truncated']) {
            throw new \InvalidArgumentException(sprintf(
                'More than %d matches (max_matches); a partial pass is not applied. Narrow the scope or raise max_matches.',
                (int) $max_matches
            ));
        }

        $to_write = count(array_filter($scan['plans'], static fn (array $p): bool => [] !== $p['writes']));

        if ($to_write > self::CONFIRM_THRESHOLD && ! $confirm) {
            throw new \WPMCP\MCP\Confirmation_Required(sprintf(
                'This pass would change %d posts; applying more than %d requires confirm:true. Review the dry run first.',
                (int) $to_write,
                (int) self::CONFIRM_THRESHOLD
            ));
        }
    }

    /**
     * What makes two calls the same pass: the search, the replacement and how
     * the search matches. Recorded as each undo point's args (Safe_Mutation
     * stores only its hash), so a rerun with the session_id, confirm or a
     * different scope still recognises the posts it already changed (#693).
     *
     * @return array{tool: string, search: string, replace: string, regex: bool}
     */
    private function replacement(): array
    {
        return ['tool' => 'find-replace-content', 'search' => $this->pattern, 'replace' => $this->replace, 'regex' => $this->regex];
    }

    /**
     * Whether any part of a failed write is in the database.
     *
     * @param array{post: array<string, array{from: string, to: string}>, meta: array<int, array{from: string, to: string}>} $writes
     */
    private function write_stands(int $post_id, array $writes): bool
    {
        /** @var \wpdb $wpdb */
        global $wpdb;

        clean_post_cache($post_id);
        $stored = get_post($post_id, ARRAY_A);
        foreach ($writes['post'] as $column => $w) {
            if (is_array($stored) && $w['to'] !== $w['from'] && ($stored[ $column ] ?? null) === $w['to']) {
                return true;
            }
        }
        foreach ($writes['meta'] as $meta_id => $w) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the raw stored bytes decide.
            if ($w['to'] !== $w['from'] && $wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE meta_id = %d', $wpdb->postmeta, $meta_id)) === $w['to']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Write one post's planned changes under its own snapshot.
     *
     * @param array{post: array<string, array{from: string, to: string}>, meta: array<int, array{from: string, to: string}>} $writes
     * @return array{operation_id?: string, error?: string}
     */
    private function apply_post(int $post_id, array $writes, string $session_id): array
    {
        global $wpdb;

        if (isset($writes['post']['post_content'])) {
            // Reported per post before the snapshot when kses would rewrite
            // the replaced content (#1243).
            $refusal = $this->kses->content_refusal($post_id, $writes['post']['post_content']['to'], $this->kses->subject((string) get_post_type($post_id)));
            if (null !== $refusal) {
                return ['error' => $refusal->get_error_message()];
            }
        }

        $operation_id = wp_generate_uuid4();
        try {
            Safe_Mutation::run(
                [
                    'object_type'  => 'post',
                    'object_id'    => $post_id,
                    'session_id'   => $session_id,
                    'tool_name'    => 'find-replace-content',
                    'args'         => $this->replacement(),
                    'operation_id' => $operation_id,
                ],
                function () use ($post_id, $writes, $wpdb): bool {
                    // Refuse if anything changed since the scan: the plan
                    // was computed from those exact bytes.
                    clean_post_cache($post_id);
                    $current = get_post($post_id, ARRAY_A);
                    foreach ($writes['post'] as $column => $w) {
                        if (! $current || (string) $current[ $column ] !== $w['from']) {
                            throw new Mutation_Failed('The post changed after it was scanned; run the pass again.');
                        }
                    }
                    foreach ($writes['meta'] as $meta_id => $w) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compares the raw stored bytes the plan was built from.
                        $raw = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $meta_id));
                        if ((string) $raw !== $w['from']) {
                            throw new Mutation_Failed('Post meta changed after it was scanned; run the pass again.');
                        }
                    }

                    if ([] !== $writes['post']) {
                        $postarr = ['ID' => $post_id];
                        foreach ($writes['post'] as $column => $w) {
                            $postarr[ $column ] = $w['to'];
                        }
                        // wp_update_post() expects slashed input; without
                        // this every backslash in the content is stripped.
                        // Only the columns with a replacement are filtered.
                        $result = Save_Filters::update_post(wp_slash($postarr), true);
                        if (is_wp_error($result)) {
                            throw new Mutation_Failed(esc_html($result->get_error_message()));
                        }
                    }

                    foreach ($writes['meta'] as $meta_id => $w) {
                        // Written raw by meta_id: the new value is already
                        // in its stored form (reserialized with correct
                        // lengths), and update_post_meta() would serialize a
                        // serialized string a second time.
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above; keyed by the meta_id primary key, and the post_meta cache is cleared right after.
                        if (false === $wpdb->update($wpdb->postmeta, ['meta_value' => $w['to']], ['meta_id' => $meta_id])) {
                            throw new Mutation_Failed('A post meta row could not be written.');
                        }
                    }
                    if ([] !== $writes['meta']) {
                        wp_cache_delete($post_id, 'post_meta');
                    }

                    return true;
                },
                function () use ($post_id, $writes, $wpdb): bool {
                    clean_post_cache($post_id);
                    $stored = get_post($post_id, ARRAY_A);
                    foreach ($writes['post'] as $column => $w) {
                        if (! $stored || (string) $stored[ $column ] !== $w['to']) {
                            return false;
                        }
                    }
                    foreach ($writes['meta'] as $meta_id => $w) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- verifies the raw bytes just written.
                        $raw = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $meta_id));
                        if ((string) $raw !== $w['to']) {
                            return false;
                        }
                    }
                    return true;
                }
            );
        } catch (Mutation_Failed $e) {
            if ($this->write_stands($post_id, $writes) && null !== Snapshot_Store::id_for_operation($operation_id)) {
                return ['error' => $e->getMessage() . ' Part of the change is stored; undo it with this operation_id.', 'operation_id' => $operation_id];
            }
            // The undo point describes a write that did not stand; leaving
            // it restorable would let a later rollback clobber newer edits.
            Snapshot_Store::delete_operation($operation_id);
            $message = 'Verification failed; change rolled back.' === $e->getMessage()
                ? 'Content filters altered the result on save, so the change was rolled back.'
                : $e->getMessage();
            return ['error' => $message];
        }

        return ['operation_id' => $operation_id];
    }
}
