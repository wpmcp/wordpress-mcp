<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Ops;

use WPMCP\Integrations\Support\Handler_Refusal;
use WPMCP\Modules\Crocoblock\Adapter\Filter_Store;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * JetSmartFilters filters (wpmcp-pro#329): list, read with expected_hash,
 * check a change against the editor's own setting definitions, update,
 * and trash with a preview of where the filter is used.
 */
final class Filter_Service
{
    public const MAX_LIMIT = 100;

    public const MAX_USAGE = 50;

    public function __construct(private readonly Filter_Store $store)
    {
    }

    public function present(): bool
    {
        return $this->store->present();
    }

    /** @return array<string, mixed> */
    public function list(int $offset, int $limit, string $type): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $page  = $this->store->list(max(0, $offset), $limit, $type);
        return [ 'total' => $page['total'], 'offset' => $offset, 'limit' => $limit, 'filters' => $page['items'] ];
    }

    /** @return array<string, mixed>|null */
    public function get(int $id): ?array
    {
        $filter = $this->store->get($id);
        if (null === $filter) {
            return null;
        }
        return [ 'id' => $id, 'status' => $this->store->status($id), 'filter' => $filter, 'expected_hash' => self::hash($filter) ];
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    public function not_found(int $id): ?array
    {
        return null === $this->store->get($id) ? self::refusal('not_found', sprintf('No JetSmartFilters filter with id %d. jetsmartfilters-list lists them.', $id), [ 'id' => $id ]) : null;
    }

    /** @return array<string, mixed> */
    public function vocab(string $vocab): array
    {
        return match ($vocab) {
            'types'   => [ 'types' => $this->store->types() ],
            'sources' => [ 'sources' => $this->store->sources() ],
            default   => [ 'settings' => $this->store->settings() ],
        };
    }

    /** @return array<string, mixed> */
    public function usage(int $id): array
    {
        $found = $this->store->usage($id, self::MAX_USAGE);
        return [ 'id' => $id, 'used_in' => $found, 'complete' => count($found) < self::MAX_USAGE ];
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public function update_refusal(int $id, string $expected_hash, array $changes): ?array
    {
        $current = $this->store->get($id);
        if (null === $current) {
            return $this->not_found($id);
        }
        if (! hash_equals(self::hash($current), $expected_hash)) {
            return self::refusal('conflict', 'The filter changed since you read it. Read it again with jetsmartfilters-get and send the new expected_hash.', [ 'id' => $id ]);
        }
        $settings = $this->store->settings();
        foreach ($changes as $key => $value) {
            if ('title' === $key) {
                if (! is_string($value) || '' === trim($value)) {
                    return self::refusal('invalid_value', 'title takes non-empty text.', [ 'key' => 'title' ]);
                }
                continue;
            }
            $setting = $settings[ $key ] ?? null;
            if (null === $setting) {
                return self::refusal('unknown_setting', sprintf('JetSmartFilters has no filter setting "%s". jetsmartfilters-list-vocab {vocab: settings} lists them.', $key), [ 'key' => $key ]);
            }
            $refusal = self::value_refusal($key, $setting, $value);
            if (null !== $refusal) {
                return $refusal;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    public function update(int $id, array $changes): array
    {
        if (! $this->store->update($id, $this->normalize($changes))) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by Integration_Dispatcher, never rendered as HTML.
            throw new Handler_Refusal('update_failed', 'JetSmartFilters did not save the filter.', [ 'id' => $id ]);
        }
        return (array) $this->get($id);
    }

    /** @param array<string, mixed> $changes */
    public function holds(int $id, array $changes): bool
    {
        $filter = $this->store->get($id);
        if (null === $filter) {
            return false;
        }
        foreach ($this->normalize($changes) as $key => $value) {
            if (self::flat($filter[ $key ] ?? null) !== self::flat($value)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Switchers are stored as "true" or "false", the form JetSmartFilters'
     * classic editor saves and every reader of them (FILTER_VALIDATE_BOOLEAN)
     * accepts.
     *
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function normalize(array $changes): array
    {
        $settings = $this->store->settings();
        foreach ($changes as $key => $value) {
            if ('switcher' === ($settings[ $key ]['type'] ?? null)) {
                $changes[ $key ] = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';
            }
        }
        return $changes;
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    public function trash_refusal(int $id, string $expected_hash): ?array
    {
        $current = $this->store->get($id);
        if (null === $current) {
            return $this->not_found($id);
        }
        if ('trash' === $this->store->status($id)) {
            return self::refusal('already_trashed', sprintf('Filter %d is already in the trash.', $id), [ 'id' => $id ]);
        }
        if ('publish' !== $this->store->status($id)) {
            return self::refusal('not_published', sprintf('Filter %d is not published; JetSmartFilters moves only published filters to the trash.', $id), [ 'id' => $id, 'status' => $this->store->status($id) ]);
        }
        return hash_equals(self::hash($current), $expected_hash) ? null : self::refusal('conflict', 'The filter changed since you read it. Read it again with jetsmartfilters-get and send the new expected_hash.', [ 'id' => $id ]);
    }

    /** @return array{message: string, data: array<string, mixed>} */
    public function trash_preview(int $id): array
    {
        $usage = $this->usage($id);
        $count = is_array($usage['used_in']) ? count($usage['used_in']) : 0;
        return [
            'message' => 0 === $count
                ? sprintf('Filter %d is not found in any page, post or template. Send confirm:true to move it to the trash.', $id)
                : sprintf('Filter %d is used in %d place(s); those widgets and blocks will show nothing once it is trashed. Send confirm:true to move it to the trash.', $id, $count),
            'data'    => $usage,
        ];
    }

    /** @return array<string, mixed> */
    public function trash(int $id): array
    {
        if (! $this->store->trash($id)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by Integration_Dispatcher, never rendered as HTML.
            throw new Handler_Refusal('trash_failed', 'WordPress did not move the filter to the trash.', [ 'id' => $id ]);
        }
        return [ 'id' => $id, 'status' => 'trash' ];
    }

    public function is_trashed(int $id): bool
    {
        return 'trash' === $this->store->status($id);
    }

    /**
     * @param array<string, mixed> $setting
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    private static function value_refusal(string $key, array $setting, mixed $value): ?array
    {
        $type    = is_string($setting['type'] ?? null) ? $setting['type'] : 'text';
        $options = is_array($setting['options'] ?? null) ? array_map(static fn (mixed $o): string => is_scalar($o) ? (string) $o : '', $setting['options']) : null;
        if (in_array($type, [ 'html' ], true)) {
            return self::refusal('invalid_value', sprintf('Setting "%s" holds no value.', $key), [ 'key' => $key ]);
        }
        if (in_array($type, [ 'select', 'type_selector' ], true) && null !== $options) {
            foreach (is_array($value) ? $value : [ $value ] as $item) {
                if (! is_scalar($item) || ('' !== $item && ! in_array((string) $item, $options, true))) {
                    return self::refusal('invalid_value', sprintf('Setting "%s" takes one of: %s.', $key, implode(', ', array_slice($options, 0, 40))), [ 'key' => $key, 'options' => $options ]);
                }
            }
        }
        if ('number' === $type && '' !== $value && ! is_numeric($value)) {
            return self::refusal('invalid_value', sprintf('Setting "%s" takes a number.', $key), [ 'key' => $key ]);
        }
        if ('switcher' === $type && ! is_bool($value) && null === filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)) {
            return self::refusal('invalid_value', sprintf('Setting "%s" takes true or false.', $key), [ 'key' => $key ]);
        }
        if ('repeater' === $type && ! is_array($value)) {
            return self::refusal('invalid_value', sprintf('Setting "%s" takes a list of rows.', $key), [ 'key' => $key ]);
        }
        if (in_array($type, [ 'text', 'textarea', 'colorpicker', 'advanced_input' ], true) && ! is_scalar($value)) {
            return self::refusal('invalid_value', sprintf('Setting "%s" takes text.', $key), [ 'key' => $key ]);
        }
        return null;
    }

    /** @param array<string, mixed> $filter */
    private static function hash(array $filter): string
    {
        ksort($filter);
        return hash('sha256', (string) wp_json_encode($filter));
    }

    private static function flat(mixed $value): string
    {
        if (is_bool($value)) {
            $value = $value ? 'true' : 'false';
        }
        $value = map_deep($value, static fn (mixed $item): string => is_scalar($item) ? (string) $item : '');
        return null === $value || '' === $value || [] === $value ? '' : (string) wp_json_encode($value);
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
