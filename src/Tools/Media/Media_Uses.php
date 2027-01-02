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
 * everything that could be a reference is answered, with whether it surely is
 * one (Media_Patterns has the forms, Media_Places the places), and a search
 * that fails or runs out of time throws: no answer is never "not used".
 *
 * The full check of one file is some thirty patterns on every row of ten
 * tables. So mentions() first reads each table once, for all the files
 * together, with one expression that only asks whether a row names one of
 * them at all; the full check then reads just those rows.
 *
 * @phpstan-type Mentions array<string, list<int>|null>
 */
final class Media_Uses
{
    /** More rows than this that name one of the files are not listed: the table is then read in full for each. */
    private const MENTIONS_MAX = 5000;

    /** A plain id under such a name is a picture ... */
    private const PICTURE_NAMES = [ '%image%', '%img%', '%icon%', '%logo%', '%thumb%', '%photo%', '%picture%', '%avatar%', '%gallery%', '%banner%', '%attachment%', '%media%', '%cover%', '%background%', '%video%', '%audio%' ];

    /** ... unless it is a measure of one. */
    private const MEASURE_NAMES = [ '%width%', '%height%', '%size%', '%quality%', '%count%', '%columns%', '%number%', '%position%', '%enabled%', '%ratio%', '%crop%' ];

    /** @var non-empty-array<string, Media_Place>|null */
    private ?array $places = null;

    /** @param float|null $deadline Time (as microtime(true) gives it) after which the search stops; null for no limit. */
    public function __construct(private readonly \wpdb $db, private readonly ?float $deadline = null)
    {
    }

    /**
     * The rows that name any of these files, by place: null for a place with too many to list.
     *
     * @param list<int>         $ids
     * @param list<string>|null $in  Places to read; null for all.
     * @return Mentions
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function mentions(array $ids, ?array $in = null): array
    {
        if ([] === $ids) {
            return [];
        }
        $any = Media_Patterns::mention($ids, array_merge(...array_map(fn (int $id): array => $this->path_stems($id), $ids)));
        $out = [];
        foreach ($this->places() as $name => $place) {
            if (null !== $in && ! in_array($name, $in, true)) {
                continue;
            }
            $rows         = $this->rows("SELECT {$place->key} FROM {$place->from} WHERE {$place->where} AND (" . self::any($place->columns, 'REGEXP', 1) . ') LIMIT ' . (self::MENTIONS_MAX + 1), array_fill(0, count($place->columns), $any));
            $out[ $name ] = count($rows) > self::MENTIONS_MAX ? null : array_map(static fn (array $row): int => (int) $row[0], $rows);
        }

        return $out;
    }

    /**
     * The first use found anywhere, a sure one before an unsure one, or null when there is none.
     *
     * @param list<int>     $except   Posts whose uses do not count.
     * @param Mentions|null $mentions mentions() of a list with this file in it; asked here when null.
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function first(int $id, array $except = [], ?array $mentions = null): ?Media_Use
    {
        if (isset($this->site_logo_icon_ids()[ $id ])) {
            return new Media_Use('the site logo or icon', true);
        }
        // A place with too many rows for the whole list of files is asked for this one.
        $mentions = null === $mentions ? $this->mentions([ $id ]) : [ ...$mentions, ...$this->mentions([ $id ], array_keys($mentions, null, true)) ];
        $patterns = new Media_Patterns($this->db, $id, $this->path_stems($id));
        $skip     = [ $id, ...$except ];
        foreach ([ true, false ] as $sure) {
            foreach ($this->places() as $name => $place) {
                if ([] === ($mentions[ $name ] ?? null)) {
                    continue;
                }
                $found = $this->in_place($place, $patterns, $sure, $skip, $mentions[ $name ] ?? null, $id);
                if (null !== $found) {
                    return $found;
                }
            }
        }

        return $this->shown_without_id($id, $except);
    }

    /**
     * @param list<int>      $skip  Posts whose rows do not count.
     * @param list<int>|null $among The rows to look at; null for all.
     */
    private function in_place(Media_Place $place, Media_Patterns $patterns, bool $sure, array $skip, ?array $among, int $id): ?Media_Use
    {
        [ $match, $values ] = $sure ? self::sure($place, $patterns) : self::possible($place, $patterns);
        $where              = $place->where;
        if (null !== $place->post) {
            $where .= " AND {$place->post} NOT IN (" . implode(', ', $skip) . ')';
        }
        if (null !== $among) {
            $where .= " AND {$place->key} IN (" . implode(', ', $among) . ')';
        } else {
            // Passes over the other rows after one pattern, not after all of them.
            $where .= ' AND (' . self::any($place->columns, 'REGEXP', 1) . ')';
            $any    = Media_Patterns::mention([ $id ], $this->path_stems($id));
            $values = [ ...array_fill(0, count($place->columns), $any), ...$values ];
        }
        $row = $this->rows("SELECT {$place->ref}, " . ($place->name ?? "''") . " FROM {$place->from} WHERE {$where} AND ({$match}) LIMIT 1", $values)[0] ?? null;

        return null === $row ? null : new Media_Use(self::words($place, (int) $row[0], $row[1] ?? ''), $sure);
    }

    /** @return array{string, list<string>} */
    private static function sure(Media_Place $place, Media_Patterns $patterns): array
    {
        if (null === $place->name) {
            $forms = $patterns->sure_in_content();

            return [ self::any($place->columns, 'LIKE', count($forms)), self::repeat($forms, count($place->columns)) ];
        }
        $forms = [ ...$patterns->sure_in_data(), ...$patterns->sure_in_content() ];
        $plain = $patterns->plain_ids();
        $sql   = self::any($place->columns, 'LIKE', count($forms))
            . ' OR ((' . self::any([ $place->name ], 'LIKE', count(self::PICTURE_NAMES)) . ') AND NOT (' . self::any([ $place->name ], 'LIKE', count(self::MEASURE_NAMES) + count($place->numbers)) . ') AND (' . self::any($place->columns, 'LIKE', count($plain)) . '))';

        return [ $sql, [ ...self::repeat($forms, count($place->columns)), ...self::PICTURE_NAMES, ...self::MEASURE_NAMES, ...$place->numbers, ...self::repeat($plain, count($place->columns)) ] ];
    }

    /** @return array{string, list<string>} */
    private static function possible(Media_Place $place, Media_Patterns $patterns): array
    {
        $count  = count($place->columns);
        $sql    = self::any($place->columns, 'REGEXP', 1);
        $values = array_fill(0, $count, $patterns->possible_id());
        if (null !== $place->name && [] !== $place->numbers) {
            $sql    = "({$sql}) AND NOT (" . self::any([ $place->name ], 'LIKE', count($place->numbers)) . ')';
            $values = [ ...$values, ...$place->numbers ];
        }
        $name = $patterns->possible_name();

        return null === $name ? [ $sql, $values ] : [ "({$sql}) OR " . self::any($place->columns, 'REGEXP', 1), [ ...$values, ...array_fill(0, $count, $name) ] ];
    }

    /**
     * Two uses that name neither the id nor the file: a gallery without ids
     * shows what is attached to its post, and a random header shows every
     * picture uploaded as one.
     *
     * @param list<int> $except
     */
    private function shown_without_id(int $id, array $except): ?Media_Use
    {
        $parent = (int) wp_get_post_parent_id($id);
        if ($parent > 0 && ! in_array($parent, $except, true)) {
            $tags = [ '%[gallery%', '%[playlist%', '%[audio%', '%[video%' ];
            if ([] !== $this->rows("SELECT ID FROM {$this->db->posts} WHERE ID = %d AND (" . self::any([ 'post_content', 'post_excerpt' ], 'LIKE', count($tags)) . ') LIMIT 1', [ $parent, ...$tags, ...$tags ])) {
                return new Media_Use(sprintf('a gallery or player in post %d, which shows the media attached to it', $parent), false);
            }
        }
        $theme = get_post_meta($id, '_wp_attachment_is_custom_header', true);
        $mods  = is_string($theme) && '' !== $theme ? get_option('theme_mods_' . $theme) : null;

        return is_array($mods) && 'random-uploaded-image' === ($mods['header_image'] ?? null) ? new Media_Use('the random header images of the theme', true) : null;
    }

    private static function words(Media_Place $place, int $ref, string $name): string
    {
        if ('_thumbnail_id' === $name) {
            return sprintf('post %d, as its featured image', $ref);
        }
        // The names of settings are for those who may see settings.
        if (str_ends_with($place->key, 'option_id') && current_user_can('manage_options')) {
            return sprintf('%s (%s)', $place->label, $name);
        }

        return str_contains($place->label, '%d') ? sprintf($place->label, $ref) : $place->label;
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
            // An edited picture is photo-e1700000000000.jpg; pages may still show photo-300x200.jpg.
            $stem = (string) preg_replace('/(-scaled|-e\d{9,})+$/', '', (string) preg_replace('/\.[^.\/]+$/', '', $name));
            if ('' !== $stem) {
                $stems[] = $dir . $stem;
            }
        }

        return array_values(array_unique($stems));
    }

    /**
     * @return non-empty-array<string, Media_Place>
     * @throws \RuntimeException When the list of tables cannot be read.
     */
    private function places(): array
    {
        return $this->places ??= Media_Places::all($this->db);
    }

    /**
     * "a LIKE %s OR a LIKE %s OR b LIKE %s OR b LIKE %s": $count patterns for each column.
     *
     * @param list<string> $columns
     */
    private static function any(array $columns, string $operator, int $count): string
    {
        return implode(' OR ', array_map(static fn (string $column): string => implode(' OR ', array_fill(0, $count, "{$column} {$operator} %s")), $columns));
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private static function repeat(array $values, int $times): array
    {
        return array_merge(...array_fill(0, max(1, $times), $values));
    }

    /**
     * @param list<int|string> $values
     * @return list<list<string>>
     * @throws \RuntimeException When the database gave no answer.
     */
    private function rows(string $sql, array $values): array
    {
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- literal SQL with one placeholder per value.
        // @phpstan-ignore argument.type (Built from Media_Places and integers, so it is not one literal.)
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
            // query(), not get_results(): false says the search failed, where get_results() answers an empty list as for "no row".
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- prepared above; what uses the file now must not be stale.
            $done = $this->db->query($query);
        } finally {
            $this->db->suppress_errors($suppress);
        }
        if (! is_int($done)) {
            throw new \RuntimeException('The search for uses failed or ran out of time.');
        }
        $rows = [];
        foreach (0 === $done ? [] : (array) $this->db->last_result as $row) {
            $rows[] = array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_values(get_object_vars($row)));
        }

        return $rows;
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
