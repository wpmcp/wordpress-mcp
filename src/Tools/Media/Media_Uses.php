<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Where the site uses an attachment. find-unused-media lists what has no use,
 * and the undo of an import keeps a file that has one (wpmcp-pro#1186).
 *
 * The costly mistake is to miss a use, because the file is then deleted. So
 * everything that looks like a reference counts as one (Find_Unused_Media
 * lists the forms and places), and a search that fails or runs out of time
 * throws: no answer is never "not used".
 *
 * The full check of one file is some thirty patterns on every row of five
 * tables. So mentions() first reads each table once, for all the files
 * together, with one expression that only asks whether a row names one of
 * them at all; the full check then reads just those rows.
 *
 * @phpstan-type Mentions array{posts: list<int>|null, postmeta: list<int>|null, termmeta: list<int>|null, options: list<int>|null, usermeta: list<int>|null}
 */
final class Media_Uses
{
    /** Post meta that records an attachment's own file data, not a use of it. */
    private const IGNORED_META_KEYS = [
        '_wp_attached_file',
        '_wp_attachment_metadata',
        '_wp_attachment_backup_sizes',
        '_edit_lock',
        '_edit_last',
    ];

    /** WPMCP's own logs and job lists: they name files it worked on, and show none. */
    private const IGNORED_OPTIONS = [
        'wpmcp_request_log',
        'wpmcp_db_write_audit_log',
        'wpmcp_fs_write_audit_log',
        'wpmcp_broken_link_scans',
        'wpmcp_optimize_media_jobs',
        'wpmcp_backup_jobs',
        'wpmcp_cli_jobs',
    ];

    /** More rows than this that name one of the files are not listed: the table is then read in full for each. */
    private const MENTIONS_MAX = 5000;

    /** @param float|null $deadline The microtime() at which the search gives up; null for none. */
    public function __construct(private readonly \wpdb $db, private readonly ?float $deadline = null)
    {
    }

    /**
     * The rows that name any of these files, by table: null for a table with too many to list.
     *
     * @param non-empty-list<int> $ids
     * @return Mentions
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function mentions(array $ids): array
    {
        $names = [];
        foreach ($ids as $id) {
            foreach ($this->path_stems($id) as $stem) {
                $names[] = (string) preg_replace('/[^\w\x80-\xFF]/', '\\\\$0', wp_basename($stem));
            }
        }
        // No word boundaries around the ids: they made MariaDB some twenty
        // times slower, and first() tells 12 from 123 anyway.
        $any = implode('|', $ids) . ([] === $names ? '' : '|/(' . implode('|', array_unique($names)) . ')[.-]');

        return [
            'posts'    => $this->list("SELECT ID FROM {$this->db->posts} WHERE post_type <> 'revision' AND post_content REGEXP %s", [ $any ]),
            'postmeta' => $this->list("SELECT pm.meta_id FROM {$this->db->postmeta} pm INNER JOIN {$this->db->posts} p ON p.ID = pm.post_id WHERE p.post_type <> 'revision' AND pm.meta_key NOT IN (" . self::marks(self::IGNORED_META_KEYS, '%s') . ') AND pm.meta_value REGEXP %s', [ ...self::IGNORED_META_KEYS, $any ]),
            'termmeta' => $this->list("SELECT meta_id FROM {$this->db->termmeta} WHERE meta_value REGEXP %s", [ $any ]),
            'options'  => $this->list("SELECT option_id FROM {$this->db->options} WHERE option_value REGEXP %s", [ $any ]),
            'usermeta' => $this->list("SELECT umeta_id FROM {$this->db->usermeta} WHERE meta_value REGEXP %s", [ $any ]),
        ];
    }

    /**
     * The first use found anywhere, in words, or null when there is none.
     *
     * @param list<int>     $except   Posts whose uses do not count.
     * @param Mentions|null $mentions mentions() of a list with this file in it; asked here when null.
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function first(int $id, array $except = [], ?array $mentions = null): ?string
    {
        if (isset($this->site_logo_icon_ids()[ $id ])) {
            return 'the site logo or icon';
        }
        $skip     = [ $id, ...$except ];
        $featured = $this->find(
            "SELECT pm.post_id FROM {$this->db->postmeta} pm INNER JOIN {$this->db->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_thumbnail_id' AND pm.meta_value = %s AND p.post_type <> 'revision' AND pm.post_id NOT IN (" . self::marks($skip, '%d') . ') LIMIT 1',
            [ (string) $id, ...$skip ]
        );
        if (null !== $featured) {
            return sprintf('post %d, as its featured image', (int) $featured);
        }
        $stems = $this->path_stems($id);

        $mentions ??= $this->mentions([ $id ]);

        return $this->reference($id, $stems, $except, $mentions) ?? $this->user_reference($id, $stems, $mentions['usermeta']);
    }

    /** @return array<int, true> */
    public function site_logo_icon_ids(): array
    {
        $ids = [];
        // The raw theme mod: when site_logo is set, core filters
        // get_theme_mod('custom_logo') to return it instead, which would hide
        // a classic logo set separately.
        $theme = get_option('stylesheet');
        $mods  = get_option('theme_mods_' . (is_string($theme) ? $theme : ''));
        $logo  = is_array($mods) ? ($mods['custom_logo'] ?? null) : null;
        foreach ([ get_option('site_icon'), $logo, get_theme_mod('custom_logo'), get_option('site_logo') ] as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $ids[ (int) $value ] = true;
            }
        }

        return $ids;
    }

    /**
     * Upload-relative path stems ("2024/01/photo") that every URL of the
     * attachment starts with: the original, its -scaled copy and each size
     * variant ("photo-300x200.jpg") alike.
     *
     * @return list<string>
     */
    public function path_stems(int $id): array
    {
        $file = get_post_meta($id, '_wp_attached_file', true);
        if (! is_string($file) || '' === $file) {
            return [];
        }
        if ('/' === $file[0] || str_contains($file, '://') || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $file)) {
            $file = wp_basename($file);
        }

        $dir   = dirname($file);
        $dir   = '.' === $dir ? '' : trailingslashit($dir);
        $names = [ wp_basename($file) ];
        $meta  = wp_get_attachment_metadata($id);
        if (is_array($meta) && is_string($meta['original_image'] ?? null)) {
            $names[] = wp_basename($meta['original_image']);
        }

        $stems = [];
        foreach ($names as $name) {
            $stem = (string) preg_replace('/-scaled$/', '', (string) preg_replace('/\.[^.\/]+$/', '', $name));
            if ('' !== $stem) {
                $stems[] = $dir . $stem;
            }
        }

        return array_values(array_unique($stems));
    }

    /**
     * The first use in content, post meta, term meta or options, in words, or null.
     *
     * @param list<string>  $stems    path_stems() of the attachment.
     * @param list<int>     $except   Posts whose uses do not count.
     * @param Mentions|null $mentions The rows to look at; null for all.
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function reference(int $id, array $stems, array $except = [], ?array $mentions = null): ?string
    {
        $n       = (string) $id;
        $skip    = [ $id, ...$except ];
        $skipped = self::marks($skip, '%d');
        // Every pattern below contains the id or the file name, so a row
        // with neither is passed over after these few, not after all of them.
        $quick = $this->likes([ $n, ...array_map('wp_basename', $stems) ]);

        $content = $this->content_patterns($n, $stems);
        $found   = $this->find(
            "SELECT ID FROM {$this->db->posts} WHERE " . self::among('ID', $mentions['posts'] ?? null) . "ID NOT IN ({$skipped}) AND post_type <> 'revision' AND (" . self::any('post_content', $quick) . ') AND (' . self::any('post_content', $content) . ') LIMIT 1',
            [ ...$skip, ...$quick, ...$content ]
        );
        if (null !== $found) {
            return sprintf('the content of post %d', (int) $found);
        }

        $meta    = $this->data_patterns($n, $stems);
        $gallery = [ $n . ',%', '%,' . $n, '%,' . $n . ',%' ];
        $found   = $this->find(
            "SELECT pm.post_id FROM {$this->db->postmeta} pm INNER JOIN {$this->db->posts} p ON p.ID = pm.post_id WHERE " . self::among('pm.meta_id', $mentions['postmeta'] ?? null) . "pm.post_id NOT IN ({$skipped}) AND p.post_type <> 'revision' AND pm.meta_key NOT IN (" . self::marks(self::IGNORED_META_KEYS, '%s') . ') AND (' . self::any('pm.meta_value', $quick) . ") AND (pm.meta_value = %s OR (pm.meta_key = '_product_image_gallery' AND (" . self::any('pm.meta_value', $gallery) . ')) OR ' . self::any('pm.meta_value', $meta) . ') LIMIT 1',
            [ ...$skip, ...self::IGNORED_META_KEYS, ...$quick, $n, ...$gallery, ...$meta ]
        );
        if (null !== $found) {
            return sprintf('the custom fields or builder data of post %d', (int) $found);
        }

        $found = $this->find(
            "SELECT term_id FROM {$this->db->termmeta} WHERE " . self::among('meta_id', $mentions['termmeta'] ?? null) . '(' . self::any('meta_value', $quick) . ') AND (meta_value = %s OR ' . self::any('meta_value', $meta) . ') LIMIT 1',
            [ ...$quick, $n, ...$meta ]
        );
        if (null !== $found) {
            return sprintf('the category or term %d', (int) $found);
        }

        $found = $this->find(
            "SELECT option_name FROM {$this->db->options} WHERE " . self::among('option_id', $mentions['options'] ?? null) . "option_name NOT LIKE %s AND option_name NOT LIKE %s AND option_name NOT IN (" . self::marks(self::IGNORED_OPTIONS, '%s') . ') AND (' . self::any('option_value', $quick) . ') AND (' . self::any('option_value', $meta) . ') LIMIT 1',
            [ $this->db->esc_like('_transient_') . '%', $this->db->esc_like('_site_transient_') . '%', ...self::IGNORED_OPTIONS, ...$quick, ...$meta ]
        );

        return null === $found ? null : 'the site settings or widgets';
    }

    /**
     * A profile picture: by URL anywhere in a user's meta, by id only in a
     * field named like a picture, since user meta is full of other numbers.
     *
     * @param list<string>   $stems
     * @param list<int>|null $among
     */
    private function user_reference(int $id, array $stems, ?array $among): ?string
    {
        $data  = $this->data_patterns((string) $id, $stems);
        $named = $this->likes([ 'avatar', 'image', 'photo', 'picture' ]);
        $url   = $this->url_patterns($stems);
        $found = $this->find(
            "SELECT user_id FROM {$this->db->usermeta} WHERE " . self::among('umeta_id', $among) . '(' . ([] === $url ? '' : self::any('meta_value', $url) . ' OR ') . '((' . self::any('meta_key', $named) . ') AND (meta_value = %s OR ' . self::any('meta_value', $data) . '))) LIMIT 1',
            [ ...$url, ...$named, (string) $id, ...$data ]
        );

        return null === $found ? null : 'a user profile';
    }

    /**
     * @param list<string> $stems
     * @return list<string>
     */
    private function content_patterns(string $n, array $stems): array
    {
        return [
            ...$this->likes([ 'wp-image-' . $n . '"', 'wp-image-' . $n . ' ', 'ids="' . $n . '"', 'ids="' . $n . ',', ...self::json_forms($n) ]),
            $this->like_after('ids="', ',' . $n . ','),
            $this->like_after('ids="', ',' . $n . '"'),
            ...$this->list_patterns($n),
            ...$this->url_patterns($stems),
        ];
    }

    /**
     * Stored settings: JSON ("id":5) and serialized (s:13:"attachment_id";i:5;
     * or a string value "5") forms of the id, and the URL.
     *
     * @param list<string> $stems
     * @return list<string>
     */
    private function data_patterns(string $n, array $stems): array
    {
        return [
            ...$this->likes([ ...self::json_forms($n), 'id";i:' . $n . ';', 'Id";i:' . $n . ';', 's:' . strlen($n) . ':"' . $n . '";' ]),
            ...$this->list_patterns($n),
            ...$this->url_patterns($stems),
        ];
    }

    /**
     * JSON ("id":5, "mediaId":"5", "ids":[4,5]) forms of an id.
     *
     * @return list<string>
     */
    private static function json_forms(string $n): array
    {
        $forms = [ 'ids":[' . $n . ',', 'ids":[' . $n . ']' ];
        foreach ([ 'id', 'Id' ] as $key) {
            array_push($forms, $key . '":' . $n . ',', $key . '":' . $n . '}', $key . '":' . $n . ']', $key . '":"' . $n . '"');
        }

        return $forms;
    }

    /** @return list<string> */
    private function list_patterns(string $n): array
    {
        return [ $this->like_after('ids":[', ',' . $n . ','), $this->like_after('ids":[', ',' . $n . ']') ];
    }

    /**
     * "/2024/01/photo." and "/2024/01/photo-", plain and with the escaped
     * slashes JSON builder data stores.
     *
     * @param list<string> $stems
     * @return list<string>
     */
    private function url_patterns(array $stems): array
    {
        $needles = [];
        foreach ($stems as $stem) {
            foreach ([ '.', '-' ] as $next) {
                $plain = '/' . $stem . $next;
                array_push($needles, $plain, str_replace('/', '\\/', $plain));
            }
        }

        return $this->likes($needles);
    }

    /**
     * @param list<string> $needles
     * @return list<string>
     */
    private function likes(array $needles): array
    {
        return array_map(fn (string $needle): string => '%' . $this->db->esc_like($needle) . '%', $needles);
    }

    /** A LIKE for $tail somewhere after $head, e.g. an id inside ids="...". */
    private function like_after(string $head, string $tail): string
    {
        return '%' . $this->db->esc_like($head) . '%' . $this->db->esc_like($tail) . '%';
    }

    /**
     * "column LIKE %s OR column LIKE %s", one for each pattern.
     *
     * @param literal-string $column
     * @param list<string>   $patterns
     * @return literal-string
     */
    private static function any(string $column, array $patterns): string
    {
        return implode(' OR ', array_fill(0, count($patterns), $column . ' LIKE %s'));
    }

    /**
     * "column IN (1, 2) AND ", or nothing when every row counts.
     *
     * @param list<int>|null $ids
     */
    private static function among(string $column, ?array $ids): string
    {
        return null === $ids ? '' : $column . ' IN (' . ([] === $ids ? '0' : implode(', ', $ids)) . ') AND ';
    }

    /**
     * @param array<mixed>   $values
     * @param literal-string $mark
     * @return literal-string
     */
    private static function marks(array $values, string $mark): string
    {
        return implode(', ', array_fill(0, count($values), $mark));
    }

    /**
     * The ids a query lists, or null for more than MENTIONS_MAX.
     *
     * @param list<int|string> $values
     * @return list<int>|null
     * @throws \RuntimeException When the database gave no answer.
     */
    private function list(string $sql, array $values): ?array
    {
        $ids = $this->column($sql . ' LIMIT ' . (self::MENTIONS_MAX + 1), $values);

        return count($ids) > self::MENTIONS_MAX ? null : array_map('intval', $ids);
    }

    /**
     * The value of a query for one row, or null when there is none.
     *
     * @param list<int|string> $values
     * @throws \RuntimeException When the database gave no answer.
     */
    private function find(string $sql, array $values): ?string
    {
        return $this->column($sql, $values)[0] ?? null;
    }

    /**
     * @param list<int|string> $values
     * @return list<string>
     * @throws \RuntimeException When the database gave no answer.
     */
    private function column(string $sql, array $values): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal SQL with one placeholder per value.
        // @phpstan-ignore argument.type (Row ids are written into it as integers by among(), so it is not one literal.)
        $query = (string) $this->db->prepare($sql, $values);
        if (null !== $this->deadline) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) {
                throw new \RuntimeException('The search for uses ran out of time.');
            }
            $query = $this->limited($query, $left);
        }
        $suppress = $this->db->suppress_errors(true);
        try {
            // query(), not get_col(): false says the search failed, where get_col() answers an empty list as for "no row".
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; what uses the file now must not be stale.
            $done = $this->db->query($query);
        } finally {
            $this->db->suppress_errors($suppress);
        }
        if (! is_int($done)) {
            throw new \RuntimeException('The search for uses failed or ran out of time.');
        }
        $values = [];
        foreach (0 === $done ? [] : (array) $this->db->last_result as $row) {
            $value = array_values(get_object_vars($row))[0] ?? null;
            if (is_scalar($value)) {
                $values[] = (string) $value;
            }
        }

        return $values;
    }

    /**
     * The SELECT with the time after which the database stops it: a
     * statement setting on MariaDB, an optimizer hint on MySQL, which any
     * other database reads as a comment.
     */
    private function limited(string $select, float $seconds): string
    {
        $server = $this->db->db_server_info();
        if (1 !== preg_match('/(\d+\.\d+\.\d+)-MariaDB/i', $server, $version)) {
            return (string) preg_replace('/^SELECT/', sprintf('SELECT /*+ MAX_EXECUTION_TIME(%d) */', max(1, (int) ($seconds * 1000))), $select);
        }

        return version_compare($version[1], '10.1.2', '>=') ? sprintf('SET STATEMENT max_statement_time=%F FOR ', $seconds) . $select : $select;
    }
}
