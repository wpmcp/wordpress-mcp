<?php

declare(strict_types=1);

namespace WPMCP\Tools\Context;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Reads the `checks` and `checks_only` arguments of get-rendered-html
 * (issue #1886). Everything is validated before anything is fetched, and a
 * check that is not understood refuses the call: a dropped check would read
 * as one that passed. The ability's input schema states the same limits; this
 * class holds for callers that reach the handler another way.
 */
final class Page_Check_Input
{
    public const TYPES      = ['h1_equals', 'text_absent', 'text_contains', 'link_equals', 'title_equals'];
    public const MAX_CHECKS = 10;
    public const MAX_VALUE  = 200;
    public const MAX_HREF   = 512;

    /**
     * @param list<array{type:string,value:string,href:?string}> $checks
     */
    private function __construct(public readonly array $checks, public readonly bool $only)
    {
    }

    /**
     * The ability's input schema for both arguments.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function schema_properties(): array
    {
        return [
            'checks'      => [
                'type'     => 'array',
                'minItems' => 1,
                'maxItems' => self::MAX_CHECKS,
                'items'    => [
                    'type'                 => 'object',
                    'properties'           => [
                        'type'  => ['type' => 'string', 'enum' => self::TYPES],
                        'value' => ['type' => 'string', 'maxLength' => self::MAX_VALUE],
                        'href'  => ['type' => 'string', 'maxLength' => self::MAX_HREF],
                    ],
                    'required'             => ['type', 'value'],
                    'additionalProperties' => false,
                ],
            ],
            'checks_only' => ['type' => 'boolean'],
        ];
    }

    /**
     * The validated request, or null when the call asks for no checks.
     *
     * @param array<array-key,mixed> $args The ability's arguments.
     * @throws \InvalidArgumentException When a check or a combination is invalid.
     */
    public static function from_args(array $args): ?self
    {
        $only = self::flag($args, 'checks_only');
        if (! array_key_exists('checks', $args)) {
            if ($only) {
                throw new \InvalidArgumentException('checks_only needs checks.');
            }
            return null;
        }

        $raw = $args['checks'];
        if (! is_array($raw) || ! array_is_list($raw) || [] === $raw || count($raw) > self::MAX_CHECKS) {
            throw new \InvalidArgumentException(esc_html(sprintf('checks must be a list of 1 to %d checks.', self::MAX_CHECKS)));
        }

        foreach (['chunk', 'offset'] as $key) {
            if (! in_array($args[ $key ] ?? 0, [0, 0.0, '0', '', false], true)) {
                throw new \InvalidArgumentException(esc_html(sprintf('checks read the whole page; do not pass %s with them.', $key)));
            }
        }
        if ($only) {
            foreach (['strip_scripts', 'text_only', 'render_map'] as $key) {
                if (self::flag($args, $key)) {
                    throw new \InvalidArgumentException(esc_html(sprintf('checks_only returns no page content; do not pass %s with it.', $key)));
                }
            }
        }

        $checks = [];
        foreach ($raw as $index => $check) {
            $checks[] = self::check($index, $check);
        }
        return new self($checks, $only);
    }

    /**
     * @return array{type:string,value:string,href:?string}
     */
    private static function check(int $index, mixed $check): array
    {
        if (! is_array($check)) {
            self::refuse($index, 'must be an object with type and value');
        }
        $type = $check['type'] ?? null;
        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            self::refuse($index, 'type must be one of ' . implode(', ', self::TYPES));
        }

        $is_link = 'link_equals' === $type;
        $allowed = $is_link ? ['type', 'value', 'href'] : ['type', 'value'];
        if ([] !== array_diff(array_map('strval', array_keys($check)), $allowed)) {
            self::refuse($index, sprintf('%s takes only %s', $type, implode(', ', $allowed)));
        }

        $value = $check['value'] ?? null;
        $value = is_string($value) && mb_strlen($value, 'UTF-8') <= self::MAX_VALUE ? Page_Check_Text::normalise($value) : null;
        if (null === $value || '' === $value) {
            self::refuse($index, sprintf('value must be text of 1 to %d characters', self::MAX_VALUE));
        }

        if (self::is_markup($value)) {
            self::refuse($index, 'value must be the text a visitor reads, without HTML tags or entities');
        }

        return ['type' => $type, 'value' => $value, 'href' => $is_link ? self::href($index, $check['href'] ?? null) : null];
    }

    /**
     * Whether a value holds an HTML tag or a character reference rather than
     * the text a visitor reads. "5 < 6", "A<B", "AT&T" and "Q&A;" are text;
     * "<b>", "&amp;", "&#169;" and the legacy "&copy " a browser also decodes
     * are not.
     */
    private static function is_markup(string $value): bool
    {
        if (1 === preg_match('/<[a-z!\/][^<>]*>/i', $value)) {
            return true;
        }
        // A reference a browser decodes anywhere ("&#150;", "&amp;", "&copy 2024"), or a legacy name
        // run into digits or "=" ("&copy2026"). A legacy name run into letters ("News&notes") is read as words.
        if (class_exists(\WP_HTML_Decoder::class)) {
            return \WP_HTML_Decoder::decode_attribute($value) !== $value
                || (1 === preg_match('/&[a-z]+[\d=]/i', $value) && \WP_HTML_Decoder::decode_text_node($value) !== $value);
        }
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $value
            || 1 === preg_match('/&(?:amp|lt|gt|quot|nbsp|copy|reg)(?![a-z0-9;])/i', $value);
    }

    /** A root-relative path or an absolute http(s) URL, kept exactly as given. */
    private static function href(int $index, mixed $href): string
    {
        if (! is_string($href) || '' === $href || mb_strlen($href, 'UTF-8') > self::MAX_HREF || 1 !== preg_match('/^[^\s\x00-\x1F\x7F\\\\]+$/u', $href)) {
            self::refuse($index, sprintf('href must be a URL of 1 to %d characters without spaces', self::MAX_HREF));
        }
        if ('/' === $href[0] && ! str_starts_with($href, '//')) {
            return $href;
        }
        $parts = wp_parse_url($href);
        if (
            ! is_array($parts)
            || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || '' === ($parts['host'] ?? '')
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            self::refuse($index, 'href must be a path starting with / or an absolute http(s) URL');
        }
        return $href;
    }

    /** @param array<array-key,mixed> $args */
    private static function flag(array $args, string $key): bool
    {
        $value = $args[ $key ] ?? false;
        if (is_bool($value)) {
            return $value;
        }
        $word = is_scalar($value) ? strtolower((string) $value) : 'invalid';
        if (! in_array($word, ['', '0', '1', 'true', 'false'], true)) {
            throw new \InvalidArgumentException(esc_html(sprintf('%s must be true or false.', $key)));
        }
        return in_array($word, ['1', 'true'], true);
    }

    /** Names the check by position only: its text is never echoed back. */
    private static function refuse(int $index, string $why): never
    {
        throw new \InvalidArgumentException(esc_html(sprintf('checks[%d]: %s.', $index, $why)));
    }
}
