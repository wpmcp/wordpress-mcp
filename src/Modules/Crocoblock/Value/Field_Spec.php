<?php

declare(strict_types=1);

namespace WPMCP\Modules\Crocoblock\Value;

use WPMCP\Integrations\Support\Handler_Refusal;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * One JetEngine meta field, as its meta box or options page defines it, and
 * the two directions of its value: encode() turns what a caller sends (a
 * typed value: a number, a bool, a list of option keys, an attachment id)
 * into the exact form JetEngine's own editor stores, and decode() turns a
 * stored value back into the typed one. The stored forms follow JetEngine
 * 3.9.2's own save paths (framework/post-meta/cherry-x-post-meta.php
 * sanitize_meta() and prepare_field_value(), options-pages/options-page.php
 * maybe_apply_sanitize_callback(), interface-builder controls/media.php):
 *
 * - switcher: the strings "true" and "false";
 * - date, time, datetime-local: "Y-m-d", "H:i", "Y-m-d\TH:i", or a Unix
 *   timestamp when the field saves as one (is_timestamp);
 * - checkbox: a list of the checked keys when the field saves as an array
 *   (is_array), otherwise a map of every option key to "true" or "false";
 * - select: one key, or a list of keys when it allows several (is_multiple);
 * - posts: a post id as a string, or a list of them (is_multiple);
 * - media and gallery: attachment ids, or URLs, joined with commas, or
 *   {id, url} items, by the field's value_format (id, url, both);
 * - repeater: item-0, item-1... rows of the child fields.
 *
 * Type checks refuse with a Handler_Refusal naming the field; ids that must
 * exist (posts, attachments) are checked through the closures the caller
 * passes, so this value object never reaches WordPress itself.
 */
final class Field_Spec
{
    /** Field types that hold no value, only layout. */
    public const LAYOUT_TYPES = [ 'html', 'tab', 'accordion', 'endpoint' ];

    /** The types encode() writes. */
    public const WRITABLE_TYPES = [
        'text', 'textarea', 'wysiwyg', 'iconpicker', 'colorpicker', 'number', 'switcher', 'date', 'time',
        'datetime-local', 'select', 'radio', 'checkbox', 'posts', 'media', 'gallery', 'repeater',
    ];

    /** The most repeater rows one write may send. */
    public const MAX_ROWS = 100;

    private const DATE_FORMATS = [ 'date' => 'Y-m-d', 'time' => 'H:i', 'datetime-local' => 'Y-m-d\TH:i' ];

    private const DATE_WORDS = [ 'date' => 'a date', 'time' => 'a time', 'datetime-local' => 'a date and time' ];

    /**
     * @param list<string>|null    $options  The option keys, or null when they come from a dynamic source.
     * @param array<string, self>  $children A repeater's child fields by name.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly string $type,
        public readonly bool $multiple = false,
        public readonly bool $is_array = false,
        public readonly bool $is_timestamp = false,
        public readonly ?array $options = null,
        public readonly bool $allow_custom = false,
        public readonly string $value_format = 'id',
        public readonly ?float $min = null,
        public readonly ?float $max = null,
        public readonly int $max_length = 0,
        public readonly bool $save_separate = false,
        public readonly array $children = [],
        public readonly string $text_format = '',
    ) {
    }

    /**
     * A field from its raw JetEngine definition. $options are the field's
     * option keys as JetEngine resolves them (null when dynamic).
     *
     * @param array<mixed>      $config
     * @param list<string>|null $options
     * @param array<string, self> $children
     */
    public static function from_config(array $config, ?array $options = null, array $children = []): self
    {
        $type   = self::text($config['type'] ?? '');
        $format = self::text($config['value_format'] ?? '');
        return new self(
            name: self::text($config['name'] ?? ''),
            title: self::text($config['title'] ?? ''),
            type: $type,
            multiple: self::flag($config['is_multiple'] ?? false),
            is_array: self::flag($config['is_array'] ?? false),
            is_timestamp: self::flag($config['is_timestamp'] ?? false) && in_array($type, [ 'date', 'datetime-local' ], true),
            options: $options,
            allow_custom: self::flag($config['allow_custom'] ?? false),
            value_format: in_array($format, [ 'id', 'url', 'both' ], true) ? $format : 'id',
            min: self::number($config['min_value'] ?? null),
            max: self::number($config['max_value'] ?? null),
            max_length: is_numeric($config['max_length'] ?? null) ? max(0, (int) $config['max_length']) : 0,
            save_separate: self::flag($config['repeater_save_separate'] ?? false),
            children: $children,
            text_format: 'textarea' === $type ? $format : '',
        );
    }

    public function holds_value(): bool
    {
        return '' !== $this->name && ! in_array($this->type, self::LAYOUT_TYPES, true);
    }

    public function writable(): bool
    {
        return in_array($this->type, self::WRITABLE_TYPES, true) && ! $this->save_separate;
    }

    /**
     * What this field takes, for a caller about to write it.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        $out = [ 'name' => $this->name, 'title' => $this->title, 'type' => $this->type, 'accepts' => $this->accepts() ];
        if (null !== $this->options) {
            $out['options'] = $this->options;
        }
        if ([] !== $this->children) {
            $out['fields'] = array_values(array_map(static fn (self $child): array => $child->describe(), $this->children));
        }
        if (! $this->writable()) {
            $out['writable'] = false;
        }
        return $out;
    }

    /**
     * The stored form of a typed value. null clears the field.
     *
     * @param \Closure(int, string): bool  $exists  Whether a post id exists ('post', any type) or is an attachment ('attachment').
     * @param \Closure(int): string        $url_of  An attachment's URL ('' when it has none).
     * @throws Handler_Refusal When the value does not fit the field.
     */
    public function encode(mixed $value, \Closure $exists, \Closure $url_of): mixed
    {
        if (! $this->writable()) {
            $this->refuse('field_not_writable', sprintf('JetEngine field "%s" (type %s) cannot be written here%s.', $this->name, $this->type, $this->save_separate ? ': its repeater saves each column separately' : ''));
        }
        if (null === $value) {
            return null;
        }

        return match ($this->type) {
            'number'                         => $this->encode_number($value),
            'switcher'                       => $this->encode_switcher($value),
            'date', 'time', 'datetime-local' => $this->encode_date($value),
            'select', 'radio'                => $this->encode_choice($value),
            'checkbox'                       => $this->encode_checkbox($value),
            'posts'                          => $this->encode_posts($value, $exists),
            'media', 'gallery'               => $this->encode_media($value, $exists, $url_of),
            'repeater'                       => $this->encode_repeater($value, $exists, $url_of),
            default                          => $this->encode_text($value),
        };
    }

    /** The typed form of a stored value ('' and false read as null). */
    public function decode(mixed $stored): mixed
    {
        if (null === $stored || false === $stored || '' === $stored || [] === $stored) {
            return 'checkbox' === $this->type || 'gallery' === $this->type || 'repeater' === $this->type || ( $this->multiple && in_array($this->type, [ 'select', 'posts' ], true) ) ? [] : null;
        }

        return match ($this->type) {
            'number'                         => is_numeric($stored) ? $stored + 0 : $stored,
            'switcher'                       => filter_var($stored, FILTER_VALIDATE_BOOLEAN),
            'date', 'time', 'datetime-local' => $this->is_timestamp && is_numeric($stored) ? gmdate(self::DATE_FORMATS[ $this->type ], (int) $stored) : $stored,
            'checkbox'                       => $this->decode_checkbox($stored),
            'posts'                          => $this->multiple ? array_map('intval', self::items($stored)) : ( is_numeric($stored) ? (int) $stored : $stored ),
            'media', 'gallery'               => $this->decode_media($stored),
            'repeater'                       => $this->decode_repeater($stored),
            default                          => $stored,
        };
    }

    private function accepts(): string
    {
        $several = $this->multiple ? 'a list of ' : '';
        return match ($this->type) {
            'number'                         => 'a number' . ( null !== $this->min || null !== $this->max ? sprintf(' from %s to %s', null === $this->min ? 'any' : (string) $this->min, null === $this->max ? 'any' : (string) $this->max) : '' ),
            'switcher'                       => 'true or false',
            'date', 'time', 'datetime-local' => self::DATE_WORDS[ $this->type ] . ' as ' . self::DATE_FORMATS[ $this->type ] . ' (any date text PHP can read is accepted)',
            'select'                         => $this->multiple ? 'a list of option keys' : 'one option key',
            'radio'                          => 'one option key',
            'checkbox'                       => 'a list of the option keys to check',
            'posts'                          => $several . ( $this->multiple ? 'post ids' : 'one post id' ),
            'media'                          => 'one attachment id' . ( 'url' === $this->value_format ? ' or its URL' : '' ),
            'gallery'                        => 'a list of attachment ids',
            'repeater'                       => 'a list of rows, each an object of the child fields (whole list replaced)',
            'html'                           => 'nothing (layout only)',
            default                          => in_array($this->type, self::WRITABLE_TYPES, true) ? 'text' . ( $this->max_length > 0 ? sprintf(' up to %d characters', $this->max_length) : '' ) : 'nothing (type not supported for writes)',
        };
    }

    private function encode_text(mixed $value): string
    {
        if (! is_scalar($value)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes text.', $this->name));
        }
        $text = is_bool($value) ? ( $value ? '1' : '' ) : (string) $value;
        if ($this->max_length > 0 && mb_strlen($text) > $this->max_length) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes at most %d characters.', $this->name, $this->max_length));
        }
        if ('colorpicker' === $this->type && '' !== $text && 1 !== preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9.,\s%]+\))$/', $text)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a colour such as #1e73be.', $this->name));
        }
        return $text;
    }

    private function encode_number(mixed $value): string
    {
        if (! is_numeric($value) || is_string($value) && '' === trim($value)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a number.', $this->name));
        }
        $number = (float) $value;
        if (null !== $this->min && $number < $this->min || null !== $this->max && $number > $this->max) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a number from %s to %s.', $this->name, null === $this->min ? 'any' : (string) $this->min, null === $this->max ? 'any' : (string) $this->max));
        }
        return (string) ( $value + 0 );
    }

    private function encode_switcher(mixed $value): string
    {
        $flag = is_bool($value) ? $value : filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (null === $flag) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes true or false.', $this->name));
        }
        return $flag ? 'true' : 'false';
    }

    private function encode_date(mixed $value): string|int
    {
        $time = is_string($value) && '' !== trim($value) ? strtotime($value) : ( is_int($value) ? $value : false );
        // strtotime() turns 30 February into 2 March; date_parse() says so.
        if (false === $time || ( is_string($value) && date_parse($value)['warning_count'] > 0 )) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes %s such as %s.', $this->name, self::DATE_WORDS[ $this->type ], gmdate(self::DATE_FORMATS[ $this->type ], 1767225600)));
        }
        return $this->is_timestamp ? $time : gmdate(self::DATE_FORMATS[ $this->type ], $time);
    }

    /** @return string|list<string> */
    private function encode_choice(mixed $value): string|array
    {
        if ('select' === $this->type && $this->multiple) {
            return $this->keys($value);
        }
        if (! is_scalar($value) || is_bool($value)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes one option key.', $this->name));
        }
        return $this->keys([ $value ])[0];
    }

    /** @return list<string>|array<string, string> */
    private function encode_checkbox(mixed $value): array
    {
        $checked = $this->keys($value);
        if ($this->is_array) {
            return $checked;
        }
        $out = [];
        foreach (null === $this->options ? $checked : array_values(array_unique(array_merge($this->options, $checked))) as $key) {
            $out[ $key ] = in_array($key, $checked, true) ? 'true' : 'false';
        }
        return $out;
    }

    /**
     * @param \Closure(int, string): bool $exists
     * @return string|list<string>
     */
    private function encode_posts(mixed $value, \Closure $exists): string|array
    {
        $ids = $this->ids($value, $this->multiple, 'post ids');
        foreach ($ids as $id) {
            if (! $exists($id, 'post')) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s": post %d does not exist.', $this->name, $id));
            }
        }
        $ids = array_map('strval', $ids);
        return $this->multiple ? $ids : ( $ids[0] ?? '' );
    }

    /**
     * @param \Closure(int, string): bool $exists
     * @param \Closure(int): string       $url_of
     * @return string|array<mixed>
     */
    private function encode_media(mixed $value, \Closure $exists, \Closure $url_of): string|array
    {
        $gallery = 'gallery' === $this->type;
        if ('url' === $this->value_format && ! $gallery && is_string($value) && ! is_numeric($value)) {
            if (false === wp_http_validate_url($value)) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes an attachment id or URL.', $this->name));
            }
            return $value;
        }
        $items = [];
        foreach ($this->ids($value, $gallery, 'attachment ids') as $id) {
            if (! $exists($id, 'attachment')) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s": %d is not an attachment.', $this->name, $id));
            }
            $items[] = [ 'id' => $id, 'url' => $url_of($id) ];
        }
        if ('both' === $this->value_format) {
            return $gallery ? $items : ( $items[0] ?? '' );
        }
        $key = 'url' === $this->value_format ? 'url' : 'id';
        return implode(',', array_map(static fn (array $item): string => (string) $item[ $key ], $items));
    }

    /**
     * @param \Closure(int, string): bool $exists
     * @param \Closure(int): string       $url_of
     * @return array<string, array<string, mixed>>
     */
    private function encode_repeater(mixed $value, \Closure $exists, \Closure $url_of): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a list of rows.', $this->name));
        }
        if (count($value) > self::MAX_ROWS) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes at most %d rows per write.', $this->name, self::MAX_ROWS));
        }
        $rows = [];
        foreach ($value as $index => $row) {
            if (! is_array($row)) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s": row %d is not an object.', $this->name, $index + 1));
            }
            $out = [];
            foreach ($row as $key => $item) {
                $child = $this->children[ (string) $key ] ?? null;
                if (null === $child) {
                    $this->refuse('unknown_field', sprintf('JetEngine field "%s" has no column "%s". Columns: %s.', $this->name, (string) $key, implode(', ', array_keys($this->children))));
                }
                $out[ (string) $key ] = $child->encode($item, $exists, $url_of);
            }
            $rows[ 'item-' . $index ] = $out;
        }
        return $rows;
    }

    /** @return list<string> */
    private function keys(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a list of option keys.', $this->name));
        }
        $keys = [];
        foreach ($value as $key) {
            if (! is_scalar($key) || is_bool($key)) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes option keys as text.', $this->name));
            }
            $key = (string) $key;
            if (null !== $this->options && ! $this->allow_custom && ! in_array($key, $this->options, true)) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s" has no option "%s". Options: %s.', $this->name, $key, implode(', ', $this->options)));
            }
            $keys[] = $key;
        }
        return array_values(array_unique($keys));
    }

    /** @return list<int> */
    private function ids(mixed $value, bool $several, string $what): array
    {
        $list = $several ? $value : [ $value ];
        if (! is_array($list) || ! array_is_list($list)) {
            $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes a list of %s.', $this->name, $what));
        }
        $ids = [];
        foreach ($list as $id) {
            if (! is_int($id) && ! ( is_string($id) && ctype_digit($id) ) || (int) $id < 1) {
                $this->refuse('invalid_value', sprintf('JetEngine field "%s" takes %s.', $this->name, $several ? 'a list of ' . $what : str_replace('ids', 'id', 'one ' . $what)));
            }
            $ids[] = (int) $id;
        }
        return array_values(array_unique($ids));
    }

    /** @return list<string> */
    private function decode_checkbox(mixed $stored): array
    {
        if (! is_array($stored)) {
            return is_scalar($stored) ? [ (string) $stored ] : [];
        }
        if (array_is_list($stored)) {
            return array_map(static fn (mixed $key): string => is_scalar($key) ? (string) $key : '', $stored);
        }
        $out = [];
        foreach ($stored as $key => $flag) {
            if (filter_var($flag, FILTER_VALIDATE_BOOLEAN)) {
                $out[] = (string) $key;
            }
        }
        return $out;
    }

    private function decode_media(mixed $stored): mixed
    {
        $gallery = 'gallery' === $this->type;
        if ('both' === $this->value_format) {
            $stored = is_string($stored) ? json_decode($stored, true) : $stored;
            if (! is_array($stored)) {
                return $gallery ? [] : null;
            }
            return $gallery && isset($stored['id']) ? [ $stored ] : $stored;
        }
        $items = self::items($stored);
        if ('id' === $this->value_format) {
            $items = array_map(static fn (string $id): int|string => ctype_digit($id) ? (int) $id : $id, $items);
        }
        return $gallery ? $items : ( $items[0] ?? null );
    }

    /** @return list<array<string, mixed>> */
    private function decode_repeater(mixed $stored): array
    {
        $rows = [];
        foreach (is_array($stored) ? $stored : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $out = [];
            foreach ($row as $key => $item) {
                $child               = $this->children[ (string) $key ] ?? null;
                $out[ (string) $key ] = null === $child ? $item : $child->decode($item);
            }
            $rows[] = $out;
        }
        return $rows;
    }

    /** @return list<string> */
    private static function items(mixed $stored): array
    {
        $list = is_array($stored) ? $stored : explode(',', is_scalar($stored) ? str_replace(' ', '', (string) $stored) : '');
        return array_values(array_filter(array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $list), static fn (string $item): bool => '' !== $item));
    }

    private function refuse(string $code, string $message): never
    {
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- surfaced as a JSON tool error by Integration_Dispatcher, never rendered as HTML.
        throw new Handler_Refusal($code, $message, [ 'field' => $this->name ]);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function flag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    private static function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
