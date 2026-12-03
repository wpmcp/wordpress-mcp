<?php
/**
 * Issue #1348 probe, run by OldComposerClassLoaderTest: one fresh PHP
 * process per request, booting WordPress with WPMCP loaded from wpmcp.php,
 * after another plugin that declared Composer\Autoload\ClassLoader from an
 * old Composer (tests/support/fixtures/old-composer-plugin) or without it,
 * then loading the front page or calling MCP.
 *
 * The suite process cannot show this: PHPUnit itself runs on the current
 * ClassLoader, and a class cannot be declared twice. Like the footprint
 * probe (tests/support/probes/footprint.php), every request runs against
 * tables of its own in the test database (the table prefix is the fourth
 * argument), so what WPMCP writes while it boots stays out of the suite, and
 * the test drops the tables afterwards.
 *
 * Both plugins load at muplugins_loaded, like tests/bootstrap.php loads
 * WPMCP, the other plugin first: WordPress loads active plugins in the order
 * of their paths, and a directory such as modern-events-calendar-lite sorts
 * before ours.
 *
 * Usage: php old-classloader-boot.php <wp-tests-config.php> <repo root> <mode> <table prefix> <old 0|1>
 *   install   wp_install() into the prefixed tables
 *   activate  WPMCP's activation hook (its tables and options)
 *   front     the front-end home page: wp() and the template loader
 *   mcp       MCP initialize, then tools/list, as an administrator
 *   drop      drop every table with the prefix
 * Prints one line: OLD_CLASSLOADER <json>. For front and mcp the record has:
 *   old_classloader        whether the declared ClassLoader lacks getRegisteredLoaders()
 *   classloader_file       the file that declared it
 *   wpmcp_version          WPMCP_VERSION once wpmcp.php has run
 *   adapter_before         whether the bundled MCP Adapter answered class_exists() before plugins_loaded
 *   own_direct             whether a Composer loader that serves WPMCP classes is still registered directly
 *   other_direct           whether the other plugin's loader is still registered directly (null without it)
 *   other_class            whether the other plugin's own class resolves (null without it)
 *   wp_loaded              times wp_loaded fired
 *   html                   front: whether the page was rendered to its closing html tag
 *   initialize, tools_list mcp: the HTTP status of each call
 *   server, tools          mcp: the server name of initialize, the number of tools listed
 */

// phpcs:disable -- a standalone test probe, not plugin code.

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 6) {
    exit(2);
}

[, $config, $root, $mode, $prefix, $old] = $argv;
if (! preg_match('/^[a-z0-9_]+_$/', $prefix)) {
    exit(2);
}

define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
$_SERVER['HTTP_HOST']       = 'example.org';
$_SERVER['SERVER_NAME']     = 'example.org';
$_SERVER['SERVER_PORT']     = '80';
$_SERVER['REQUEST_METHOD']  = 'GET';
$_SERVER['REQUEST_URI']     = '/';
$_SERVER['SCRIPT_NAME']     = '/index.php';
$_SERVER['PHP_SELF']        = '/index.php';
$_SERVER['REMOTE_ADDR']     = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'wpmcp-old-classloader';

if ('drop' === $mode) {
    require $config;
    [$host, $port] = array_pad(explode(':', DB_HOST, 2), 2, null);
    $socket        = null !== $port && ! is_numeric($port) ? $port : null;
    $db            = mysqli_connect($host, DB_USER, DB_PASSWORD, DB_NAME, null === $socket && null !== $port ? (int) $port : 3306, $socket);
    $like          = str_replace('_', '\\_', $prefix) . '%';
    $result        = mysqli_query($db, "SHOW TABLES LIKE '" . mysqli_real_escape_string($db, $like) . "'");
    $dropped       = 0;
    foreach (mysqli_fetch_all($result) as $row) {
        mysqli_query($db, 'DROP TABLE IF EXISTS `' . str_replace('`', '', $row[0]) . '`');
        $dropped++;
    }
    echo 'OLD_CLASSLOADER ' . json_encode(['dropped' => $dropped]) . "\n";
    exit(0);
}

// Hooks before WordPress loads, the way the test library adds them.
$GLOBALS['wp_filter'] = [];
$wpmcp_probe_add      = static function (string $hook, callable $fn, int $priority = 10, int $args = 1): void {
    $GLOBALS['wp_filter'][ $hook ][ $priority ][] = ['function' => $fn, 'accepted_args' => $args];
};
// No network, and no mail from wp_install().
$wpmcp_probe_add('pre_http_request', static fn () => new \WP_Error('http_request_failed', 'blocked by the old ClassLoader probe'), PHP_INT_MAX);
$wpmcp_probe_add('pre_wp_mail', static fn () => true);

if ('install' === $mode) {
    define('WP_INSTALLING', true);
    require $config;
    $table_prefix = $prefix;
    require ABSPATH . 'wp-settings.php';
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $result = wp_install('Old ClassLoader', 'admin', 'admin@example.org', true, '', 'password');
    echo 'OLD_CLASSLOADER ' . json_encode(['user_id' => (int) $result['user_id']]) . "\n";
    exit(0);
}

if (in_array($mode, ['mcp', 'activate'], true)) {
    $wpmcp_probe_add('determine_current_user', static fn () => 1, PHP_INT_MAX);
}
if ('mcp' === $mode) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['REQUEST_URI']    = '/?rest_route=/mcp/wpmcp-server';
}
if ('front' === $mode) {
    define('WP_USE_THEMES', true);
}

$record = [];
$wpmcp_probe_add('muplugins_loaded', static function () use ($root, $old, &$record): void {
    $other = null;
    if ('1' === $old) {
        require $root . '/tests/support/fixtures/old-composer-plugin/old-composer-plugin.php';
        $other = $GLOBALS['wpmcp_old_composer_fixture_loader'];
    }

    require $root . '/wpmcp.php';

    // Read here, while plugins are still loading: plugins_loaded has not fired.
    $own_direct = false;
    foreach ((array) spl_autoload_functions() as $function) {
        if (
            is_array($function)
            && $function[0] instanceof \Composer\Autoload\ClassLoader
            && $function[0] !== $other
            && false !== $function[0]->findFile('WPMCP\\Plugin')
        ) {
            $own_direct = true;
        }
    }
    $record = [
        'old_classloader'  => ! method_exists('Composer\\Autoload\\ClassLoader', 'getRegisteredLoaders'),
        'classloader_file' => (new \ReflectionClass('Composer\\Autoload\\ClassLoader'))->getFileName(),
        'wpmcp_version'    => defined('WPMCP_VERSION') ? WPMCP_VERSION : null,
        'adapter_before'   => class_exists('WP\\MCP\\Core\\McpAdapter'),
        'own_direct'       => $own_direct,
        'other_direct'     => null === $other ? null : in_array([ $other, 'loadClass' ], (array) spl_autoload_functions(), true),
        'other_class'      => null === $other ? null : class_exists('Wpmcp_Old_Composer_Fixture\\Probe'),
    ];
});

require $config;
$table_prefix = $prefix;
ob_start();
require ABSPATH . 'wp-settings.php';

switch ($mode) {
    case 'activate':
        do_action('activate_' . plugin_basename(WPMCP_FILE), false);
        break;

    case 'front':
        wp();
        require ABSPATH . WPINC . '/template-loader.php';
        break;

    case 'mcp':
        define('REST_REQUEST', true);
        $send = static function (array $message, string $session = ''): \WP_REST_Response {
            $request = new \WP_REST_Request('POST', '/mcp/wpmcp-server');
            $request->set_header('Content-Type', 'application/json');
            $request->set_header('Accept', 'application/json, text/event-stream');
            if ('' !== $session) {
                $request->set_header('Mcp-Session-Id', $session);
            }
            $request->set_body((string) json_encode($message));
            // rest_post_dispatch as WP_REST_Server::serve_request() applies it: the
            // adapter sends the session id through that filter.
            return rest_ensure_response(apply_filters('rest_post_dispatch', rest_ensure_response(rest_do_request($request)), rest_get_server(), $request));
        };
        $init    = $send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'wpmcp-old-classloader', 'version' => '1'],
        ]]);
        $hello   = json_decode((string) wp_json_encode($init->get_data()), true);
        $headers = array_change_key_case($init->get_headers(), CASE_LOWER);
        $session = (string) ($headers['mcp-session-id'] ?? '');
        $list    = $send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], $session);
        $data    = json_decode((string) wp_json_encode($list->get_data()), true);

        $record['initialize'] = $init->get_status();
        $record['server']     = is_array($hello) ? ($hello['result']['serverInfo']['name'] ?? null) : null;
        $record['tools_list'] = $list->get_status();
        $record['tools']      = is_array($data) && is_array($data['result']['tools'] ?? null) ? count($data['result']['tools']) : -1;
        break;
}

$page = (string) ob_get_clean();
if ('front' === $mode) {
    $record['html'] = false !== stripos($page, '</html>');
}
$record['wp_loaded'] = did_action('wp_loaded');

echo "\nOLD_CLASSLOADER " . json_encode($record) . "\n";
exit(0);
