<?php

declare(strict_types=1);

namespace WPMCP\Tools\CustomCode;

use WPMCP\Tools\Content\Page_Css;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The page CSS of Custom_Code_Store, as a stage needs it (wordpress-mcp#1907).
 * A class of its own because the front end loads Custom_Code_Store on every
 * page and never needs this.
 */
final class Page_Css_Store implements Page_Css
{
    public static function post_option(int $post_id): string
    {
        return Custom_Code_Store::post_option($post_id);
    }

    public static function read_css(int $post_id): string
    {
        return Custom_Code_Store::read_css($post_id);
    }

    public static function has_css(int $post_id): bool
    {
        return Custom_Code_Store::has_css($post_id);
    }

    /** @return array{css:string, rules:int, sig:string, current:bool}|null */
    public static function verified_css(int $post_id): ?array
    {
        return Custom_Code_Store::verified_css($post_id);
    }

    public static function write_css(int $post_id, string $css, ?int $rules = null): void
    {
        Custom_Code_Store::write_css($post_id, $css, $rules);
    }

    public static function delete_css(int $post_id): void
    {
        Custom_Code_Store::delete_css($post_id);
    }

    /** The option exactly as it was read, its signature included. */
    public static function restore_css(int $post_id, mixed $stored): void
    {
        if (null === $stored) {
            Custom_Code_Store::delete_css($post_id);
            return;
        }
        update_option(Custom_Code_Store::post_option($post_id), $stored, false);
    }
}
