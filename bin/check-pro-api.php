#!/usr/bin/env php
<?php

/**
 * The free API Pro relies on (wpmcp-pro#559, part of #7): fails when a free
 * symbol listed in tools/pro-api/pro-api.json (bin/pro-api-manifest.php)
 * disappears or changes its signature incompatibly. It needs no pro/
 * checkout, so it runs in the public repo's hook and CI.
 *
 *   php bin/check-pro-api.php      # composer check:pro-api
 *
 * A break is: a class, constant or method gone; a parameter removed or
 * renamed; a higher required parameter count; a changed parameter or
 * return type; a changed static, variadic or by-reference flag; a class
 * that loaded when the manifest was made and no longer does. New methods,
 * new constants and new optional parameters are fine. One line per break,
 * naming the manifest entry.
 *
 * When a break is intended (Pro was changed with it), regenerate the
 * manifest with a pro/ checkout: php bin/pro-api-manifest.php.
 *
 * Exit 0 when nothing breaks, 1 on a break, 2 when the manifest or the
 * WordPress stubs (bash bin/standard.sh --install) are missing.
 */

declare(strict_types=1);

require_once __DIR__ . '/pro-api-reflect.php';

$wpmcp_root     = dirname(__DIR__);
$wpmcp_manifest = $wpmcp_root . '/tools/pro-api/pro-api.json';
$wpmcp_stubs    = $wpmcp_root . '/tools/standard/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';
if (! is_file($wpmcp_manifest)) {
    fwrite(STDERR, "check-pro-api: tools/pro-api/pro-api.json is missing; run php bin/pro-api-manifest.php with pro/ checked out\n");
    exit(2);
}
if (! is_file($wpmcp_stubs)) {
    fwrite(STDERR, "check-pro-api: the WordPress stubs are missing; run bash bin/standard.sh --install\n");
    exit(2);
}
$wpmcp_listed = json_decode((string) file_get_contents($wpmcp_manifest), true);
if (! is_array($wpmcp_listed) || ! is_array($wpmcp_listed['classes'] ?? null)) {
    fwrite(STDERR, "check-pro-api: tools/pro-api/pro-api.json is not a manifest\n");
    exit(2);
}

wpmcp_pro_api_load($wpmcp_root, $wpmcp_stubs);

/**
 * The breaks between one manifest method and the current one.
 *
 * @param array<string, mixed> $was
 * @param array<string, mixed> $now
 * @return list<string>
 */
function wpmcp_method_breaks(array $was, array $now): array
{
    $breaks = [];
    if (($was['static'] ?? null) !== ($now['static'] ?? null)) {
        $breaks[] = 'static changed from ' . var_export($was['static'] ?? null, true) . ' to ' . var_export($now['static'] ?? null, true);
    }
    if ((int) ($now['required'] ?? 0) > (int) ($was['required'] ?? 0)) {
        $breaks[] = 'required parameters went from ' . (int) ($was['required'] ?? 0) . ' to ' . (int) ($now['required'] ?? 0);
    }
    if (($was['return'] ?? null) !== ($now['return'] ?? null)) {
        $breaks[] = 'return type changed from ' . var_export($was['return'] ?? null, true) . ' to ' . var_export($now['return'] ?? null, true);
    }
    $was_params = is_array($was['params'] ?? null) ? array_values($was['params']) : [];
    $now_params = is_array($now['params'] ?? null) ? array_values($now['params']) : [];
    foreach ($was_params as $i => $param) {
        $name = is_array($param) ? (string) ($param['name'] ?? '') : '';
        $cur  = $now_params[ $i ] ?? null;
        if (! is_array($cur)) {
            $breaks[] = "parameter #{$i} \${$name} removed";
            continue;
        }
        if ($name !== ($cur['name'] ?? null)) {
            $breaks[] = "parameter #{$i} \${$name} renamed to \$" . (string) ($cur['name'] ?? '');
        }
        if (($param['type'] ?? null) !== ($cur['type'] ?? null)) {
            $breaks[] = "parameter \${$name} type changed from " . var_export($param['type'] ?? null, true) . ' to ' . var_export($cur['type'] ?? null, true);
        }
        foreach (['variadic', 'by_reference'] as $flag) {
            if (($param[ $flag ] ?? false) !== ($cur[ $flag ] ?? false)) {
                $breaks[] = "parameter \${$name} {$flag} changed";
            }
        }
    }
    return $breaks;
}

$wpmcp_breaks = [];
foreach ($wpmcp_listed['classes'] as $wpmcp_class => $wpmcp_was) {
    $wpmcp_class = (string) $wpmcp_class;
    $wpmcp_was   = is_array($wpmcp_was) ? $wpmcp_was : [];
    $wpmcp_path  = wpmcp_class_path($wpmcp_class);
    if ('' === $wpmcp_path || ! is_file($wpmcp_root . '/src/' . $wpmcp_path)) {
        $wpmcp_breaks[] = "{$wpmcp_class}: class gone (no src/{$wpmcp_path})";
        continue;
    }
    if (false === ($wpmcp_was['loadable'] ?? true)) {
        continue;
    }
    $wpmcp_now = wpmcp_reflect($wpmcp_class);
    if (false === ($wpmcp_now['loadable'] ?? true)) {
        $wpmcp_breaks[] = "{$wpmcp_class}: no longer loads (class renamed in its file, or a new dependency outside WPMCP)";
        continue;
    }
    $wpmcp_now_constants = is_array($wpmcp_now['constants'] ?? null) ? $wpmcp_now['constants'] : [];
    foreach ((array) ($wpmcp_was['constants'] ?? []) as $wpmcp_constant) {
        if (! in_array($wpmcp_constant, $wpmcp_now_constants, true)) {
            $wpmcp_breaks[] = "{$wpmcp_class}::{$wpmcp_constant}: constant gone or no longer public";
        }
    }
    $wpmcp_now_methods = is_array($wpmcp_now['methods'] ?? null) ? $wpmcp_now['methods'] : [];
    foreach ((array) ($wpmcp_was['methods'] ?? []) as $wpmcp_method => $wpmcp_sig) {
        $wpmcp_cur = $wpmcp_now_methods[ $wpmcp_method ] ?? null;
        if (! is_array($wpmcp_cur)) {
            $wpmcp_breaks[] = "{$wpmcp_class}::{$wpmcp_method}(): method gone or no longer public";
            continue;
        }
        foreach (wpmcp_method_breaks(is_array($wpmcp_sig) ? $wpmcp_sig : [], $wpmcp_cur) as $wpmcp_break) {
            $wpmcp_breaks[] = "{$wpmcp_class}::{$wpmcp_method}(): {$wpmcp_break}";
        }
    }
}

if ([] !== $wpmcp_breaks) {
    fwrite(STDERR, 'check-pro-api: ' . count($wpmcp_breaks) . " break(s) in the free API Pro uses (tools/pro-api/pro-api.json):\n");
    foreach ($wpmcp_breaks as $wpmcp_break) {
        fwrite(STDERR, "  {$wpmcp_break}\n");
    }
    fwrite(STDERR, "check-pro-api: keep the old signature, or change Pro with it and regenerate the manifest (php bin/pro-api-manifest.php).\n");
    exit(1);
}
fwrite(STDERR, 'check-pro-api: ok (' . count($wpmcp_listed['classes']) . " classes)\n");
exit(0);
