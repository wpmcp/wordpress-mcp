<?php
/**
 * Issue #1274 probe, run by PaidMembershipsProIntegrationTest in its own PHP
 * process: boot WordPress the way a new request does, with Paid Memberships
 * Pro loaded or not as the third argument asks, then ask the pmpro pair
 * whether it is available, before and after the plugin's levels table exists.
 *
 * "Loaded" is what the plugin's main file does while WordPress includes it:
 * it defines PMPRO_VERSION. A deactivated plugin's file is never included,
 * so the constant is absent while the tables it created stay. The suite
 * process cannot show the loaded state, because a constant defined there
 * stays defined for every later test.
 *
 * The table is a TEMPORARY one on this process's own connection: it is gone
 * when the process exits and the suite's database is not changed. Nothing
 * hooks wpmcp_pmpro_active here, so the default decides.
 *
 * Usage: php pmpro-availability.php <wp-tests-config.php> <repo root> <loaded 0|1>
 * Prints one JSON object: loaded, filtered, without_table, with_table, error.
 */

// phpcs:disable -- a standalone test probe, not plugin code.

if (PHP_SAPI !== 'cli' || $argc < 4) {
    exit(2);
}

define('WP_USE_THEMES', false);
define('DISABLE_WP_CRON', true);
define('WP_HTTP_BLOCK_EXTERNAL', true);
if ('1' === $argv[3]) {
    define('PMPRO_VERSION', '3.9.3');
}
$_SERVER['HTTP_HOST']   = 'example.org';
$_SERVER['SERVER_NAME'] = 'example.org';
$_SERVER['REQUEST_URI'] = '/wp-json/';

require $argv[1];
require ABSPATH . 'wp-settings.php';
require $argv[2] . '/vendor/autoload.php';

$out = [
    'loaded'        => defined('PMPRO_VERSION'),
    'filtered'      => false !== has_filter('wpmcp_pmpro_active'),
    'without_table' => null,
    'with_table'    => null,
    'error'         => null,
];

try {
    global $wpdb;
    $pair                 = new \WPMCP\Integrations\Paid_Memberships_Pro_Integration();
    $out['without_table'] = $pair->is_available();

    $wpdb->query('CREATE TEMPORARY TABLE `' . $wpdb->prefix . 'pmpro_membership_levels` (id INT NOT NULL AUTO_INCREMENT, name VARCHAR(255), PRIMARY KEY (id))');
    if ('' !== $wpdb->last_error) {
        throw new \RuntimeException('Could not create the levels table: ' . $wpdb->last_error);
    }
    $out['with_table'] = $pair->is_available();
} catch (\Throwable $e) {
    $out['error'] = get_class($e) . ': ' . $e->getMessage();
}

echo "\n" . json_encode($out);
