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
 * Where the site uses attachments. find-unused-media lists what has no use,
 * and the undo of an import keeps a file that has one (wpmcp-pro#1186).
 *
 * The costly mistake is to miss a use, because the file is then deleted. So
 * everything that could be a reference is answered, with whether it surely is
 * one (Media_Matcher has the forms, Media_Places the places), and a search
 * that fails or runs out of time throws: no answer is never "not used".
 *
 * One pass over the tables serves a group of files. The database only picks
 * the rows: those with a short value that names one of the files, and all
 * with a long one. MySQL 8 gives up on a regular expression over a long
 * value (regexp_time_limit), so it is never asked to. The values of these
 * rows are then read in pieces, and PHP decides.
 *
 * @phpstan-type Row array{key: int, ref: int, post: int|null, name: string, bytes: int, signs: int}
 */
final class Media_Uses
{
    /** Bytes of a value the database searches itself. */
    private const SHORT = 8192;

    /** Rows listed at a time. */
    private const ROWS = 1000;

    /** Bytes of values read at a time, and the signs in a piece of one that is longer. */
    private const PIECE = 262144;

    /** Signs two pieces share, so that what the cut runs through is whole in one of them. */
    private const OVERLAP = 8192;

    /** Uses kept for one file; one with more is used. */
    private const MOST = 300;

    /** A plain id under such a name is a picture ... */
    private const PICTURE_NAMES = '/image|img|icon|logo|thumb|photo|picture|avatar|gallery|banner|attachment|media|cover|background|video|audio/i';

    /** ... unless it is a measure of one. */
    private const MEASURE_NAMES = '/width|height|size|quality|count|columns|number|position|enabled|ratio|crop/i';

    /** @var non-empty-array<string, Media_Place>|null */
    private ?array $places = null;

    /** @param float|null $deadline Time (as microtime(true) gives it) after which the search stops; null for no limit. */
    public function __construct(private readonly \wpdb $db, private readonly ?float $deadline = null)
    {
    }

    /**
     * The uses of these files in the database, for first().
     *
     * @param list<int> $ids
     * @param bool      $all Every use and not only the best, for a first() that leaves out posts.
     * @return array<int, list<Media_Use>> By attachment id, for those that have one.
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function search(array $ids, bool $all = false): array
    {
        $stems   = [];
        $parents = [];
        foreach ($ids as $id) {
            $stems[ $id ]   = $this->path_stems($id);
            $parents[ $id ] = (int) wp_get_post_parent_id($id);
        }
        if ([] === $stems) {
            return [];
        }
        $matcher = new Media_Matcher($stems, $parents);
        $rough   = $matcher->rough();
        $uses    = [];
        foreach ($this->places() as $place) {
            foreach ($place->columns as $column) {
                foreach ($this->rows_to_read($place, $column, $rough) as $rows) {
                    foreach ($this->texts($place, $column, $rows) as [ $row, $text ]) {
                        $numbers = ! self::is_number($place, $row['name']);
                        $picture = $numbers && 1 === preg_match(self::PICTURE_NAMES, $row['name']) && 1 !== preg_match(self::MEASURE_NAMES, $row['name']);
                        foreach ($matcher->read($text, $picture, $numbers) as $used => $sure) {
                            if ($row['post'] !== $used) {
                                $uses[ $used ] = self::add($uses[ $used ] ?? [], $sure, $place, $row, $all);
                            }
                        }
                    }
                }
            }
        }

        return array_map(static fn (array $of): array => array_values($of), $uses);
    }

    /**
     * The best use of a file, a sure one before an unsure one, or null when there is none.
     *
     * @param list<int>                        $except Posts whose uses do not count.
     * @param array<int, list<Media_Use>>|null $uses   search() of a list with this file in it (with $all when posts are left out); asked here when null.
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    public function first(int $id, array $except = [], ?array $uses = null): ?Media_Use
    {
        if (isset($this->site_logo_icon_ids()[ $id ])) {
            return new Media_Use('the site logo or icon', true);
        }
        $unsure = null;
        foreach (($uses ?? $this->search([ $id ], [] !== $except))[ $id ] ?? [] as $use) {
            // A page the same undo deleted since the search shows nothing any more.
            if (null !== $use->post && (in_array($use->post, $except, true) || null === get_post($use->post))) {
                continue;
            }
            if ($use->sure) {
                return $use;
            }
            $unsure ??= $use;
        }

        return $unsure ?? $this->shown_without_id($id, $except);
    }

    /**
     * @param array<string, Media_Use> $uses
     * @param Row                      $row
     * @return array<string, Media_Use>
     */
    private static function add(array $uses, bool $sure, Media_Place $place, array $row, bool $all): array
    {
        $kind = $sure ? 'sure' : 'unsure';
        $key  = $all ? $kind . ($row['post'] ?? '') : $kind;
        if (isset($uses[ $key ]) || isset($uses[ $kind . 'more' ]) || isset($uses['sure'])) {
            return $uses;
        }
        if (count($uses) >= 2 * self::MOST) {
            $uses[ $kind . 'more' ] = new Media_Use('very many places', $sure);
            return $uses;
        }
        $uses[ $key ] = new Media_Use(self::words($place, $row['ref'], $row['name']), $sure, $row['post']);

        return $uses;
    }

    /**
     * The rows whose value has to be read, some at a time.
     *
     * @return \Generator<list<Row>>
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    private function rows_to_read(Media_Place $place, string $column, string $rough): \Generator
    {
        // Named, since the key and the post can be one column.
        $fields = "{$place->key} AS row_key, {$place->ref} AS row_ref, " . ($place->post ?? '0') . ' AS row_post, ' . ($place->name ?? "''") . " AS row_name, LENGTH({$column}) AS bytes, CHAR_LENGTH({$column}) AS signs";
        $last   = 0;
        $pick   = true;
        do {
            // CASE, and not OR: the order in which a database takes the sides of OR is its own choice.
            $which = $pick ? "CASE WHEN {$column} IS NULL OR {$column} = '' THEN 0 WHEN LENGTH({$column}) > " . self::SHORT . " THEN 1 ELSE {$column} REGEXP %s END = 1" : "{$column} <> ''";
            try {
                $found = $this->rows("SELECT {$fields} FROM {$place->from} WHERE {$place->where} AND {$place->key} > %d AND {$which} ORDER BY {$place->key} LIMIT " . self::ROWS, $pick ? [ $last, $rough ] : [ $last ]);
            } catch (\RuntimeException $e) {
                if (! $pick || ! $this->has_time()) {
                    throw $e;
                }
                // The database refused the expression: read every row instead.
                $pick  = false;
                $found = null;
                continue;
            }
            $rows = [];
            foreach ($found as $row) {
                $rows[] = [ 'key' => (int) $row[0], 'ref' => (int) $row[1], 'post' => 0 === (int) $row[2] ? null : (int) $row[2], 'name' => $row[3], 'bytes' => (int) $row[4], 'signs' => (int) $row[5] ];
                $last   = (int) $row[0];
            }
            if ([] !== $rows) {
                yield $rows;
            }
        } while (null === $found || self::ROWS === count($found));
    }

    /**
     * The values of these rows; a very long one in pieces.
     *
     * @param list<Row> $rows
     * @return \Generator<array{Row, string}>
     * @throws \RuntimeException When the search failed or ran out of time.
     */
    private function texts(Media_Place $place, string $column, array $rows): \Generator
    {
        $together = [];
        $bytes    = 0;
        foreach ($rows as $row) {
            if ($row['bytes'] > self::PIECE) {
                yield from $this->pieces($place, $column, $row);
                continue;
            }
            if ($bytes + $row['bytes'] > self::PIECE) {
                yield from $this->values($place, $column, $together);
                $together = [];
                $bytes    = 0;
            }
            $together[ $row['key'] ] = $row;
            $bytes                  += $row['bytes'];
        }
        yield from $this->values($place, $column, $together);
    }

    /**
     * @param array<int, Row> $rows By key.
     * @return \Generator<array{Row, string}>
     */
    private function values(Media_Place $place, string $column, array $rows): \Generator
    {
        if ([] === $rows) {
            return;
        }
        // Gone by now is not a use any more.
        foreach ($this->rows("SELECT {$place->key} AS row_key, {$column} AS row_value FROM {$place->from} WHERE {$place->key} IN (" . implode(', ', array_keys($rows)) . ')', []) as $value) {
            yield [ $rows[ (int) $value[0] ], $value[1] ];
        }
    }

    /**
     * @param Row $row
     * @return \Generator<array{Row, string}>
     */
    private function pieces(Media_Place $place, string $column, array $row): \Generator
    {
        for ($at = 1; $at <= $row['signs']; $at += self::PIECE - self::OVERLAP) {
            $piece = $this->rows("SELECT SUBSTRING({$column}, %d, " . self::PIECE . ") FROM {$place->from} WHERE {$place->key} = %d", [ $at, $row['key'] ])[0][0] ?? '';
            $last  = $at + self::PIECE > $row['signs'];
            yield [ $row, (1 === $at ? '' : Media_Matcher::CUT) . $piece . ($last ? '' : Media_Matcher::CUT) ];
            if ($last) {
                return;
            }
        }
    }

    /** Is a plain number under this name known to be no attachment? */
    private static function is_number(Media_Place $place, string $name): bool
    {
        foreach ($place->numbers as $like) {
            if (1 === preg_match('/^' . strtr($like, [ '\\_' => '_', '_' => '.', '%' => '.*' ]) . '$/is', $name)) {
                return true;
            }
        }

        return false;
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
            $any  = static fn (string $column): string => implode(' OR ', array_fill(0, count($tags), "{$column} LIKE %s"));
            if (
                [] !== $this->rows("SELECT ID FROM {$this->db->posts} WHERE ID = %d AND (" . $any('post_content') . ' OR ' . $any('post_excerpt') . ') LIMIT 1', [ $parent, ...$tags, ...$tags ])
                || [] !== $this->rows("SELECT post_id FROM {$this->db->postmeta} WHERE post_id = %d AND (" . $any('meta_value') . ') LIMIT 1', [ $parent, ...$tags ])
            ) {
                return new Media_Use(sprintf('a gallery or player in post %d, which shows the media attached to it', $parent), false, $parent);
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

    private function has_time(): bool
    {
        return null === $this->deadline || microtime(true) < $this->deadline;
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
        $query = [] === $values ? $sql : (string) $this->db->prepare($sql, $values);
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
