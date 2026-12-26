<?php

declare(strict_types=1);

namespace WPMCP\Tools\Content;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The store that keeps the CSS of single pages, as a stage needs it. The
 * feature that owns the CSS names its store on the wpmcp_page_css_store
 * filter where it boots; an edition without that feature has none.
 */
interface Page_Css
{
    /** The option that holds the CSS of $post_id. */
    public static function post_option(int $post_id): string;

    /** The CSS as stored, whoever wrote it. */
    public static function read_css(int $post_id): string;

    public static function has_css(int $post_id): bool;

    /** @return array{css:string, rules:int, sig:string, current:bool}|null null when WPMCP did not write it */
    public static function verified_css(int $post_id): ?array;

    public static function write_css(int $post_id, string $css, ?int $rules = null): void;

    public static function delete_css(int $post_id): void;

    /** Put back the option as it was read before a write; null removes it. */
    public static function restore_css(int $post_id, mixed $stored): void;
}
