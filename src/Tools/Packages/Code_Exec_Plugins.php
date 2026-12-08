<?php

declare(strict_types=1);

namespace WPMCP\Tools\Packages;

use WPMCP\MCP\Opt_In_Required;
use WPMCP\Tools\Code\Php_Snippet_Guard;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Plugins that, once active, open what WPMCP's code-only gates keep closed
 * (wpmcp-pro#351): a plugin that runs PHP an admin types in would bypass
 * WPMCP_ALLOW_PHP_EXEC, and a file manager or file editor would bypass
 * wpmcp_enable_fs_writes. activate-plugin and install-plugin's activate
 * step refuse such a plugin until the matching gate is open, so installing
 * and then activating one is not a way around them.
 *
 * Matched by plugin directory, the wordpress.org slug. Sites list more
 * through the wpmcp_code_exec_plugins filter, which adds and never removes.
 */
final class Code_Exec_Plugins
{
    private const PHP   = 'php';
    private const FILES = 'files';

    /** Directory slug => the kind of gate it would open. */
    private const KNOWN = [
        // Run PHP an admin types in.
        'code-snippets'             => self::PHP,
        'insert-headers-and-footers' => self::PHP,
        'insert-php-code-snippet'   => self::PHP,
        'insert-php'                => self::PHP,
        'woody-ad-snippets'         => self::PHP,
        'php-everywhere'            => self::PHP,
        'php-code-widget'           => self::PHP,
        'post-snippets'             => self::PHP,
        'wp-console'                => self::PHP,
        // Edit or upload files on disk.
        'wp-file-manager'           => self::FILES,
        'file-manager-advanced'     => self::FILES,
        'filester'                  => self::FILES,
        'file-manager'              => self::FILES,
        'string-locator'            => self::FILES,
    ];

    /**
     * The opt-in filter that must be open before $plugin_file is activated,
     * or null when it opens no gate.
     */
    public static function gate_for(string $plugin_file): ?string
    {
        $kind = self::listed()[ self::slug($plugin_file) ] ?? null;
        if (self::PHP === $kind) {
            return 'wpmcp_allow_php_exec';
        }
        if (self::FILES === $kind) {
            return 'wpmcp_enable_fs_writes';
        }
        return null;
    }

    /**
     * Refuse activating $plugin_file while the gate it would bypass is closed.
     *
     * @throws Opt_In_Required
     */
    public static function assert_activation_allowed(string $plugin_file): void
    {
        $gate = self::gate_for($plugin_file);
        if (null === $gate) {
            return;
        }
        if ('wpmcp_allow_php_exec' === $gate && ! Php_Snippet_Guard::is_enabled()) {
            throw new Opt_In_Required(
                sprintf('Activating "%s" is refused while PHP execution is off: it runs PHP code entered in wp-admin, which would bypass that gate.', esc_html($plugin_file)),
                'wpmcp_allow_php_exec',
                'WPMCP_ALLOW_PHP_EXEC'
            );
        }
        // The filter Write_File::is_enabled() reads, named directly: the
        // WooCommerce builds ship this class but not the filesystem tools.
        if ('wpmcp_enable_fs_writes' === $gate && true !== (bool) apply_filters('wpmcp_enable_fs_writes', false)) {
            throw new Opt_In_Required(
                sprintf('Activating "%s" is refused while filesystem writes are off: it edits files on disk, which would bypass that gate.', esc_html($plugin_file)),
                'wpmcp_enable_fs_writes'
            );
        }
    }

    /** @return array<string, string> */
    private static function listed(): array
    {
        /**
         * Filters the plugins activate-plugin treats as code runners ('php')
         * or file editors ('files'), by directory slug. Entries can be added;
         * the built-in ones stay whatever the filter returns.
         *
         * @param array<string, string> $plugins Directory slug => 'php' or 'files'.
         */
        /** @var mixed $added */
        $added = apply_filters('wpmcp_code_exec_plugins', self::KNOWN);
        $out   = [];
        foreach (is_array($added) ? $added : [] as $slug => $kind) {
            if (is_string($slug) && in_array($kind, [ self::PHP, self::FILES ], true)) {
                $out[ $slug ] = $kind;
            }
        }

        return array_merge($out, self::KNOWN);
    }

    private static function slug(string $plugin_file): string
    {
        $dir = dirname($plugin_file);
        return '.' === $dir ? basename($plugin_file, '.php') : $dir;
    }
}
