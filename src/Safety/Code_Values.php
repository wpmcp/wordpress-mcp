<?php

declare(strict_types=1);

namespace WPMCP\Safety;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The strings a Code_Fields implementation lists. Pure functions.
 * @api pro
 */
final class Code_Values
{
    /**
     * A code value as Code_Fields::code() lists it: the kind of place, a NUL byte, the code.
     *
     * @api pro
     */
    public static function of(string $kind, string $code): string
    {
        return $kind . "\0" . $code;
    }

    /**
     * The tag an attribute pair prints as, for Code_Fields::markup(). An
     * anchor, so kses judges a URL value's protocol as well as the name.
     * @api pro
     */
    public static function attribute(string $name, string $value): string
    {
        return strtr('<a NAME="VALUE"></a>', ['NAME' => $name, 'VALUE' => esc_attr($value)]);
    }

    /**
     * The tag an attribute prints as when the builder prints its value
     * without escaping it, for Code_Fields::markup(): a quote in the value
     * then closes the attribute and opens another.
     * @api pro
     */
    public static function raw_attribute(string $name, string $value): string
    {
        return strtr('<a NAME="VALUE"></a>', ['NAME' => $name, 'VALUE' => $value]);
    }

    /**
     * The element a stored tag name opens, for Code_Fields::markup(): a
     * builder that prints the name as given turns its element into a
     * script with 'script', or adds attributes with a name that holds them.
     * @api pro
     */
    public static function element(string $tag): string
    {
        return '<' . $tag . '></' . $tag . '>';
    }

    /**
     * A structured style value (a colour, a size, a background) as code, for
     * Code_Fields::code(), when it does more than set its property: it closes
     * its rule or opens a new one, closes the style element, imports a
     * stylesheet, runs an expression or loads a file from another host. A
     * value that only sets its property gives null and stays editable.
     * @api pro
     */
    public static function css_value(string $kind, string $value): ?string
    {
        return self::css_breaks_out($value) ? self::of($kind, $value) : null;
    }

    /**
     * A selector a builder prints raw in front of its rule (a custom
     * selector, a CSS id) as code, for Code_Fields::code(), when it does more
     * than name what the rule styles: what css_value() refuses, and a ";" or
     * "@" that ends the rule's prelude or starts an at-rule (wpmcp-pro#983).
     * A selector that only names elements gives null and stays editable.
     * @api pro
     */
    public static function css_selector(string $kind, string $value): ?string
    {
        return self::css_breaks_out($value) || false !== strpbrk(self::css_text($value), ';@') ? self::of($kind, $value) : null;
    }

    /**
     * CSS as the parser reads it, lower case: comments dropped and escapes
     * decoded, since both hide a function name or a brace from a plain
     * search.
     */
    private static function css_text(string $value): string
    {
        $css = (string) preg_replace('~/\*.*?(\*/|$)~s', '', $value);
        $css = (string) preg_replace_callback(
            '~\\\\([0-9a-fA-F]{1,6})\s?|\\\\(.)~s',
            // Only ASCII can spell a function name or a brace; anything else reads as a letter.
            static fn (array $m): string => '' === $m[1] ? $m[2] : (hexdec($m[1]) < 0x80 ? chr((int) hexdec($m[1])) : 'x'),
            $css
        );

        return strtolower($css);
    }

    private static function css_breaks_out(string $value): bool
    {
        // The HTML parser ends a style element at "</" whatever CSS says.
        if (false !== strpos($value, '</')) {
            return true;
        }
        $css = self::css_text($value);
        if (strpbrk($css, '{}') !== false || false !== strpos($css, '@import') || false !== strpos($css, 'expression(')) {
            return true;
        }
        preg_match_all('~\b(?:url|src)\(\s*([\'"]?)(.*?)\1\s*\)~s', $css, $calls);
        $targets = $calls[2];
        if (false !== strpos($css, 'image-set(')) {
            preg_match_all('~([\'"])(.*?)\1~s', $css, $strings);
            $targets = array_merge($targets, $strings[2]);
        }
        foreach ($targets as $target) {
            if (! self::local_url(trim($target))) {
                return true;
            }
        }

        // A url( the pattern above could not read (unbalanced quotes) is not trusted.
        return preg_match_all('~\b(?:url|src)\(~', $css) > count($calls[0]);
    }

    /**
     * A relative path, a fragment, or a URL on this site's own host. Read as
     * a browser reads it (the URL standard): leading and trailing control
     * characters and spaces dropped, tabs and newlines anywhere dropped, and
     * a backslash taken as a slash, so /\host and \\host name another host
     * (wpmcp-pro#784).
     */
    private static function local_url(string $url): bool
    {
        $url = str_replace('\\', '/', str_replace(["\t", "\n", "\r"], '', trim($url, "\x00..\x20")));
        if (1 !== preg_match('~^([a-z][a-z0-9+.-]*:|//)~', $url)) {
            return true;
        }
        $host = wp_parse_url(0 === strpos($url, '//') ? 'https:' . $url : $url, PHP_URL_HOST);
        $home = wp_parse_url(home_url(), PHP_URL_HOST);

        return (str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, '//'))
            && is_string($host) && is_string($home) && strtolower($host) === strtolower($home);
    }
}
