<?php

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- ABSPATH guard is an intentional side effect.
// phpcs:disable Squiz.Classes.ValidClassName.NotCamelCaps -- WP-style snake_case class name is intentional (matches the rest of WPMCP\Tools\Media).
// phpcs:disable PSR1.Methods.CamelCapsMethodName.NotCamelCaps -- WP-style snake_case method names are intentional (matches the rest of WPMCP\Tools\Media).

namespace WPMCP\Tools\Media;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Every place in the database where core and WooCommerce keep the id or the
 * address of an attachment. MediaPlacesCompleteTest compares the list with
 * the text columns the installed versions really have, so a new one shows up
 * there.
 */
final class Media_Places
{
    /** Post meta that records an attachment's own file data, not a use of it. */
    private const OWN_META = "'_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes', '_edit_lock', '_edit_last'";

    /** WPMCP's own logs and job lists: they name files it worked on, and show none. */
    private const OWN_OPTIONS = "'wpmcp_request_log', 'wpmcp_db_write_audit_log', 'wpmcp_fs_write_audit_log', 'wpmcp_broken_link_scans', 'wpmcp_optimize_media_jobs', 'wpmcp_backup_jobs', 'wpmcp_cli_jobs'";

    /**
     * Settings of core and WooCommerce that are plain numbers, or lists with
     * numbers, and never an attachment id (a few of other plugins that every
     * such site has, too). Only their plain numbers are passed over; an
     * address or a field named "...id" in them still counts.
     */
    private const NUMBER_OPTIONS = [
        'users\_can\_register', 'start\_of\_week', 'use\_balanceTags', 'use\_smilies', 'require\_name\_email', 'comments\_notify',
        'posts\_per\_rss', 'rss\_use\_excerpt', 'mailserver\_port', 'default\_category', 'default\_pingback\_flag', 'posts\_per\_page',
        'comment\_moderation', 'moderation\_notify', 'hack\_file', 'comment\_max\_links', 'gmt\_offset', 'default\_email\_category',
        'comment\_registration', 'use\_trackback', 'db\_version', 'initial\_db\_version', 'uploads\_use\_yearmonth\_folders', 'blog\_public',
        'default\_link\_category', 'show\_avatars', 'thumbnail\_size\__', 'thumbnail\_crop', 'medium\_size\__', 'large\_size\__',
        'medium\_large\_size\__', 'close\_comments\_%', 'thread\_comments%', 'page\_comments', 'comments\_per\_page', 'default\_post\_format',
        'link\_manager\_enabled', 'finished\_splitting\_shared\_terms', 'show\_comments\_cookies\_opt\_in', 'admin\_email\_lifespan',
        'comment\_previously\_approved', 'wp\_attachment\_pages\_enabled', 'wp\_notes\_notify', 'fresh\_site', 'cron', 'rewrite\_rules',
        '%user\_roles', 'sidebars\_widgets', 'wpmcp\_%', 'user\_count', 'uninstall\_plugins', 'wp\_calendar\_block\_has\_published\_posts',
        'woocommerce\_schema\_version', 'woocommerce\_price\_num\_decimals', 'woocommerce\_hold\_stock\_minutes', 'woocommerce\_notify\_%',
        'woocommerce\_catalog\_%', 'woocommerce\_%\_width', 'woocommerce\_%\_height', 'woocommerce\_%\_variant\_assignment', 'default\_product\_cat',
        'action\_scheduler\_%', 'wpseo',
    ];

    /** Product fields that are plain numbers. */
    private const NUMBER_META = [
        '\_price', '\_regular\_price', '\_sale\_price', '\_stock', '\_low\_stock\_amount', 'total\_sales', '\_weight', '\_length', '\_width',
        '\_height', '\_wc\_review\_count', '\_wc\_rating\_count', '\_download\_limit', '\_download\_expiry', '\_sale\_price\_dates\_%',
    ];

    /**
     * @return non-empty-array<string, Media_Place>
     * @throws \RuntimeException When the list of tables cannot be read.
     */
    public static function all(\wpdb $db): array
    {
        // STRAIGHT_JOIN: the searched table is read in the order of its key, page by page.
        $posts  = "STRAIGHT_JOIN {$db->posts} p ON p.ID = t.";
        $places = [
            'posts'       => new Media_Place("{$db->posts} t", 't.ID', 't.ID', [ 't.post_content', 't.post_excerpt', 't.post_content_filtered' ], 'the content or short description of post %d', "t.post_type <> 'revision'", 't.ID'),
            'postmeta'    => new Media_Place("{$db->postmeta} t {$posts}post_id", 't.meta_id', 't.post_id', [ 't.meta_value' ], 'the custom fields or builder data of post %d', "p.post_type <> 'revision' AND t.meta_key NOT IN (" . self::OWN_META . ')', 't.post_id', 't.meta_key', self::NUMBER_META),
            'termmeta'    => new Media_Place("{$db->termmeta} t", 't.meta_id', 't.term_id', [ 't.meta_value' ], 'the category or term %d', name: 't.meta_key', numbers: [ 'order', 'product\_count\_%' ]),
            // The groups of a multilingual plugin hold ids of translated media: not a use.
            'terms'       => new Media_Place("{$db->term_taxonomy} t", 't.term_taxonomy_id', 't.term_id', [ 't.description' ], 'the description of category or term %d', "t.taxonomy NOT IN ('post_translations', 'term_translations')"),
            'comments'    => new Media_Place("{$db->comments} t", 't.comment_ID', 't.comment_ID', [ 't.comment_content' ], 'comment %d', post: 't.comment_post_ID'),
            'commentmeta' => new Media_Place("{$db->commentmeta} t STRAIGHT_JOIN {$db->comments} c ON c.comment_ID = t.comment_id", 't.meta_id', 't.comment_id', [ 't.meta_value' ], 'a field of comment %d', post: 'c.comment_post_ID', name: 't.meta_key', numbers: [ 'rating', 'verified', '\_wp\_trash\_meta\_%' ]),
            'options'     => new Media_Place("{$db->options} t", 't.option_id', 't.option_id', [ 't.option_value' ], 'the site settings or widgets', "t.option_name NOT LIKE '\\_transient\\_%' AND t.option_name NOT LIKE '\\_site\\_transient\\_%' AND t.option_name NOT IN (" . self::OWN_OPTIONS . ')', null, 't.option_name', self::NUMBER_OPTIONS),
            'usermeta'    => new Media_Place("{$db->usermeta} t", 't.umeta_id', 't.user_id', [ 't.meta_value' ], 'the profile of user %d', "t.meta_key <> 'session_tokens'", name: 't.meta_key', numbers: [ '%user\_level', '%user-settings-time', '%capabilities', 'managenav%', 'meta-box%', 'screen\_layout%' ]),
            'links'       => new Media_Place("{$db->links} t", 't.link_id', 't.link_id', [ 't.link_url', 't.link_image', 't.link_description', 't.link_notes', 't.link_rss' ], 'link %d'),
        ];

        // These two are large in a shop: fields extensions keep with an order, such as an uploaded file.
        $orders = $db->prefix . 'wc_orders_meta';
        if (self::exists($db, $orders)) {
            $places['ordermeta'] = new Media_Place("{$orders} t", 't.id', 't.order_id', [ 't.meta_value' ], 'the fields of order %d', name: 't.meta_key');
        }
        $items = $db->prefix . 'woocommerce_order_itemmeta';
        if (self::exists($db, $items)) {
            $places['orderitems'] = new Media_Place("{$items} t", 't.meta_id', 't.order_item_id', [ 't.meta_value' ], 'the fields of order item %d', name: 't.meta_key', numbers: [ '\_qty', '\_product\_id', '\_variation\_id', '\_line\_%', '%cost%', '%tax%', '%amount%' ]);
        }
        if (is_multisite()) {
            $places['sitemeta'] = new Media_Place("{$db->sitemeta} t", 't.meta_id', 't.meta_id', [ 't.meta_value' ], 'the network settings', "t.meta_key NOT LIKE '\\_site\\_transient\\_%'", name: 't.meta_key', numbers: [ '%' ]);
        }

        return $places;
    }

    private static function exists(\wpdb $db, string $table): bool
    {
        $suppress = $db->suppress_errors(true);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- asks for the table itself.
        $found = $db->get_var((string) $db->prepare('SHOW TABLES LIKE %s', $db->esc_like($table)));
        $error = $db->last_error;
        $db->suppress_errors($suppress);
        if ('' !== $error) {
            throw new \RuntimeException('The list of tables could not be read.');
        }

        return null !== $found;
    }
}
