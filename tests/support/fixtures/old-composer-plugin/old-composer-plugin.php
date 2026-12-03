<?php

/**
 * Test fixture for issue #1348: the main file of a plugin that was built
 * with an old Composer and loads before WPMCP, as any active plugin whose
 * directory sorts before ours does. All it does at load is what such a
 * plugin does first: require its own vendor/autoload.php.
 *
 * Not a plugin WordPress can list (no header on purpose): the probes in
 * tests/support/probes require this file themselves.
 */

// phpcs:disable -- a test fixture standing in for third-party code.

require __DIR__ . '/vendor/autoload.php';
