<?php
/**
 * Issue #1348 probe, run by OldComposerClassLoaderTest in its own PHP
 * process: apply src/adapter-guard.php to this checkout's own vendor/, the
 * way wpmcp.php does right after its autoloader, in a request where another
 * plugin already declared Composer\Autoload\ClassLoader from an old Composer
 * (tests/support/fixtures/old-composer-plugin), or did not.
 *
 * The suite process cannot show this: PHPUnit itself runs on the current
 * ClassLoader, and a class cannot be declared twice. No WordPress and no
 * database here, so the probe also runs on the multisite leg.
 *
 * Usage: php old-classloader-guard.php <repo root> <old 0|1>
 * Prints one JSON object:
 *   old_classloader   whether the declared ClassLoader lacks getRegisteredLoaders()
 *   classloader_file  the file that declared it
 *   first, second     what the guard returned on its first and second call
 *   own_direct        whether our loader is still registered directly
 *   last_is_closure   whether the last autoloader in the stack is a closure (the gated one)
 *   other_direct      whether the other plugin's loader is still registered directly (null without it)
 *   other_class       whether the other plugin's own class still resolves (null without it)
 *   shared_before     whether a WP\McpSchema class resolved before plugins_loaded
 *   own_before        whether a WPMCP class resolved before plugins_loaded
 *   shared_after      whether the WP\McpSchema class resolved after plugins_loaded
 */

// phpcs:disable -- a standalone test probe, not plugin code.

if (PHP_SAPI !== 'cli' || $argc < 3) {
    exit(2);
}

[, $root, $old] = $argv;

// The other plugin first: its directory sorts before ours.
$other = null;
if ('1' === $old) {
    require $root . '/tests/support/fixtures/old-composer-plugin/old-composer-plugin.php';
    $other = $GLOBALS['wpmcp_old_composer_fixture_loader'];
}

// What wpmcp.php does next. Before ABSPATH exists, so that the "files"
// entries of our vendor/ (the licensing SDK) stand down without WordPress.
$own = require $root . '/vendor/autoload.php';

define('ABSPATH', sys_get_temp_dir() . '/');

// plugins_loaded has fired once the probe says so.
$GLOBALS['wpmcp_probe_actions'] = [];
function did_action($hook)
{
    return $GLOBALS['wpmcp_probe_actions'][ $hook ] ?? 0;
}

require_once $root . '/src/adapter-guard.php';

$out = [
    'old_classloader'  => ! method_exists('Composer\\Autoload\\ClassLoader', 'getRegisteredLoaders'),
    'classloader_file' => (new \ReflectionClass('Composer\\Autoload\\ClassLoader'))->getFileName(),
];

$out['first']  = wpmcp_prefer_shared_mcp_adapter($root . '/vendor');
$out['second'] = wpmcp_prefer_shared_mcp_adapter($root . '/vendor');

$functions              = spl_autoload_functions();
$out['own_direct']      = in_array([ $own, 'loadClass' ], $functions, true);
$out['last_is_closure'] = end($functions) instanceof \Closure;
$out['other_direct']    = null === $other ? null : in_array([ $other, 'loadClass' ], $functions, true);
$out['other_class']     = null === $other ? null : class_exists('Wpmcp_Old_Composer_Fixture\\Probe');

// Two classes that load without WordPress: a constants class of the schema
// package (a shared namespace) and an exception of ours.
$out['shared_before'] = class_exists('WP\\McpSchema\\Common\\McpConstants');
$out['own_before']    = class_exists('WPMCP\\Kernel\\Container_Error');

$GLOBALS['wpmcp_probe_actions']['plugins_loaded'] = 1;
$out['shared_after'] = class_exists('WP\\McpSchema\\Common\\McpConstants');

echo "\n" . json_encode($out);
