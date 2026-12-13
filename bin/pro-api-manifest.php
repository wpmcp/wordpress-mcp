#!/usr/bin/env php
<?php

/**
 * The free symbols Pro uses (wpmcp-pro#557, part of #7): writes
 * tools/pro-api/pro-api.json, so a free change can be checked against what
 * the Pro code calls without a pro/ checkout (bin/check-pro-api.php,
 * wpmcp-pro#559).
 *
 *   php bin/pro-api-manifest.php            # regenerate (needs pro/ checked out)
 *   php bin/pro-api-manifest.php --check    # exit 1 when the committed file is stale
 *
 * It reads the PHP tokens of every file under pro/src and pro/modules and
 * collects the WPMCP class names they reference: `use` imports (aliases and
 * group imports included), fully qualified and qualified names, and the
 * unqualified names used with `new`, `::`, `extends`, `implements`,
 * `instanceof` and `catch` or as a parameter or return type, resolved against the file's namespace and imports
 * (Pro classes keep the free WPMCP\ namespaces, so a same-namespace free class
 * needs no import). A name counts as free when its file exists under src/
 * (WPMCP\ maps to src/, as in composer.json) and not under pro/src/.
 *
 * Each free class is loaded with the WordPress stubs (tools/standard/vendor,
 * `bash bin/standard.sh --install`) and a src/-only autoloader, then reflected:
 * its public constants (names) and its public methods declared in WPMCP code
 * (static flag, parameters with name, type, default, variadic and
 * by-reference flags, required count, return type; a parameter past the
 * required count is optional). A class that cannot load
 * without a third-party plugin (a parent class from Elementor, say) is listed
 * with `loadable: false`. The file names symbols only and copies no Pro code.
 *
 * Exit 0 when written (or, with --check, current), 1 when --check finds it
 * stale, 2 on bad usage or a missing pro/ or stubs.
 */

declare(strict_types=1);

$wpmcp_root   = dirname(__DIR__);
$wpmcp_out    = $wpmcp_root . '/tools/pro-api/pro-api.json';
$wpmcp_check  = in_array('--check', array_slice($argv, 1), true);
$wpmcp_unknown = array_diff(array_slice($argv, 1), ['--check']);
if ([] !== $wpmcp_unknown) {
    fwrite(STDERR, "usage: php bin/pro-api-manifest.php [--check]\n");
    exit(2);
}
if (! is_dir($wpmcp_root . '/pro/src')) {
    fwrite(STDERR, "pro-api-manifest: pro/ is not checked out (git submodule update --init pro)\n");
    exit(2);
}
$wpmcp_stubs = $wpmcp_root . '/tools/standard/vendor/php-stubs/wordpress-stubs/wordpress-stubs.php';
if (! is_file($wpmcp_stubs)) {
    fwrite(STDERR, "pro-api-manifest: the WordPress stubs are missing; run bash bin/standard.sh --install\n");
    exit(2);
}

/** @return list<string> PHP files under $dir, sorted */
function wpmcp_php_files(string $dir): array
{
    if (! is_dir($dir)) {
        return [];
    }
    $files = [];
    $it    = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && 'php' === $file->getExtension()) {
            $files[] = $file->getPathname();
        }
    }
    sort($files);
    return $files;
}

/**
 * The WPMCP class names one file references, fully qualified without the
 * leading backslash.
 *
 * @return list<string>
 */
function wpmcp_referenced_names(string $code): array
{
    $tokens = array_values(array_filter(
        token_get_all($code),
        static fn ($t): bool => ! (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))
    ));
    $namespace = '';
    $imports   = [];
    $names     = [];
    $depth     = 0;
    $count     = count($tokens);
    $name_ids  = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
    $resolve   = static function (string $name) use (&$namespace, &$imports): string {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        $first = explode('\\', $name)[0];
        if (isset($imports[ strtolower($first) ])) {
            return $imports[ strtolower($first) ] . substr($name, strlen($first));
        }
        return ('' === $namespace ? '' : $namespace . '\\') . $name;
    };
    for ($i = 0; $i < $count; $i++) {
        $t = $tokens[ $i ];
        if ('{' === $t || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ('}' === $t) {
            $depth--;
            continue;
        }
        if (! is_array($t)) {
            continue;
        }
        if (T_NAMESPACE === $t[0] && isset($tokens[ $i + 1 ]) && is_array($tokens[ $i + 1 ]) && in_array($tokens[ $i + 1 ][0], [T_STRING, T_NAME_QUALIFIED], true)) {
            $namespace = $tokens[ $i + 1 ][1];
            $imports   = [];
            $i++;
            continue;
        }
        if (T_USE === $t[0] && 0 === $depth) {
            // use A\B [as C], D\E;  use A\{B, C as D};  (use function/const: skipped)
            $j = $i + 1;
            if (isset($tokens[ $j ]) && is_array($tokens[ $j ]) && in_array($tokens[ $j ][1], ['function', 'const'], true)) {
                continue;
            }
            $prefix = '';
            $current = '';
            for (; $j < $count && ';' !== $tokens[ $j ]; $j++) {
                $u = $tokens[ $j ];
                if (is_array($u) && in_array($u[0], $name_ids, true) && '' === $current) {
                    $current = ltrim($u[1], '\\');
                } elseif (is_array($u) && T_NS_SEPARATOR === $u[0]) {
                    $prefix = $current . '\\';
                    $current = '';
                } elseif ('{' === $u) {
                    $prefix  = rtrim('' === $current ? $prefix : $current, '\\') . '\\';
                    $current = '';
                } elseif (is_array($u) && T_AS === $u[0] && isset($tokens[ $j + 1 ]) && is_array($tokens[ $j + 1 ])) {
                    $imports[ strtolower($tokens[ $j + 1 ][1]) ] = $prefix . $current;
                    $names[] = $prefix . $current;
                    $current = '';
                    $j++;
                } elseif (',' === $u || '}' === $u) {
                    if ('' !== $current) {
                        $full = $prefix . $current;
                        $imports[ strtolower((string) substr(strrchr('\\' . $full, '\\') ?: '', 1)) ] = $full;
                        $names[] = $full;
                    }
                    $current = '';
                }
            }
            if ('' !== $current) {
                $full = $prefix . $current;
                $imports[ strtolower((string) substr(strrchr('\\' . $full, '\\') ?: '', 1)) ] = $full;
                $names[] = $full;
            }
            $i = $j;
            continue;
        }
        if (T_NAME_FULLY_QUALIFIED === $t[0] || T_NAME_QUALIFIED === $t[0]) {
            $names[] = $resolve($t[1]);
            continue;
        }
        if (T_STRING === $t[0]) {
            $prev = $tokens[ $i - 1 ] ?? null;
            $next = $tokens[ $i + 1 ] ?? null;
            $after_keyword = is_array($prev) && in_array($prev[0], [T_NEW, T_EXTENDS, T_IMPLEMENTS, T_INSTANCEOF], true);
            $in_list = (',' === $prev || '(' === $prev || '|' === $prev) && wpmcp_in_class_list($tokens, $i);
            $static = is_array($next) && T_DOUBLE_COLON === $next[0];
            // A type: `Foo $x`, `?Foo`, or a return type `): Foo`.
            $type = (is_array($next) && in_array($next[0], [T_VARIABLE, T_ELLIPSIS], true)) || '?' === $prev
                || (':' === $prev && ')' === ($tokens[ $i - 2 ] ?? null));
            if (($after_keyword || $static || $in_list || $type) && ! in_array(strtolower($t[1]), ['self', 'static', 'parent'], true)) {
                $names[] = $resolve($t[1]);
            }
        }
    }
    return array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'WPMCP\\')));
}

/**
 * Whether the identifier at $i sits in an `implements A, B` list or a
 * `catch (A | B $e)` clause.
 *
 * @param list<mixed> $tokens
 */
function wpmcp_in_class_list(array $tokens, int $i): bool
{
    for ($k = $i - 1; $k >= 0 && $k > $i - 40; $k--) {
        $t = $tokens[ $k ];
        if (is_array($t) && in_array($t[0], [T_IMPLEMENTS, T_CATCH], true)) {
            return true;
        }
        if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        if (in_array($t, [',', '|', '('], true)) {
            continue;
        }
        return false;
    }
    return false;
}

/** The src/-relative path of a WPMCP class, or '' when the name is not under WPMCP\. */
function wpmcp_class_path(string $class): string
{
    return str_starts_with($class, 'WPMCP\\') ? str_replace('\\', '/', substr($class, strlen('WPMCP\\'))) . '.php' : '';
}

/** @return array<string, mixed> one parameter */
function wpmcp_parameter(ReflectionParameter $p): array
{
    $row = [
        'name'     => $p->getName(),
        'type'     => null === $p->getType() ? null : (string) $p->getType(),
    ];
    if ($p->isDefaultValueAvailable()) {
        try {
            $row['default'] = $p->isDefaultValueConstant() ? (string) $p->getDefaultValueConstantName() : var_export($p->getDefaultValue(), true);
        } catch (Throwable $e) {
            $row['default'] = '(an expression that needs WordPress)';
        }
    }
    if ($p->isVariadic()) {
        $row['variadic'] = true;
    }
    if ($p->isPassedByReference()) {
        $row['by_reference'] = true;
    }
    return $row;
}

/** @return array<string, mixed> the public surface of one free class */
function wpmcp_reflect(string $class): array
{
    try {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
            return [ 'loadable' => false ];
        }
        $r = new ReflectionClass($class);
    } catch (Throwable $e) {
        return [ 'loadable' => false ];
    }
    $kind = $r->isInterface() ? 'interface' : ($r->isTrait() ? 'trait' : ($r->isEnum() ? 'enum' : 'class'));
    $constants = [];
    foreach ($r->getReflectionConstants(ReflectionClassConstant::IS_PUBLIC) as $c) {
        $constants[] = $c->getName();
    }
    sort($constants);
    $methods = [];
    foreach ($r->getMethods(ReflectionMethod::IS_PUBLIC) as $m) {
        if (! str_starts_with($m->getDeclaringClass()->getName(), 'WPMCP\\')) {
            continue;
        }
        $methods[ $m->getName() ] = [
            'static'   => $m->isStatic(),
            'params'   => array_map('wpmcp_parameter', $m->getParameters()),
            'required' => $m->getNumberOfRequiredParameters(),
            'return'   => null === $m->getReturnType() ? null : (string) $m->getReturnType(),
        ];
    }
    ksort($methods);
    return [ 'kind' => $kind, 'constants' => $constants, 'methods' => $methods ];
}

// Every WPMCP name Pro references, kept when its file is free code.
$wpmcp_names = [];
foreach (array_merge(wpmcp_php_files($wpmcp_root . '/pro/src'), wpmcp_php_files($wpmcp_root . '/pro/modules')) as $wpmcp_file) {
    foreach (wpmcp_referenced_names((string) file_get_contents($wpmcp_file)) as $wpmcp_name) {
        $wpmcp_names[ $wpmcp_name ] = true;
    }
}
$wpmcp_free = [];
foreach (array_keys($wpmcp_names) as $wpmcp_name) {
    $wpmcp_path = wpmcp_class_path($wpmcp_name);
    if ('' !== $wpmcp_path && is_file($wpmcp_root . '/src/' . $wpmcp_path) && ! is_file($wpmcp_root . '/pro/src/' . $wpmcp_path)) {
        $wpmcp_free[] = $wpmcp_name;
    }
}
sort($wpmcp_free);

// Load free classes only: the WordPress stubs, then a src/ autoloader.
if (! defined('ABSPATH')) {
    define('ABSPATH', $wpmcp_root . '/');
}
require_once $wpmcp_stubs;
spl_autoload_register(static function (string $class) use ($wpmcp_root): void {
    $path = wpmcp_class_path($class);
    if ('' !== $path && is_file($wpmcp_root . '/src/' . $path)) {
        require_once $wpmcp_root . '/src/' . $path;
    }
});

$wpmcp_manifest = [];
foreach ($wpmcp_free as $wpmcp_class) {
    $wpmcp_manifest[ $wpmcp_class ] = wpmcp_reflect($wpmcp_class);
}
$wpmcp_json = json_encode(
    [
        '_about'  => 'Free WPMCP symbols the Pro code uses. Generated by php bin/pro-api-manifest.php; checked by php bin/check-pro-api.php. Do not edit by hand.',
        'classes' => $wpmcp_manifest,
    ],
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
) . "\n";

if ($wpmcp_check) {
    $wpmcp_current = is_file($wpmcp_out) ? (string) file_get_contents($wpmcp_out) : '';
    if ($wpmcp_current !== $wpmcp_json) {
        fwrite(STDERR, "pro-api-manifest: tools/pro-api/pro-api.json is stale; run php bin/pro-api-manifest.php and commit it\n");
        exit(1);
    }
    fwrite(STDERR, 'pro-api-manifest: ok (' . count($wpmcp_manifest) . " classes)\n");
    exit(0);
}

if (! is_dir(dirname($wpmcp_out))) {
    mkdir(dirname($wpmcp_out), 0755, true);
}
file_put_contents($wpmcp_out, $wpmcp_json);
fwrite(STDERR, 'pro-api-manifest: wrote tools/pro-api/pro-api.json (' . count($wpmcp_manifest) . " classes)\n");
exit(0);
