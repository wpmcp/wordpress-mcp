<?php

namespace WPMCP\Tools\Export;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Path confinement for the export and import tools: a path must resolve, by
 * realpath(), to the given root or below it. The root is always passed in,
 * and is a folder under wp_upload_dir(). Symlinked leaves are refused.
 */
final class Export_Path
{
    /**
     * @return string|\WP_Error The resolved absolute path, or why it was refused.
     */
    public static function resolve_path(string $path, string $root)
    {
        if ('' === $path || '' === $root || false !== strpos($path, "\0")) {
            return new \WP_Error('invalid_path', 'Invalid file path.');
        }

        $is_absolute = '/' === $path[0] || '\\' === $path[0] || 1 === preg_match('#^[A-Za-z]:[\\\\/]#', $path);
        $candidate   = $is_absolute ? $path : rtrim($root, '/\\') . DIRECTORY_SEPARATOR . ltrim($path, '/\\');

        $real = realpath($candidate);
        if (false === $real) {
            if (is_link($candidate)) {
                return new \WP_Error('outside_root', 'Path is outside the allowed folder.');
            }
            $parent = realpath(dirname($candidate));
            if (false === $parent) {
                return new \WP_Error('parent_missing', 'The target directory does not exist.');
            }
            $real = rtrim($parent, '/\\') . DIRECTORY_SEPARATOR . basename($candidate);
        }

        $root_real = realpath($root);
        if (false === $root_real) {
            $root_real = $root;
        }

        $real_n = rtrim($real, '/\\');
        $root_n = rtrim($root_real, '/\\');
        if ($real_n !== $root_n && 0 !== strpos($real_n, $root_n . DIRECTORY_SEPARATOR)) {
            return new \WP_Error('outside_root', 'Path is outside the allowed folder.');
        }

        return $real;
    }
}
