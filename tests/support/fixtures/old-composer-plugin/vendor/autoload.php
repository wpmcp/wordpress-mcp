<?php

/**
 * Test fixture for issue #1348: what the vendor/autoload.php of a plugin
 * built with Composer 1.x does. It declares Composer\Autoload\ClassLoader
 * from its own copy unless a plugin loaded earlier already declared one,
 * builds one loader for the plugin's classes, prepends it to the autoload
 * stack, and returns that same loader on every include.
 */

// phpcs:disable -- a test fixture standing in for third-party code.

if (isset($GLOBALS['wpmcp_old_composer_fixture_loader'])) {
    return $GLOBALS['wpmcp_old_composer_fixture_loader'];
}

if (! class_exists('Composer\\Autoload\\ClassLoader', false)) {
    require __DIR__ . '/composer/ClassLoader.php';
}

$loader = new \Composer\Autoload\ClassLoader();
$loader->setPsr4('Wpmcp_Old_Composer_Fixture\\', array(dirname(__DIR__) . '/src'));
$loader->register(true);

$GLOBALS['wpmcp_old_composer_fixture_loader'] = $loader;

return $loader;
