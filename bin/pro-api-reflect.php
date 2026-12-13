<?php

/**
 * Shared by bin/pro-api-manifest.php and bin/check-pro-api.php
 * (wpmcp-pro#557, #559): how a free WPMCP class is loaded without
 * WordPress and how its public surface is described, so the manifest and
 * the check read classes the same way. Not a command; required by both.
 */

declare(strict_types=1);

/** Load free classes only: the WordPress stubs, then a src/ autoloader. */
function wpmcp_pro_api_load(string $root, string $stubs): void
{
    if (! defined('ABSPATH')) {
        define('ABSPATH', $root . '/');
    }
    require_once $stubs;
    spl_autoload_register(static function (string $class) use ($root): void {
        $path = wpmcp_class_path($class);
        if ('' !== $path && is_file($root . '/src/' . $path)) {
            require_once $root . '/src/' . $path;
        }
    });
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
