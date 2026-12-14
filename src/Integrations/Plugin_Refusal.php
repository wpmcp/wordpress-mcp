<?php

namespace WPMCP\Integrations;

use WPMCP\Kernel\Registry_Rows;
use WPMCP\Plugin;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The one shape every integration pack uses to say its plugin is not
 * available (issue #877): the plugin named, whether it is installed but off
 * or not installed at all, the wp-admin plugins link to activate it, and,
 * for a plugin the site does not have, where to get it (the wordpress.org
 * page for a free plugin, the vendor page for a premium one).
 *
 * The error code is the caller's own (betterdocs_inactive and so on), so a
 * client that matches on it keeps working; the new facts are in 'data'
 * (plugin, plugin_name, state, plugins_url, install_url).
 * @api pro
 */
final class Plugin_Refusal
{
    /**
     * Known plugins by display name: main plugin file (for the installed
     * check), wordpress.org slug for a free plugin, or a vendor page.
     *
     * @var array<string, array{file: string, slug?: string, url?: string}>
     */
    private const PLUGINS = [
        'WP Mail SMTP'     => [ 'file' => 'wp-mail-smtp/wp_mail_smtp.php', 'slug' => 'wp-mail-smtp' ],
        'Amelia'           => [ 'file' => 'ameliabooking/ameliabooking.php', 'slug' => 'ameliabooking' ],
        'Bookly'           => [ 'file' => 'bookly-responsive-appointment-booking-tool/main.php', 'slug' => 'bookly-responsive-appointment-booking-tool' ],
        'Simply Schedule Appointments' => [ 'file' => 'simply-schedule-appointments/simply-schedule-appointments.php', 'slug' => 'simply-schedule-appointments' ],
        'BookingPress'     => [ 'file' => 'bookingpress-appointment-booking/bookingpress-appointment-booking.php', 'slug' => 'bookingpress-appointment-booking' ],
        'LatePoint'        => [ 'file' => 'latepoint/latepoint.php', 'slug' => 'latepoint' ],
        'FunnelKit'        => [ 'file' => 'funnel-builder/funnel-builder.php', 'slug' => 'funnel-builder' ],
        'WPFunnels'        => [ 'file' => 'wpfunnels/wpfnl.php', 'slug' => 'wpfunnels' ],
        'CartFlows'        => [ 'file' => 'cartflows/cartflows.php', 'slug' => 'cartflows' ],
        'FunnelKit Funnel Builder Pro' => [ 'file' => 'funnel-builder-pro/funnel-builder-pro.php', 'url' => 'https://funnelkit.com/' ],
        'Duplicator'       => [ 'file' => 'duplicator/duplicator.php', 'slug' => 'duplicator' ],
        'TablePress'       => [ 'file' => 'tablepress/tablepress.php', 'slug' => 'tablepress' ],
        'FileBird'         => [ 'file' => 'filebird/filebird.php', 'slug' => 'filebird' ],
        'wpDataTables'     => [ 'file' => 'wpdatatables/wpdatatables.php', 'slug' => 'wpdatatables' ],
        'Ninja Tables'     => [ 'file' => 'ninja-tables/ninja-tables.php', 'slug' => 'ninja-tables' ],
        'MemberPress'      => [ 'file' => 'memberpress/memberpress.php', 'url' => 'https://memberpress.com/' ],
        'Paid Memberships Pro' => [ 'file' => 'paid-memberships-pro/paid-memberships-pro.php', 'slug' => 'paid-memberships-pro' ],
        'LearnDash'        => [ 'file' => 'sfwd-lms/sfwd_lms.php', 'url' => 'https://www.learndash.com/' ],
        'LifterLMS'        => [ 'file' => 'lifterlms/lifterlms.php', 'slug' => 'lifterlms' ],
        'Tutor LMS'        => [ 'file' => 'tutor/tutor.php', 'slug' => 'tutor' ],
        'Thrive Apprentice' => [ 'file' => 'thrive-apprentice/thrive-apprentice.php', 'url' => 'https://thrivethemes.com/apprentice/' ],
        'FluentCRM'        => [ 'file' => 'fluent-crm/fluent-crm.php', 'slug' => 'fluent-crm' ],
        'MailPoet'         => [ 'file' => 'mailpoet/mailpoet.php', 'slug' => 'mailpoet' ],
        'FunnelKit Automations' => [ 'file' => 'wp-marketing-automations/wp-marketing-automations.php', 'slug' => 'wp-marketing-automations' ],
        'Fluent Support'   => [ 'file' => 'fluent-support/fluent-support.php', 'slug' => 'fluent-support' ],
        'Awesome Support'  => [ 'file' => 'awesome-support/awesome-support.php', 'slug' => 'awesome-support' ],
        'BetterDocs'       => [ 'file' => 'betterdocs/betterdocs.php', 'slug' => 'betterdocs' ],
        'Thrive Ovation'   => [ 'file' => 'thrive-ovation/thrive-ovation.php', 'url' => 'https://thrivethemes.com/ovation/' ],
        'Restrict Content' => [ 'file' => 'restrict-content/restrictcontent.php', 'slug' => 'restrict-content' ],
        'Ultimate Member'  => [ 'file' => 'ultimate-member/ultimate-member.php', 'slug' => 'ultimate-member' ],
        'Wordfence'        => [ 'file' => 'wordfence/wordfence.php', 'slug' => 'wordfence' ],
        'MonsterInsights'  => [ 'file' => 'google-analytics-for-wordpress/googleanalytics.php', 'slug' => 'google-analytics-for-wordpress' ],
        'Independent Analytics' => [ 'file' => 'independent-analytics/iawp.php', 'slug' => 'independent-analytics' ],
        'Burst Statistics' => [ 'file' => 'burst-statistics/burst.php', 'slug' => 'burst-statistics' ],
        'WP Statistics'    => [ 'file' => 'wp-statistics/wp-statistics.php', 'slug' => 'wp-statistics' ],
        'Jetpack'          => [ 'file' => 'jetpack/jetpack.php', 'slug' => 'jetpack' ],
        'W3 Total Cache'   => [ 'file' => 'w3-total-cache/w3-total-cache.php', 'slug' => 'w3-total-cache' ],
        'Query Monitor'    => [ 'file' => 'query-monitor/query-monitor.php', 'slug' => 'query-monitor' ],
        'Relevanssi'       => [ 'file' => 'relevanssi/relevanssi.php', 'slug' => 'relevanssi' ],
        'FiboSearch'       => [ 'file' => 'ajax-search-for-woocommerce/ajax-search-for-woocommerce.php', 'slug' => 'ajax-search-for-woocommerce' ],
        'Solid Security'   => [ 'file' => 'better-wp-security/better-wp-security.php', 'slug' => 'better-wp-security' ],
        'Sucuri Security'  => [ 'file' => 'sucuri-scanner/sucuri.php', 'slug' => 'sucuri-scanner' ],
        'All In One WP Security' => [ 'file' => 'all-in-one-wp-security-and-firewall/wp-security.php', 'slug' => 'all-in-one-wp-security-and-firewall' ],
        'Limit Login Attempts Reloaded' => [ 'file' => 'limit-login-attempts-reloaded/limit-login-attempts-reloaded.php', 'slug' => 'limit-login-attempts-reloaded' ],
        'UpdraftPlus'      => [ 'file' => 'updraftplus/updraftplus.php', 'slug' => 'updraftplus' ],
        'BackWPup'         => [ 'file' => 'backwpup/backwpup.php', 'slug' => 'backwpup' ],
        'All-in-One WP Migration' => [ 'file' => 'all-in-one-wp-migration/all-in-one-wp-migration.php', 'slug' => 'all-in-one-wp-migration' ],
        'GiveWP'           => [ 'file' => 'give/give.php', 'slug' => 'give' ],
        'Code Snippets'    => [ 'file' => 'code-snippets/code-snippets.php', 'slug' => 'code-snippets' ],
        'WPCode'           => [ 'file' => 'insert-headers-and-footers/ihaf.php', 'slug' => 'insert-headers-and-footers' ],
        'bbPress'          => [ 'file' => 'bbpress/bbpress.php', 'slug' => 'bbpress' ],
        'BuddyPress'       => [ 'file' => 'buddypress/bp-loader.php', 'slug' => 'buddypress' ],
        'wpForo'           => [ 'file' => 'wpforo/wpforo.php', 'slug' => 'wpforo' ],
        'Asgaros Forum'    => [ 'file' => 'asgaros-forum/asgaros-forum.php', 'slug' => 'asgaros-forum' ],
        'BuddyBoss Platform' => [ 'file' => 'buddyboss-platform/bp-loader.php', 'url' => 'https://www.buddyboss.com/platform/' ],
        'JetEngine'        => [ 'file' => 'jet-engine/jet-engine.php', 'url' => 'https://crocoblock.com/plugins/jetengine/' ],
        'Pods'             => [ 'file' => 'pods/init.php', 'slug' => 'pods' ],
        'TranslatePress'   => [ 'file' => 'translatepress-multilingual/index.php', 'slug' => 'translatepress-multilingual' ],
        'Rank Math SEO'    => [ 'file' => 'seo-by-rank-math/rank-math.php', 'slug' => 'seo-by-rank-math' ],
        'Redirection'      => [ 'file' => 'redirection/redirection.php', 'slug' => 'redirection' ],
        'Flamingo'         => [ 'file' => 'flamingo/flamingo.php', 'slug' => 'flamingo' ],
        'ACF Pro'          => [ 'file' => 'advanced-custom-fields-pro/acf.php', 'url' => 'https://www.advancedcustomfields.com/pro/' ],
        'SeedProd'         => [ 'file' => 'coming-soon/coming-soon.php', 'slug' => 'coming-soon' ],
        'WPGraphQL'        => [ 'file' => 'wp-graphql/wp-graphql.php', 'slug' => 'wp-graphql' ],
        'Under Construction' => [ 'file' => 'under-construction-page/under-construction.php', 'slug' => 'under-construction-page' ],
        'Weglot'           => [ 'file' => 'weglot/weglot.php', 'slug' => 'weglot' ],
        'GTranslate'       => [ 'file' => 'gtranslate/gtranslate.php', 'slug' => 'gtranslate' ],
        'Easy Table of Contents' => [ 'file' => 'easy-table-of-contents/easy-table-of-contents.php', 'slug' => 'easy-table-of-contents' ],
        'MailerLite'       => [ 'file' => 'official-mailerlite-sign-up-forms/mailerlite.php', 'slug' => 'official-mailerlite-sign-up-forms' ],
        'Klaviyo'          => [ 'file' => 'klaviyo/klaviyo.php', 'slug' => 'klaviyo' ],
        'Kit'              => [ 'file' => 'convertkit/wp-convertkit.php', 'slug' => 'convertkit' ],
        'Omnisend'         => [ 'file' => 'omnisend-connect/omnisend-woocommerce.php', 'slug' => 'omnisend-connect' ],
        'ActiveCampaign'   => [ 'file' => 'activecampaign-subscription-forms/activecampaign.php', 'slug' => 'activecampaign-subscription-forms' ],
        'Thrive Automator' => [ 'file' => 'thrive-automator/thrive-automator.php', 'slug' => 'thrive-automator' ],
        'SureCart'         => [ 'file' => 'surecart/surecart.php', 'slug' => 'surecart' ],
        'Smush'            => [ 'file' => 'wp-smushit/wp-smush.php', 'slug' => 'wp-smushit' ],
        'ShortPixel'       => [ 'file' => 'shortpixel-image-optimiser/wp-shortpixel.php', 'slug' => 'shortpixel-image-optimiser' ],
        'EWWW Image Optimizer' => [ 'file' => 'ewww-image-optimizer/ewww-image-optimizer.php', 'slug' => 'ewww-image-optimizer' ],
        'Imagify'          => [ 'file' => 'imagify/imagify.php', 'slug' => 'imagify' ],
        'WP Go Maps'       => [ 'file' => 'wp-google-maps/wpGoogleMaps.php', 'slug' => 'wp-google-maps' ],
        'WP Store Locator' => [ 'file' => 'wp-store-locator/wp-store-locator.php', 'slug' => 'wp-store-locator' ],
        'WP Maps'          => [ 'file' => 'wp-google-map-plugin/wp-google-map-plugin.php', 'slug' => 'wp-google-map-plugin' ],
        'Smash Balloon Instagram Feed' => [ 'file' => 'instagram-feed/instagram-feed.php', 'slug' => 'instagram-feed' ],
        'GTM4WP'           => [ 'file' => 'duracelltomi-google-tag-manager/duracelltomi-google-tag-manager-for-wordpress.php', 'slug' => 'duracelltomi-google-tag-manager' ],
        'PixelYourSite'    => [ 'file' => 'pixelyoursite/pixelyoursite.php', 'slug' => 'pixelyoursite' ],
        'Meta Pixel for WordPress' => [ 'file' => 'official-facebook-pixel/facebook-for-wordpress.php', 'slug' => 'official-facebook-pixel' ],
        'Microsoft Clarity' => [ 'file' => 'microsoft-clarity/clarity.php', 'slug' => 'microsoft-clarity' ],
        'Redux Framework'  => [ 'file' => 'redux-framework/redux-framework.php', 'slug' => 'redux-framework' ],
        'WPS Hide Login'   => [ 'file' => 'wps-hide-login/wps-hide-login.php', 'slug' => 'wps-hide-login' ],
        'WP Job Manager'   => [ 'file' => 'wp-job-manager/wp-job-manager.php', 'slug' => 'wp-job-manager' ],
        'GeoDirectory'     => [ 'file' => 'geodirectory/geodirectory.php', 'slug' => 'geodirectory' ],
        'Directorist'      => [ 'file' => 'directorist/directorist-base.php', 'slug' => 'directorist' ],
        'Newsletter'       => [ 'file' => 'newsletter/plugin.php', 'slug' => 'newsletter' ],
        'Groundhogg'       => [ 'file' => 'groundhogg/groundhogg.php', 'slug' => 'groundhogg' ],
        'MC4WP'            => [ 'file' => 'mailchimp-for-wp/mailchimp-for-wp.php', 'slug' => 'mailchimp-for-wp' ],
        'Brevo'            => [ 'file' => 'mailin/sendinblue.php', 'slug' => 'mailin' ],
        'Jetpack CRM'      => [ 'file' => 'zero-bs-crm/ZeroBSCRM.php', 'slug' => 'zero-bs-crm' ],
        'HubSpot'          => [ 'file' => 'leadin/leadin.php', 'slug' => 'leadin' ],
        'Happy Addons for Elementor' => [ 'file' => 'happy-elementor-addons/plugin.php', 'slug' => 'happy-elementor-addons' ],
        'Royal Elementor Addons' => [ 'file' => 'royal-elementor-addons/wpr-addons.php', 'slug' => 'royal-elementor-addons' ],
        'PowerPack Lite for Elementor' => [ 'file' => 'powerpack-lite-for-elementor/powerpack-lite-elementor.php', 'slug' => 'powerpack-lite-for-elementor' ],
        'Checkout Field Editor for WooCommerce' => [ 'file' => 'woo-checkout-field-editor-pro/checkout-form-designer.php', 'slug' => 'woo-checkout-field-editor-pro' ],
        'Max Mega Menu'    => [ 'file' => 'megamenu/megamenu.php', 'slug' => 'megamenu' ],
    ];

    /**
     * PLUGINS, then the host plugins modules declare (#[Module] or
     * #[Operations] requires: name, plugin, slug or url), from the compiled
     * registry.
     *
     * @return array<string, array{file: string, slug?: string, url?: string}>
     */
    private static function known(): array
    {
        /** @var array<string, array{file: string, slug?: string, url?: string}> $declared */
        $declared = [];
        foreach (self::module_refusals() as $name => $row) {
            $entry = [ 'file' => self::plugin_files($row)[0] ?? '' ];
            if (is_string($row['slug'] ?? null) && '' !== $row['slug']) {
                $entry['slug'] = $row['slug'];
            } elseif (is_string($row['url'] ?? null) && '' !== $row['url']) {
                $entry['url'] = $row['url'];
            }
            $declared[ $name ] = $entry;
        }
        return Registry_Rows::merge(self::PLUGINS, $declared, 'Refusal plugin');
    }

    /**
     * ALT_FILES, then a module's further plugin files (requires: plugin
     * lists the main file first, then other directories it can live in).
     *
     * @return array<string, string[]>
     */
    private static function alt_files(): array
    {
        /** @var array<string, string[]> $declared */
        $declared = [];
        foreach (self::module_refusals() as $name => $row) {
            $files = self::plugin_files($row);
            if (count($files) > 1) {
                $declared[ $name ] = array_slice($files, 1);
            }
        }
        return Registry_Rows::merge(self::ALT_FILES, $declared, 'Refusal plugin directory');
    }

    /** @return array<string, array<array-key, mixed>> name => plugin, slug, url, several */
    private static function module_refusals(): array
    {
        $rows = [];
        foreach (Plugin::instance()->kernel()->registry()->data_file('refusal-plugins') as $name => $row) {
            if (is_string($name) && is_array($row)) {
                $rows[ $name ] = $row;
            }
        }
        return $rows;
    }

    /**
     * @param array<array-key, mixed> $row
     * @return list<string> the main plugin file first
     */
    private static function plugin_files(array $row): array
    {
        return array_values(array_filter((array) ($row['plugin'] ?? []), 'is_string'));
    }

    /**
     * Where to get a known plugin: its wordpress.org page or vendor page, else null.
     *
     * @api pro
     */
    public static function install_url(string $plugin): ?string
    {
        $known = self::known()[ $plugin ] ?? null;
        if (isset($known['slug'])) {
            return 'https://wordpress.org/plugins/' . $known['slug'] . '/';
        }
        return $known['url'] ?? null;
    }

    /**
     * The refusal payload when any one of several plugins would do: the
     * message gains the next step and the plugins screen, the data the
     * plugins_url.
     *
     * @param array<string, mixed> $data
     * @return array{code: string, message: string, data: array<string, mixed>}
     * @api pro
     */
    public static function any_of(string $code, string $message, array $data = []): array
    {
        $plugins_url = admin_url('plugins.php');

        return [
            'code'    => $code,
            'message' => sprintf('%s Install and activate one of them (%s), then try again.', $message, $plugins_url),
            'data'    => $data + [ 'plugins_url' => $plugins_url ],
        ];
    }

    /**
     * Other directories the same plugin can live in (a premium build), so
     * one installed there is not reported as missing.
     *
     * @var array<string, string[]>
     */
    private const ALT_FILES = [
        'WP Mail SMTP'    => [ 'wp-mail-smtp-pro/wp_mail_smtp.php' ],
        'Code Snippets'   => [ 'code-snippets-pro/code-snippets.php' ],
        'Solid Security'  => [ 'ithemes-security-pro/ithemes-security-pro.php' ],
        'Tutor LMS'       => [ 'tutor-pro/tutor-pro.php' ],
        'Smash Balloon Instagram Feed' => [ 'instagram-feed-pro/instagram-feed.php' ],
    ];

    /**
     * The refusal payload for an op whose plugin is not loaded: the next
     * step ("Install and activate X (plugins screen), then try again.") in
     * the message, the same shape WS Form and the activity log ops use, and
     * in 'data' the plugin, whether it is installed, the plugins screen,
     * the main plugin file when known (required_plugin, what activate-plugin
     * takes, issue #823) and where to get it.
     *
     * @param string      $code   The pack's own error code.
     * @param string      $plugin The plugin's display name.
     * @param string|null $file   Main plugin file, when the caller knows it (overrides the table).
     * @return array{code: string, message: string, data: array<string, string>}
     * @api pro
     */
    public static function make(string $code, string $plugin, ?string $file = null): array
    {
        $known     = self::known()[ $plugin ] ?? null;
        $file      = $file ?? ($known['file'] ?? '');
        $installed = '';
        foreach (array_merge([ $file ], self::alt_files()[ $plugin ] ?? []) as $candidate) {
            if ('' === $installed && '' !== $candidate && defined('WP_PLUGIN_DIR') && file_exists(WP_PLUGIN_DIR . '/' . $candidate)) {
                $installed = $candidate;
            }
        }
        $plugins_url = admin_url('plugins.php');
        $install_url = self::install_url($plugin) ?? '';

        $data = [
            'plugin'      => $known['slug'] ?? sanitize_title($plugin),
            'plugin_name' => $plugin,
            'state'       => '' !== $installed ? 'inactive' : 'missing',
            'plugins_url' => $plugins_url,
        ];
        if ('' !== $installed || '' !== $file) {
            $data['required_plugin'] = '' !== $installed ? $installed : $file;
        }
        if ('' !== $install_url) {
            $data['install_url'] = $install_url;
        }

        if ('' !== $installed) {
            $message = sprintf('%1$s is installed but not active on this site. Install and activate %1$s (%2$s), then try again.', $plugin, $plugins_url);
        } elseif ('' !== $install_url) {
            $message = sprintf('%1$s is not installed on this site. Install and activate %1$s (%2$s), then try again. It is available from %3$s.', $plugin, $plugins_url, $install_url);
        } else {
            $message = sprintf('%1$s is not installed on this site. Install and activate %1$s (%2$s), then try again.', $plugin, $plugins_url);
        }

        return [ 'code' => $code, 'message' => $message, 'data' => $data ];
    }
}
