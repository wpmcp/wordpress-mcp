<?php

declare(strict_types=1);

namespace WPMCP\Integrations;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Tools\Code\Php_Snippet_Store;
use WPMCP\Tools\CustomCode\Custom_Js_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The checks an HTML, CSS or JS snippet passes before Code_Snippets_Pack
 * stores it (wpmcp-pro#987, #988, #989). PHP snippets keep their own.
 *
 * Code Snippets decides a snippet's type from its scope. Its free version
 * runs PHP and HTML snippets; CSS and JS snippets run only in Code Snippets
 * Pro, so they are refused unless Code Snippets reports a license.
 *
 * All three are code printed raw into pages, so they need the custom code
 * injection opt-in (wpmcp_allow_js_injection, default off) and
 * unfiltered_html, as WPCode activation does. HTML may hold no PHP tag:
 * Code Snippets runs PHP inside an HTML snippet when file-based execution is
 * on, which would get around the PHP checks.
 */
final class Code_Snippet_Types
{
    /** Scope => type, for every scope that is not PHP and can be written here. */
    private const SCOPES = [
        'content'        => 'html',
        'head-content'   => 'html',
        'body-content'   => 'html',
        'footer-content' => 'html',
        'site-css'       => 'css',
        'admin-css'      => 'css',
        'site-head-js'   => 'js',
        'site-footer-js' => 'js',
    ];

    /** Types only Code Snippets Pro runs. */
    private const PAID = [ 'css', 'js' ];

    /** @return list<string> */
    public static function scopes(): array
    {
        return array_keys(self::SCOPES);
    }

    /** The type a scope holds: html, css or js, else php. */
    public static function of(string $scope): string
    {
        return self::SCOPES[ $scope ] ?? 'php';
    }

    /** Whether the installed Code Snippets has this scope. */
    public static function known(string $scope): bool
    {
        $all = [ 'Code_Snippets\Model\Snippet', 'get_all_scopes' ];
        return is_callable($all) && in_array($scope, (array) $all(), true);
    }

    /** Whether this class checks code of the type. */
    public static function covers(string $type): bool
    {
        return in_array($type, self::SCOPES, true);
    }

    /**
     * Refusal for storing code of this type, or null.
     *
     * @return array{code: string, message: string, data: array<string, mixed>}|null
     */
    public static function refusal(string $type, string $code, string $what): ?array
    {
        return self::edition_refusal($type, $what)
            ?? self::permission_refusal($type, $what)
            ?? self::code_refusal($type, $code, $what);
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    private static function edition_refusal(string $type, string $what): ?array
    {
        if (! in_array($type, self::PAID, true) || self::licensed()) {
            return null;
        }
        return self::refuse(
            'code_snippets_pro_required',
            sprintf('Refusing to %s: %s snippets run only in Code Snippets Pro with an active license, and this site does not have that, so the snippet would never run. Nothing was saved.', $what, strtoupper($type)),
            [ 'type' => $type ]
        );
    }

    /** Whether Code Snippets reports that its paid edition is active, which is what runs these types. */
    private static function licensed(): bool
    {
        $plugin    = function_exists('Code_Snippets\code_snippets') ? \Code_Snippets\code_snippets() : null;
        $licensing = is_object($plugin) ? get_object_vars($plugin)['licensing'] ?? null : null;
        return is_object($licensing) && method_exists($licensing, 'is_licensed') && true === $licensing->is_licensed();
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    private static function permission_refusal(string $type, string $what): ?array
    {
        if (! Custom_Js_Guard::is_enabled()) {
            return self::refuse(
                Opt_In_Required::CODE,
                Opt_In_Required::message(
                    sprintf('Custom code injection is disabled, so WPMCP will not %s.', $what),
                    'wpmcp_allow_js_injection',
                    'WPMCP_ALLOW_JS_INJECTION',
                    'AI cannot switch this on.'
                ),
                [ 'filter' => 'wpmcp_allow_js_injection' ]
            );
        }
        if (! Custom_Js_Guard::current_user_can_inject()) {
            return self::refuse(
                'operation_denied',
                sprintf('Refusing to %s: %s code is printed raw into pages, which needs the unfiltered_html capability.', $what, strtoupper($type)),
                [ 'reason' => 'capability', 'capability' => 'unfiltered_html' ]
            );
        }
        return null;
    }

    /** @return array{code: string, message: string, data: array<string, mixed>}|null */
    private static function code_refusal(string $type, string $code, string $what): ?array
    {
        $max = Php_Snippet_Store::max_code_bytes();
        if (strlen($code) > $max) {
            return self::refuse('code_too_large', sprintf('Refusing to %s: the code is larger than %d bytes.', $what, $max));
        }
        $why = match ($type) {
            'html'  => 0 !== preg_match('/<\?/', $code) ? 'an HTML snippet may not contain PHP or XML opening tags. Use a PHP snippet for PHP' : null,
            'css'   => 0 !== preg_match('#<\s*/?\s*(style|script)|<!--|<\?|' . Custom_Js_Guard::CONTROL_BYTES . '#i', $code) ? 'a CSS snippet holds CSS only, without style, script or PHP tags' : null,
            default => Custom_Js_Guard::has_breakout($code) || 0 !== preg_match('/<\?(php|=)/i', $code) ? 'a JS snippet holds JavaScript only, without script tags, HTML comments or PHP tags' : null,
        };
        return null === $why ? null : self::refuse('validation_failed', sprintf('Refusing to %s: %s.', $what, $why), [ 'type' => $type ]);
    }

    /**
     * @param array<string, mixed> $data
     * @return array{code: string, message: string, data: array<string, mixed>}
     */
    private static function refuse(string $code, string $message, array $data = []): array
    {
        return [ 'code' => $code, 'message' => $message, 'data' => $data ];
    }
}
