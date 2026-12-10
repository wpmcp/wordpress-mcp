<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Integrations\Support\Handler_Refusal;
use WPMCP\Modules\Crocoblock\Adapter\Value_Store;
use WPMCP\Modules\Crocoblock\Value\Field_Spec;
use WPMCP\Modules\Crocoblock\Value\Value_Target;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Typed JetEngine field values (wpmcp-pro#329, phase 1b): resolve what a
 * call names, check each value against its field's type, write the stored
 * form JetEngine's editor writes, and read values back typed.
 */
final class Value_Service
{
    /** The most fields one call may read or write. */
    public const MAX_FIELDS = 50;

    public function __construct(private readonly Value_Store $store)
    {
    }

    public function present(): bool
    {
        return $this->store->present();
    }

    /** @return list<array{slug: string, title: string, storage: string, fields: int}> */
    public function pages(): array
    {
        return array_values(array_filter($this->store->pages(), fn (array $page): bool => $this->store->can_edit_page($page['slug'])));
    }

    /**
     * The target an args object names, or a refusal.
     *
     * @param array<mixed> $args
     * @return Value_Target|array{code: string, message: string, data: array<string, mixed>}
     */
    public function resolve(array $args): Value_Target|array
    {
        $type = is_string($args['object_type'] ?? null) ? $args['object_type'] : '';
        $key  = [ 'post' => 'post_id', 'term' => 'term_id', 'user' => 'user_id', 'options_page' => 'page' ][ $type ] ?? '';
        $id   = $args[ $key ] ?? null;
        if ('' === $key || ! is_int($id) && ! is_string($id) || '' === $id) {
            return self::refusal('missing_target', sprintf('Name the %s with %s.', '' === $type ? 'object' : str_replace('_', ' ', $type), '' === $key ? 'object_type' : $key), [ 'object_type' => $type ]);
        }
        $target = $this->store->target($type, $id);
        if (null === $target) {
            return self::refusal('not_found', 'options_page' === $type ? sprintf('No JetEngine options page "%s". jetengine-list-options-pages lists them.', (string) $id) : sprintf('No %s with id %s.', $type, (string) $id), [ 'object_type' => $type, 'id' => $id ]);
        }
        if ('options_page' === $type && ! $this->store->can_edit_page((string) $id)) {
            return self::refusal('forbidden', sprintf('You cannot edit the options page "%s".', (string) $id), [ 'page' => $id ]);
        }
        return $target;
    }

    /**
     * Refusal for a read: unknown target or keys.
     *
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function read_refusal(array $args): ?array
    {
        $target = $this->resolve($args);
        if (is_array($target)) {
            return $target;
        }
        return $this->unknown_keys($target, self::strings($args['keys'] ?? []));
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function read(array $args): array
    {
        $target = $this->target($args);
        $fields = $this->store->fields($target);
        $keys   = self::strings($args['keys'] ?? []);
        $keys   = [] === $keys ? array_slice(array_keys($fields), 0, self::MAX_FIELDS) : $keys;
        $values = [];
        foreach ($keys as $key) {
            $values[ $key ] = $fields[ $key ]->decode($this->store->read($target, $key));
        }
        $out = $target->to_array() + [ 'values' => $values ];
        if (count($fields) > count($keys) && [] === self::strings($args['keys'] ?? [])) {
            $out['more_fields'] = count($fields) - count($keys);
        }
        if (true === ($args['describe'] ?? false)) {
            $out['fields'] = array_values(array_map(static fn (Field_Spec $spec): array => $spec->describe(), array_intersect_key($fields, array_flip($keys))));
        }
        return $out;
    }

    /**
     * Refusal for a write: target, unknown or unwritable keys, a value that
     * does not fit its field.
     *
     * @param array<mixed> $args
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function write_refusal(array $args): ?array
    {
        $target = $this->resolve($args);
        if (is_array($target)) {
            return $target;
        }
        $refusal = $this->unknown_keys($target, array_keys(self::map($args['fields'] ?? [])));
        if (null !== $refusal) {
            return $refusal;
        }
        try {
            $this->encoded($target, $args);
        } catch (Handler_Refusal $refused) {
            return [ 'code' => $refused->error_code(), 'message' => $refused->getMessage(), 'data' => $refused->error_data() ];
        }
        return null;
    }

    /**
     * The undo point of a write.
     *
     * @param array<mixed> $args
     * @return array{object_type: string, object_id: int|string}
     */
    public function snapshot_target(array $args): array
    {
        $target = $this->target($args);
        return match ($target->object_type) {
            'term'         => [ 'object_type' => 'term', 'object_id' => $target->subtype . ':' . $target->term_slug ],
            'options_page' => $this->page_snapshot($target, array_keys(self::map($args['fields'] ?? []))),
            default        => [ 'object_type' => $target->object_type, 'object_id' => (int) $target->id ],
        };
    }

    /**
     * @param array<mixed> $args
     * @return array<string, mixed>
     */
    public function write(array $args): array
    {
        $target  = $this->target($args);
        $encoded = $this->encoded($target, $args);
        $stored  = $this->store->write($target, $encoded);
        $values  = [];
        $changed = [];
        foreach ($encoded as $key => $item) {
            $values[ $key ] = $item['spec']->decode($stored[ $key ] ?? null);
            if (self::flat($item['value']) !== self::flat($stored[ $key ] ?? null)) {
                $changed[] = $key;
            }
        }
        $out = $target->to_array() + [ 'values' => $values ];
        if ([] !== $changed) {
            $out['changed_by_sanitizer'] = $changed;
        }
        return $out;
    }

    /**
     * Whether what was stored is what the write meant: each value read back
     * equals the encoded value after JetEngine's sanitizer.
     *
     * @param array<mixed> $args
     */
    public function holds(array $args): bool
    {
        $target = $this->store->target(is_string($args['object_type'] ?? null) ? $args['object_type'] : '', self::id($args));
        if (null === $target) {
            return false;
        }
        foreach ($this->encoded($target, $args) as $key => $item) {
            if (self::flat($this->store->sanitize($item['spec'], $item['value'])) !== self::flat($this->store->read($target, $key))) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<mixed> $args
     * @return array<string, array{spec: Field_Spec, value: mixed}>
     */
    private function encoded(Value_Target $target, array $args): array
    {
        $fields = $this->store->fields($target);
        $exists = fn (int $id, string $kind): bool => $this->store->exists($id, $kind);
        $url_of = fn (int $id): string => $this->store->url_of($id);
        $out    = [];
        foreach (self::map($args['fields'] ?? []) as $key => $value) {
            $spec        = $fields[ $key ];
            $out[ $key ] = [ 'spec' => $spec, 'value' => $spec->encode($value, $exists, $url_of) ];
        }
        return $out;
    }

    /**
     * @param list<string> $keys
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private function unknown_keys(Value_Target $target, array $keys): ?array
    {
        if (count($keys) > self::MAX_FIELDS) {
            return self::refusal('too_many_fields', sprintf('Send at most %d fields per call.', self::MAX_FIELDS), [ 'limit' => self::MAX_FIELDS ]);
        }
        $fields  = $this->store->fields($target);
        $unknown = array_values(array_diff($keys, array_keys($fields)));
        if ([] === $unknown) {
            return null;
        }
        $known = array_keys($fields);
        return self::refusal(
            'unknown_field',
            sprintf('JetEngine registers no field %s here. Fields: %s.', implode(', ', array_map(static fn (string $key): string => '"' . $key . '"', $unknown)), [] === $known ? 'none' : implode(', ', array_slice($known, 0, 40))),
            $target->to_array() + [ 'unknown' => $unknown ]
        );
    }

    /**
     * @param list<string> $keys
     * @return array{object_type: string, object_id: string}
     */
    private function page_snapshot(Value_Target $target, array $keys): array
    {
        $names = $this->store->page_option_names((string) $target->id, $keys);
        if (1 === count($names) && $names[0] === (string) $target->id) {
            return [ 'object_type' => 'option', 'object_id' => $names[0] ];
        }
        $names = array_values(array_unique($names));
        sort($names);
        return [ 'object_type' => 'option_set', 'object_id' => implode(',', $names) ];
    }

    /** @param array<mixed> $args */
    private function target(array $args): Value_Target
    {
        $target = $this->resolve($args);
        if (is_array($target)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by Integration_Dispatcher, never rendered as HTML.
            throw new Handler_Refusal($target['code'], $target['message'], $target['data']);
        }
        return $target;
    }

    /** @param array<mixed> $args */
    private static function id(array $args): int|string
    {
        foreach ([ 'post_id', 'term_id', 'user_id', 'page' ] as $key) {
            $id = $args[ $key ] ?? null;
            if (is_int($id) || is_string($id)) {
                return $id;
            }
        }
        return 0;
    }

    /** A value as plain strings, so a stored "5" and an encoded 5 compare equal and '' equals null. */
    private static function flat(mixed $value): string
    {
        $value = map_deep($value, static fn (mixed $item): string => is_scalar($item) ? (string) $item : '');
        return null === $value || '' === $value || [] === $value ? '' : (string) wp_json_encode($value);
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $out[ (string) $key ] = $item;
        }
        return $out;
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return array_values(array_unique(array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', is_array($value) ? $value : [])));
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
