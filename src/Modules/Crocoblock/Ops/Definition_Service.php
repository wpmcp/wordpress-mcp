<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Integrations\Support\Handler_Refusal;
use WPMCP\Modules\Crocoblock\Adapter\Definition_Store;
use WPMCP\Modules\Crocoblock\Value\Definition_Kind;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetEngine definitions (post types, taxonomies, meta boxes): list, get,
 * create, update and delete, with the guards the JetEngine ops promise.
 *
 * - expected_hash: every get returns the sha256 of the stored definition;
 *   update and delete need it, and refuse with `conflict` when the
 *   definition changed since it was read (by a person in JetEngine's
 *   editor or by another tool). The hash is checked again inside the
 *   write, after the snapshot, so nothing that landed in between is lost.
 * - No slug renames: a renamed post type or taxonomy orphans its posts or
 *   terms (JetEngine only moves them when asked to), so `slug` is fixed.
 * - would_delete_data: JetEngine deletes the stored values of removed
 *   fields, and of every field when a definition is deleted, when the
 *   definition's delete_metadata switch is on. Those writes are refused.
 * - custom_storage: a post type stored in its own table creates and drops
 *   tables, which an undo cannot reverse, so it is refused.
 * - holds() and is_gone(): after each write the definition is read back as
 *   stored and compared with what was asked; a mismatch rolls it back.
 *
 * Bounded: lists are paged (limit up to 100) and return summaries only.
 */
final class Definition_Service
{
    public const MAX_LIMIT = 100;

    private const OBJECT_GROUPS = [ 'general_settings', 'labels', 'advanced_settings' ];

    public function __construct(private readonly Definition_Store $store)
    {
    }

    public function present(): bool
    {
        return $this->store->present();
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->store->config();
    }

    public function next_id(Definition_Kind $kind): int
    {
        return $this->store->next_id($kind);
    }

    /** @param array<string, mixed> $raw */
    public static function hash(array $raw): string
    {
        ksort($raw);
        return hash('sha256', (string) wp_json_encode($raw));
    }

    /** @return array<string, mixed> */
    public function list(Definition_Kind $kind, int $offset, int $limit): array
    {
        $limit  = max(1, min(self::MAX_LIMIT, $limit));
        $offset = max(0, $offset);
        $all    = $this->store->raw_all($kind);
        $items  = [];
        foreach (array_slice($all, $offset, $limit, true) as $id => $raw) {
            // array_slice() hands numeric string keys back as ints.
            $items[] = $this->summary($kind, $id, $raw);
        }
        return [ 'kind' => $kind->value, 'total' => count($all), 'offset' => $offset, 'items' => $items ];
    }

    /** @return array{kind: string, id: string, expected_hash: string, definition: array<string, mixed>}|null */
    public function get(Definition_Kind $kind, string $id): ?array
    {
        $raw = $this->store->raw_all($kind)[ $id ] ?? null;
        if (null === $raw) {
            return null;
        }
        return [
            'kind'          => $kind->value,
            'id'            => $id,
            'expected_hash' => self::hash($raw),
            'definition'    => $this->store->edit_shape($kind, $raw),
        ];
    }

    /**
     * @param array<string, mixed> $definition
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function create_refusal(Definition_Kind $kind, array $definition): ?array
    {
        if (! $this->store->available($kind)) {
            return self::refusal('component_inactive', sprintf('The JetEngine %s component is switched off on this site.', $kind->value));
        }
        $unknown = array_diff(array_keys($definition), $kind->groups());
        if ([] !== $unknown) {
            return self::refusal('invalid_definition', sprintf('Unknown definition groups: %s. Definitions of kind "%s" have %s.', implode(', ', $unknown), $kind->value, implode(', ', $kind->groups())));
        }
        $general = self::group($definition, 'general_settings');
        $name    = self::text($general['name'] ?? null);
        if (Definition_Kind::Meta_Box === $kind) {
            return '' === $name
                ? self::refusal('invalid_definition', 'general_settings.name is required for a meta box.')
                : $this->field_refusal_for($definition);
        }
        $slug = self::text($general['slug'] ?? null);
        if ('' === $name || 1 !== preg_match('/^[a-z0-9_-]{1,32}$/', $slug)) {
            return self::refusal('invalid_definition', 'general_settings.name and general_settings.slug (lowercase letters, digits, - and _, up to 32) are required.');
        }
        if (Definition_Kind::Post_Type === $kind && strlen($slug) > 20) {
            return self::refusal('invalid_definition', 'A post type slug is at most 20 characters (WordPress limit).');
        }
        $exists = Definition_Kind::Post_Type === $kind ? post_type_exists($slug) : taxonomy_exists($slug);
        if ($exists || $this->slug_taken($kind, $slug)) {
            return self::refusal('slug_taken', sprintf('The slug "%s" is already in use (kind "%s").', $slug, $kind->value), [ 'slug' => $slug ]);
        }
        if (Definition_Kind::Post_Type === $kind && self::on($general['custom_storage'] ?? null)) {
            return self::refusal('custom_storage_refused', 'A post type with custom_storage creates its own database table, which an undo cannot remove. Create it in JetEngine, or without custom_storage.');
        }
        return $this->field_refusal_for($definition);
    }

    /**
     * Refusal for an update, or null. $changes holds whole groups to replace
     * (meta_fields, admin_columns, admin_filters) or keys to merge into an
     * object group (general_settings, labels, advanced_settings).
     *
     * @param array<string, mixed> $changes
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function update_refusal(Definition_Kind $kind, string $id, string $expected_hash, array $changes): ?array
    {
        $current = $this->get($kind, $id);
        if (null === $current) {
            return $this->not_found($kind, $id);
        }
        $stale = $this->stale($current, $expected_hash);
        if (null !== $stale) {
            return $stale;
        }
        if ([] === $changes || [] !== array_diff(array_keys($changes), $kind->groups())) {
            return self::refusal('invalid_definition', sprintf('changes may hold only %s.', implode(', ', $kind->groups())));
        }
        $before = $current['definition'];
        $after  = self::merge($before, $changes);
        $g0     = self::group($before, 'general_settings');
        $g1     = self::group($after, 'general_settings');
        if (Definition_Kind::Meta_Box !== $kind && self::text($g0['slug'] ?? null) !== self::text($g1['slug'] ?? null)) {
            return self::refusal('slug_change_refused', 'Renaming a slug leaves its posts or terms behind. Create a new one instead, or rename it in JetEngine, which can move them.');
        }
        if (Definition_Kind::Post_Type === $kind && ! self::on($g0['custom_storage'] ?? null) && self::on($g1['custom_storage'] ?? null)) {
            return self::refusal('custom_storage_refused', 'Turning on custom_storage moves posts into a new table, which an undo cannot reverse.');
        }
        $removed = array_values(array_diff(self::field_names($before), self::field_names($after)));
        if ([] !== $removed && (self::on($g0['delete_metadata'] ?? null) || self::on($g1['delete_metadata'] ?? null))) {
            return self::refusal('would_delete_data', sprintf('This definition deletes stored values of removed fields (delete_metadata is on), and the change removes %s. Turn delete_metadata off first, or keep the fields.', implode(', ', $removed)), [ 'fields' => $removed ]);
        }
        return $this->field_refusal_for($after);
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    public function delete_refusal(Definition_Kind $kind, string $id, string $expected_hash): ?array
    {
        $current = $this->get($kind, $id);
        if (null === $current) {
            return $this->not_found($kind, $id);
        }
        $stale = $this->stale($current, $expected_hash);
        if (null !== $stale) {
            return $stale;
        }
        $general = self::group($current['definition'], 'general_settings');
        if (self::on($general['delete_metadata'] ?? null)) {
            return self::refusal('would_delete_data', 'This definition deletes every stored value of its fields when it is deleted (delete_metadata is on). Turn delete_metadata off first.');
        }
        if (Definition_Kind::Post_Type === $kind && self::on($general['custom_storage'] ?? null)) {
            return self::refusal('custom_storage_refused', 'This post type keeps its posts in its own table. Delete it in JetEngine.');
        }
        return null;
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    public function not_found(Definition_Kind $kind, string $id): ?array
    {
        return null === $this->get($kind, $id)
            ? self::refusal('not_found', sprintf('No JetEngine %s with id "%s".', $kind->value, $id), [ 'id' => $id ])
            : null;
    }

    /**
     * What a delete leaves behind, for the confirm preview.
     *
     * @return array{message: string, data: array<string, mixed>}
     */
    public function delete_preview(Definition_Kind $kind, string $id): array
    {
        $current = $this->get($kind, $id);
        $general = self::group(null === $current ? [] : $current['definition'], 'general_settings');
        $slug    = self::text($general['slug'] ?? null);
        $count   = $this->store->object_count($kind, $slug);
        $name    = self::text($general['name'] ?? null);
        $what    = match ($kind) {
            Definition_Kind::Post_Type => sprintf('%d posts of type "%s" stay in the database but are no longer registered', $count, $slug),
            Definition_Kind::Taxonomy  => sprintf('%d terms of "%s" stay in the database but are no longer registered', $count, $slug),
            Definition_Kind::Meta_Box  => 'stored field values stay in place; the fields just stop showing in the editor',
        };
        return [
            'message' => sprintf('Delete the JetEngine %s "%s" (id %s). Only the definition is removed: %s. Undo with rollback-operation.', $kind->value, '' === $name ? $id : $name, $id, $what),
            'data'    => [ 'kind' => $kind->value, 'id' => $id, 'slug' => $slug, 'objects_kept' => $count ],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public function create(Definition_Kind $kind, array $definition): array
    {
        $res = $this->store->call('add', $kind, '', $definition);
        $id  = self::text($res['item_id'] ?? null);
        if (true !== ($res['success'] ?? false) || '' === $id || '0' === $id) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by the dispatcher, never rendered as HTML.
            throw new Handler_Refusal('jetengine_refused', 'JetEngine did not save the definition: ' . self::notices($res));
        }
        return (array) $this->get($kind, $id) + [ 'created' => true ];
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(Definition_Kind $kind, string $id, string $expected_hash, array $changes): array
    {
        self::refuse($this->update_refusal($kind, $id, $expected_hash, $changes));
        $current = $this->get($kind, $id);
        $before  = null === $current ? [] : $current['definition'];
        $params  = self::merge($before, $changes);
        if (Definition_Kind::Meta_Box !== $kind) {
            $params['initial_slug'] = self::text(self::group($before, 'general_settings')['slug'] ?? null);
        }
        $res = $this->store->call('edit', $kind, $id, $params);
        if (true !== ($res['success'] ?? false)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by the dispatcher, never rendered as HTML.
            throw new Handler_Refusal('jetengine_refused', 'JetEngine did not save the change: ' . self::notices($res));
        }
        return (array) $this->get($kind, $id);
    }

    /** @return array<string, mixed> */
    public function delete(Definition_Kind $kind, string $id, string $expected_hash): array
    {
        self::refuse($this->delete_refusal($kind, $id, $expected_hash));
        $res = $this->store->call('delete', $kind, $id, []);
        if (true !== ($res['success'] ?? false)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by the dispatcher, never rendered as HTML.
            throw new Handler_Refusal('jetengine_refused', 'JetEngine did not delete the definition: ' . self::notices($res));
        }
        return [ 'kind' => $kind->value, 'id' => $id, 'deleted' => true ];
    }

    /**
     * Removes a definition this request just created, when its undo point
     * cannot cover it (a concurrent create took the reserved id).
     */
    public function discard(Definition_Kind $kind, string $id): void
    {
        if (null !== $this->get($kind, $id)) {
            $this->store->call('delete', $kind, $id, []);
        }
    }

    /**
     * Whether the stored definition now holds what the write asked for
     * (each scalar key of general_settings and labels, and every field name
     * of a meta_fields list), so a save JetEngine dropped or altered is
     * rolled back.
     *
     * @param array<string, mixed> $asked
     */
    public function holds(Definition_Kind $kind, string $id, array $asked): bool
    {
        $now = $this->get($kind, $id);
        if (null === $now) {
            return false;
        }
        $general = self::group($now['definition'], 'general_settings');
        $labels  = self::group($now['definition'], 'labels');
        foreach (self::group($asked, 'general_settings') + self::group($asked, 'labels') as $key => $value) {
            $stored = $general[ $key ] ?? $labels[ $key ] ?? null;
            if ((is_string($value) || is_int($value) || is_float($value)) && self::text($stored) !== (string) $value) {
                return false;
            }
        }
        if (array_key_exists('meta_fields', $asked)) {
            $want = self::field_names([ 'meta_fields' => $asked['meta_fields'] ]);
            if ([] !== array_diff($want, self::field_names($now['definition']))) {
                return false;
            }
        }
        return true;
    }

    public function is_gone(Definition_Kind $kind, string $id): bool
    {
        return null === $this->get($kind, $id);
    }

    /** @return list<string> */
    public function field_types(): array
    {
        return $this->store->field_types();
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public static function merge(array $base, array $changes): array
    {
        foreach ($changes as $group => $value) {
            $base[ $group ] = in_array($group, self::OBJECT_GROUPS, true) && is_array($value)
                ? array_merge(self::group($base, $group), self::keyed($value))
                : $value;
        }
        return $base;
    }

    /**
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    public static function group(array $definition, string $group): array
    {
        $value = $definition[ $group ] ?? [];
        return is_array($value) ? self::keyed($value) : [];
    }

    /**
     * @param array<string, mixed> $definition
     * @return list<string>
     */
    public static function field_names(array $definition): array
    {
        $names  = [];
        $fields = $definition['meta_fields'] ?? [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && is_scalar($field['name'] ?? null) && 'field' === self::text($field['object_type'] ?? 'field')) {
                $names[] = self::text($field['name']);
            }
        }
        return $names;
    }

    /**
     * Every meta field needs a known type; unknown types are refused
     * rather than silently turned into text by JetEngine's sanitizer.
     *
     * @param array<string, mixed> $definition
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private function field_refusal_for(array $definition): ?array
    {
        $types  = $this->store->field_types();
        $fields = $definition['meta_fields'] ?? [];
        foreach (is_array($fields) ? $fields : [] as $i => $field) {
            $at = (string) $i;
            if (! is_array($field)) {
                return self::refusal('invalid_field', sprintf('meta_fields[%s] is not an object.', $at), [ 'index' => $at ]);
            }
            if ('field' !== self::text($field['object_type'] ?? 'field')) {
                continue;
            }
            $type = self::text($field['type'] ?? null);
            if (! in_array($type, $types, true)) {
                return self::refusal('invalid_field', sprintf('meta_fields[%s] has type "%s"; JetEngine field types are %s (jetengine-list-vocab).', $at, $type, implode(', ', $types)), [ 'index' => $at ]);
            }
            if ('' === self::text($field['title'] ?? null) && '' === self::text($field['name'] ?? null)) {
                return self::refusal('invalid_field', sprintf('meta_fields[%s] needs a name or a title.', $at), [ 'index' => $at ]);
            }
        }
        return null;
    }

    private function slug_taken(Definition_Kind $kind, string $slug): bool
    {
        foreach ($this->store->raw_all($kind) as $raw) {
            if (self::text($raw['slug'] ?? null) === $slug) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array{kind: string, id: string, expected_hash: string, definition: array<string, mixed>} $current
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private function stale(array $current, string $expected_hash): ?array
    {
        if (hash_equals($current['expected_hash'], $expected_hash)) {
            return null;
        }
        return self::refusal('conflict', 'The definition changed since it was read (in JetEngine or by another tool). Read it again with jetengine-get and retry.', [ 'expected_hash' => $current['expected_hash'] ]);
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function summary(Definition_Kind $kind, int|string $key, array $raw): array
    {
        $id = (string) $key;
        if (Definition_Kind::Meta_Box === $kind) {
            $args = self::group($raw, 'args');
            return [
                'id'          => $id,
                'name'        => self::text($args['name'] ?? null),
                'object_type' => self::text($args['object_type'] ?? null),
                'fields'      => count(self::field_names([ 'meta_fields' => $raw['meta_fields'] ?? [] ])),
            ];
        }
        $labels = self::unserialized($raw['labels'] ?? null);
        $out    = [
            'id'     => $id,
            'slug'   => self::text($raw['slug'] ?? null),
            'name'   => self::text($labels['name'] ?? null),
            'fields' => count(self::field_names([ 'meta_fields' => self::unserialized($raw['meta_fields'] ?? null) ])),
        ];
        if (Definition_Kind::Taxonomy === $kind) {
            $out['object_types'] = array_values(array_map(self::text(...), self::unserialized($raw['object_type'] ?? null)));
        }
        return $out;
    }

    /** @return array<array-key, mixed> */
    private static function unserialized(mixed $value): array
    {
        $value = is_string($value) ? maybe_unserialize($value) : $value;
        return is_array($value) ? $value : [];
    }

    /** @param array<string, mixed> $res */
    private static function notices(array $res): string
    {
        $out     = [];
        $notices = $res['notices'] ?? [];
        foreach (is_array($notices) ? $notices : [] as $notice) {
            if (is_array($notice) && is_scalar($notice['message'] ?? null)) {
                $out[] = wp_strip_all_tags(self::text($notice['message']));
            }
        }
        return [] === $out ? 'no reason given' : implode(' ', $out);
    }

    /** @param array{code: string, message: string, data: array<string, mixed>}|null $refusal */
    private static function refuse(?array $refusal): void
    {
        if (null !== $refusal) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by the dispatcher, never rendered as HTML.
            throw new Handler_Refusal($refusal['code'], $refusal['message'], $refusal['data']);
        }
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** A JetEngine switch: true, 1, "1", "true" or "yes". */
    private static function on(mixed $value): bool
    {
        return true === filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    }

    /**
     * @param array<array-key, mixed> $value
     * @return array<string, mixed>
     */
    private static function keyed(array $value): array
    {
        $out = [];
        foreach ($value as $key => $item) {
            $out[ (string) $key ] = $item;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $data
     * @return array{code: string, message: string, data: array<string, mixed>}
     */
    private static function refusal(string $code, string $message, array $data = []): array
    {
        return [ 'code' => $code, 'message' => $message, 'data' => $data ];
    }
}
