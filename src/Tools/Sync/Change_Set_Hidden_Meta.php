<?php

declare(strict_types=1);

namespace WPMCP\Tools\Sync;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Tools\Builders\Builder_Meta_Keys;
use WPMCP\Tools\Database\Hidden_Meta_Guard;
use WPMCP\Tools\Meta\Protected_Meta_Access;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Keeps hidden post meta nobody opened out of what get-change-set shows
 * (wpmcp-pro#1182). The change set itself always carries every field, so
 * applying it by path on the same site needs no opt-in.
 *
 * Not hidden here: WordPress's own plain fields such as the featured image,
 * page builder layouts, which their own tools read, and fields a person
 * opened, for an administrator.
 */
final class Change_Set_Hidden_Meta
{
    private const MAX_NAMED = 20;

    /** Elementor keeps the page itself and its settings under these names. */
    private const LAYOUT_PREFIX = '_elementor_';

    /**
     * The hidden fields $set carries, by name.
     *
     * @param array<array-key, mixed> $set
     * @return list<string>
     */
    public static function names(array $set): array
    {
        if (Hidden_Meta_Guard::is_enabled()) {
            return [];
        }
        $dependencies = is_array($set['dependencies'] ?? null) ? $set['dependencies'] : [];
        $names        = [];
        foreach ([ $set['objects'] ?? [], $dependencies['posts'] ?? [] ] as $entries) {
            foreach (is_array($entries) ? $entries : [] as $entry) {
                array_push($names, ...(is_array($entry) ? self::in_entry($entry) : []));
            }
        }
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);

        return $names;
    }

    /**
     * $objects with the hidden values masked.
     *
     * @param list<array<array-key, mixed>> $objects
     * @return list<array<array-key, mixed>>
     */
    public static function mask(array $objects): array
    {
        if (Hidden_Meta_Guard::is_enabled()) {
            return $objects;
        }
        foreach ($objects as $index => $object) {
            $meta = is_array($object['meta'] ?? null) ? $object['meta'] : [];
            foreach (self::in_entry($object) as $name) {
                $meta[ $name ] = [ Hidden_Meta_Guard::MASK ];
            }
            if ([] !== $meta) {
                $object['meta'] = $meta;
            }
            $objects[ $index ] = $object;
        }

        return $objects;
    }

    /** @param list<string> $names */
    public static function refusal(array $names): Opt_In_Required
    {
        return new Opt_In_Required(
            sprintf('The change set was not returned: it carries hidden post meta fields nobody opened to AI (%s).', self::listed($names)),
            Hidden_Meta_Guard::FILTER,
            '',
            'AI cannot switch this on, so ask the person you work for. They can also open single fields under Hidden fields on that screen. Without raw you get the summary, and apply-change-set with path applies the whole file on a site that has it.'
        );
    }

    /**
     * @param list<string> $names
     * @return array{names: list<string>, note: string}
     */
    public static function note(array $names): array
    {
        return [
            'names' => array_slice($names, 0, self::MAX_NAMED),
            'note'  => sprintf('The values of %d hidden fields are not shown. %s', count($names), Protected_Meta_Access::hidden_note()),
        ];
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return list<string>
     */
    private static function in_entry(array $entry): array
    {
        $type  = is_string($entry['post_type'] ?? null) ? $entry['post_type'] : '';
        $names = [];
        foreach (array_keys(is_array($entry['meta'] ?? null) ? $entry['meta'] : []) as $name) {
            if (self::hides((string) $name, $type)) {
                $names[] = (string) $name;
            }
        }

        return $names;
    }

    private static function hides(string $name, string $post_type): bool
    {
        if (! Hidden_Meta_Guard::is_hidden($name) || in_array($name, Change_Set_Applier::PLAIN_PROTECTED_META, true)) {
            return false;
        }
        if (str_starts_with($name, self::LAYOUT_PREFIX) || (new Builder_Meta_Keys())->owns($name)) {
            return false;
        }

        return ! (Protected_Meta_Access::can_read($name, $post_type) && Protected_Meta_Access::caller_may_read());
    }

    /** @param list<string> $names */
    private static function listed(array $names): string
    {
        $more = count($names) - self::MAX_NAMED;

        return implode(', ', array_slice($names, 0, self::MAX_NAMED)) . ($more > 0 ? sprintf(' and %d more', $more) : '');
    }
}
