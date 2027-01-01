<?php

namespace WPMCP\Admin;

use WPMCP\MCP\Handshake_Instructions;
use WPMCP\Pro\Gate;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * The in-admin Pro banner (wpmcp-pro internal-docs/docs/superpowers/specs/2026-11-01-pro-upgrade-banner.md).
 *
 * A free install has no path from wp-admin to the pricing page except the
 * licensing SDK's submenu. This notice is that path: it names what Pro keeps
 * and adds, and links to the public pricing page with UTM parameters (and a
 * coupon, when one is running) so the sale can be attributed to this surface.
 *
 * Deliberately narrow, like Announcements:
 *  - users with the management capability only (issue #479), and never while the licence allows premium
 *    code, so a paying customer never sees it;
 *  - only on the Dashboard, the Plugins list and the plugin's own screens,
 *    never on content editors or other plugins' settings;
 *  - dismissible without JavaScript through a nonce-protected admin-post
 *    link; a dismissal hides it for SNOOZE_DAYS and the MAX_DISMISSALS-th
 *    dismissal hides it for good, per user.
 *
 * The headline names the page builder the site runs (builder()), so an
 * Elementor or Bricks site reads what Pro adds for that builder. Only the
 * copy changes; the screens, the coupon and the dismiss rules do not.
 *
 * A dated offer (CAMPAIGN) replaces the evergreen copy inside its window:
 * the banner leads with a lifetime deal and its own coupon, and outside the
 * window it falls back by itself to the evergreen offer. A user who
 * snoozed the evergreen banner before the window opened sees the dated
 * offer once, because it is a new offer; a permanent dismissal stays
 * permanent.
 *
 * The off-directory flavors strip this file (scripts/flavors/wporg/policy.php):
 * a build with no paid tier has nothing to link to.
 */
class Pro_Banner
{
    /** User meta: ['dismissed_at' => int, 'dismissals' => int]. */
    public const META_KEY = 'wpmcp_pro_banner';

    public const DISMISS_ACTION = 'wpmcp_dismiss_pro_banner';
    public const NONCE_ACTION   = 'wpmcp_dismiss_pro_banner';

    /** How long one dismissal hides the banner. */
    public const SNOOZE_DAYS = 30;

    /** The dismissal that makes the hide permanent for that user. */
    public const MAX_DISMISSALS = 3;

    /**
     * The standing discount: none. An empty coupon leaves the code off the
     * link and the discount out of the copy. Set both only after the owner
     * confirms the code is active in Freemius.
     */
    public const COUPON  = '';
    public const PERCENT = 0;

    public const PRICING_URL = 'https://wpmcp-pro.com/pricing.html';

    /**
     * The dated offer, as the banner reads it.
     *
     * Inside starts_at to ends_at (UTC, both inclusive) the banner leads
     * with the lifetime deal: `coupon` takes the lifetime price for
     * unlimited sites from `list_price` to `price`, compared with
     * `annual_price`, the yearly plan for the same sites. A secondary link
     * carries `sale_coupon` (`sale_percent` off the first payment of any
     * plan). Prices are whole US dollars.
     *
     * Every value comes from Admin\Promotions, the one place the campaign's
     * codes, window and quoted prices are written, so this banner, the
     * Pro-only tool refusal (which reads current_offer()) and the upgrade
     * page switch on the same second.
     */
    public const CAMPAIGN = [
        'starts_at'    => Promotions::LIFETIME_DEAL['starts_at'],
        'ends_at'      => Promotions::LIFETIME_DEAL['ends_at'],
        'coupon'       => Promotions::LIFETIME_DEAL['code'],
        'price'        => Promotions::LIFETIME_DEAL['price'],
        'list_price'   => Promotions::LIFETIME_DEAL['list_price'],
        'annual_price' => Promotions::LIFETIME_DEAL['annual_price'],
        'sale_coupon'  => Promotions::SALE['code'],
        'sale_percent' => Promotions::SALE['percent'],
        'anchor'       => Promotions::LIFETIME_DEAL['cycle'],
    ];

    /** Exact screen ids the banner renders on, before the filter. */
    private const SCREENS = ['dashboard', 'plugins', 'toplevel_page_wpmcp'];

    /** Every WPMCP submenu screen id starts with this. */
    private const SCREEN_PREFIX = 'wpmcp_page_';

    /** Test seam: the clock. Guarded by WPMCP_TESTING. */
    private static ?int $now_override = null;

    public static function set_now_for_tests(?int $now): void
    {
        if (! defined('WPMCP_TESTING') || ! WPMCP_TESTING) {
            return;
        }
        self::$now_override = $now;
    }

    /**
     * Hooks the notice and the dismiss handler. Both callbacks self-gate
     * (capability, licence, screen, nonce), so registration is always safe.
     * The dismiss handler sits behind the management check like every WPMCP
     * admin-post handler (issue #479), so the banner is shown only to
     * users who can also dismiss it.
     */
    public static function register(): self
    {
        $instance = new self();
        add_action('admin_notices', [$instance, 'render']);
        Management_Access::add_handler('admin_post_' . self::DISMISS_ACTION, [$instance, 'handle_dismiss']);

        return $instance;
    }

    /**
     * The offer shown: coupon code, percent off, and the final pricing URL.
     *
     * The wpmcp_pro_banner_offer filter receives coupon, percent and the
     * BASE url; the coupon and attribution parameters are appended after
     * filtering so a changed coupon is always the one the link carries.
     * Every filtered value is sanitized: the coupon to [A-Za-z0-9_-], the
     * percent to 1..99, the URL through esc_url_raw with the pricing page as
     * the fallback. Without a valid coupon and percent there is no discount:
     * coupon '' and percent 0.
     *
     * $medium names the surface the link is on: 'admin-banner' for the
     * notice, 'tool-refusal' when a Pro-only tool call is turned down (see
     * MCP\Pro_Refusal), so the pricing page can tell the two triggers apart.
     * It is the utm_content inside the campaign window and the utm_medium
     * outside it (Promotions::utm()).
     *
     * @return array{coupon: string, percent: int, url: string}
     */
    public static function offer(string $medium = 'admin-banner'): array
    {
        $offer = self::filtered_offer();

        return [
            'coupon'  => $offer['coupon'],
            'percent' => $offer['percent'],
            'url'     => self::link($offer['base'], $offer['coupon'], $medium),
        ];
    }

    /**
     * The offer to make right now, for every surface that sells Pro (this
     * banner and the MCP tool refusal, MCP\Pro_Refusal): the dated lifetime
     * offer inside its window (kind 'lifetime', `price` in whole dollars,
     * `ends` its last second), else the filtered evergreen offer (kind
     * 'percent'). Both come from campaign() and offer(), so the window is
     * defined once, in CAMPAIGN.
     *
     * @return array{kind: string, coupon: string, url: string, percent: int, price: int, ends: int}
     */
    public static function current_offer(string $medium = 'admin-banner'): array
    {
        $campaign = self::campaign($medium);
        if (null !== $campaign) {
            return [
                'kind'    => 'lifetime',
                'coupon'  => $campaign['coupon'],
                'url'     => $campaign['url'],
                'percent' => 0,
                'price'   => $campaign['price'],
                'ends'    => $campaign['ends'],
            ];
        }
        $offer = self::offer($medium);

        return [
            'kind'    => 'percent',
            'coupon'  => $offer['coupon'],
            'url'     => $offer['url'],
            'percent' => $offer['percent'],
            'price'   => 0,
            'ends'    => 0,
        ];
    }

    /**
     * The dated offer when the clock is inside its window, else null.
     *
     * The links use the base URL of the filtered evergreen offer, so a
     * wpmcp_pro_banner_offer filter that moves the pricing page moves these
     * links too. `ends` is the last second of the window (UTC timestamp).
     *
     * @return array{coupon: string, price: int, list_price: int, annual_price: int, sale_coupon: string, sale_percent: int, ends: int, url: string, sale_url: string}|null
     */
    public static function campaign(string $medium = 'admin-banner'): ?array
    {
        $window = self::campaign_window();
        if (null === $window) {
            return null;
        }

        $base = self::filtered_offer()['base'];

        return [
            'coupon'       => self::CAMPAIGN['coupon'],
            'price'        => self::CAMPAIGN['price'],
            'list_price'   => self::CAMPAIGN['list_price'],
            'annual_price' => self::CAMPAIGN['annual_price'],
            'sale_coupon'  => self::CAMPAIGN['sale_coupon'],
            'sale_percent' => self::CAMPAIGN['sale_percent'],
            'ends'         => $window[1],
            'url'          => self::link($base, self::CAMPAIGN['coupon'], $medium) . '#' . rawurlencode(self::CAMPAIGN['anchor']),
            'sale_url'     => self::link($base, self::CAMPAIGN['sale_coupon'], $medium),
        ];
    }

    /** @return array{0: int, 1: int}|null The deal's window as UTC timestamps while the clock is inside it, else null. */
    private static function campaign_window(): ?array
    {
        $deal = Promotions::lifetime_deal(self::clock());

        return null === $deal ? null : [$deal['starts'], $deal['ends']];
    }

    /**
     * The evergreen offer after the wpmcp_pro_banner_offer filter, sanitized:
     * the coupon to [A-Za-z0-9_-], the percent to 1..99, the URL through
     * esc_url_raw with the pricing page as the fallback. The coupon and the
     * percent stand or fall together, so the copy never names a code without
     * its discount.
     *
     * @return array{coupon: string, percent: int, base: string}
     */
    private static function filtered_offer(): array
    {
        $defaults = [
            'coupon'  => self::COUPON,
            'percent' => self::PERCENT,
            'url'     => self::PRICING_URL,
        ];
        $offer = apply_filters('wpmcp_pro_banner_offer', $defaults);
        if (! is_array($offer)) {
            $offer = $defaults;
        }

        $coupon = isset($offer['coupon']) && is_scalar($offer['coupon'])
            ? (string) preg_replace('/[^A-Za-z0-9_-]/', '', sanitize_text_field((string) $offer['coupon']))
            : '';
        $percent = isset($offer['percent']) && is_numeric($offer['percent']) ? (int) $offer['percent'] : 0;
        if ('' === $coupon || strlen($coupon) > 32 || $percent < 1 || $percent > 99) {
            $coupon  = self::COUPON;
            $percent = self::PERCENT;
        }

        $base = isset($offer['url']) && is_scalar($offer['url']) ? esc_url_raw((string) $offer['url'], ['http', 'https']) : '';
        if ('' === $base) {
            $base = self::PRICING_URL;
        }

        return ['coupon' => $coupon, 'percent' => $percent, 'base' => $base];
    }

    /**
     * The pricing link with the coupon and the attribution parameters
     * (Promotions::utm(): the campaign's wp-admin set inside its window,
     * else source plugin, $medium as the medium, campaign pro-banner).
     */
    private static function link(string $base, string $coupon, string $medium): string
    {
        $medium = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($medium));
        if ('' === $medium) {
            $medium = 'admin-banner';
        }

        return add_query_arg(('' !== $coupon ? ['coupon' => $coupon] : []) + Promotions::utm(self::clock(), $medium, 'pro-banner'), $base);
    }

    /**
     * The site's page builder, as the handshake summary detects it
     * (Handshake_Instructions::active_builder()). The wpmcp_pro_banner_builder
     * filter can override it; a value with no headline falls back to
     * 'gutenberg', the general headline.
     */
    public static function builder(): string
    {
        $builder = apply_filters('wpmcp_pro_banner_builder', (new Handshake_Instructions())->active_builder());
        $builder = is_string($builder) ? $builder : '';

        return null !== self::builder_headline($builder) ? $builder : 'gutenberg';
    }

    /**
     * What Pro adds for a detected builder, in one line, or null for a site
     * with no builder WPMCP Pro edits beyond the free tier (Gutenberg). Each
     * line claims only what docs/reference/page-builders.md lists for Pro.
     */
    private static function builder_headline(string $builder): ?string
    {
        switch ($builder) {
            case 'elementor':
                return __('Elementor detected: WPMCP Pro adds deep Elementor editing, building sections and templates, and unlimited undo history.', 'wpmcp');
            case 'bricks':
                return __('Bricks detected: WPMCP Pro reads and edits Bricks pages and their design system, with unlimited undo history.', 'wpmcp');
            case 'divi':
                return __('Divi detected: WPMCP Pro edits Divi pages, element by element on Divi 5, plus Divi Library and Theme Builder layouts, with unlimited undo history.', 'wpmcp');
            case 'wpbakery':
                return __('WPBakery detected: WPMCP Pro edits WPBakery pages and saved templates, with unlimited undo history.', 'wpmcp');
            case 'beaver-builder':
                return __('Beaver Builder detected: WPMCP Pro reads and edits Beaver Builder pages, with unlimited undo history.', 'wpmcp');
            case 'breakdance':
                return __('Breakdance detected: WPMCP Pro reads and edits Breakdance pages and their design system, with unlimited undo history.', 'wpmcp');
            case 'oxygen':
                return __('Oxygen detected: WPMCP Pro edits Oxygen 6 pages, templates and Components, with unlimited undo history.', 'wpmcp');
            case 'oxygen-classic':
                return __('Oxygen detected: WPMCP Pro reads and edits Oxygen Classic pages, with unlimited undo history.', 'wpmcp');
            case 'avada':
                return __('Avada detected: WPMCP Pro edits Avada pages, its library, global colors and typography, with unlimited undo history.', 'wpmcp');
            case 'thrive':
                return __('Thrive Architect detected: WPMCP Pro edits Thrive Architect pages, templates and global styles, with unlimited undo history.', 'wpmcp');
            case 'betheme':
                return __('BeTheme detected: WPMCP Pro edits BeBuilder sections and items and adds from BeBuilder templates, with unlimited undo history.', 'wpmcp');
            case 'flatsome':
                return __('Flatsome detected: WPMCP Pro edits UX Builder pages, UX Blocks and theme options, with unlimited undo history.', 'wpmcp');
            case 'gutenberg':
                return '';
            default:
                return null;
        }
    }

    /**
     * Whether the banner belongs on a screen. Exact ids come from the
     * filterable list; every WPMCP submenu screen matches by prefix.
     *
     * Core builds a submenu's screen id from the parent's SANITIZED MENU
     * TITLE, not its slug (add_menu_page writes $admin_page_hooks[$slug] =
     * sanitize_title($menu_title)), and our title carries the pending
     * memory-proposal badge, so with proposals waiting the prefix is
     * "wpmcp-3_page_". The real hook is read back from that global when the
     * menu has been registered; the plain prefix stays as the fallback.
     */
    public static function screen_allowed(string $screen_id): bool
    {
        if ('' === $screen_id) {
            return false;
        }
        $screens = apply_filters('wpmcp_pro_banner_screens', self::SCREENS);
        $screens = is_array($screens) ? array_map('strval', $screens) : self::SCREENS;
        if (in_array($screen_id, $screens, true)) {
            return true;
        }

        $hook = $GLOBALS['admin_page_hooks']['wpmcp'] ?? '';
        $real = is_string($hook) && '' !== $hook ? $hook . '_page_' : self::SCREEN_PREFIX;

        return 0 === strpos($screen_id, self::SCREEN_PREFIX) || 0 === strpos($screen_id, $real);
    }

    /**
     * The state rules, with the capability left to render(): licence,
     * screen, snooze and the permanent cap.
     */
    public function should_show(int $user_id, string $screen_id): bool
    {
        if (Gate::is_pro() || ! self::screen_allowed($screen_id)) {
            return false;
        }

        return ! $this->is_hidden_by($this->state($user_id));
    }

    /**
     * Records one dismissal for a user at the current time. A dismissal that
     * arrives while the banner is already hidden (a stale tab, a double
     * click) changes nothing: it must not restart the snooze clock or use up
     * one of the MAX_DISMISSALS.
     */
    public function dismiss(int $user_id): void
    {
        if ($user_id <= 0) {
            return;
        }
        $state = $this->state($user_id);
        if ($this->is_hidden_by($state)) {
            return;
        }
        update_user_meta($user_id, self::META_KEY, [
            'dismissed_at' => $this->now(),
            'dismissals'   => $state['dismissals'] + 1,
        ]);
    }

    /** Whether this is the dismissal that hides the banner for good. */
    private function next_dismissal_is_permanent(int $user_id): bool
    {
        return $this->state($user_id)['dismissals'] >= self::MAX_DISMISSALS - 1;
    }

    /** @param array{dismissed_at: int, dismissals: int} $state */
    private function is_hidden_by(array $state): bool
    {
        if ($state['dismissals'] >= self::MAX_DISMISSALS) {
            return true;
        }
        // A snooze from before the dated offer opened does not cover it: the
        // user dismissed a different offer. Their next dismissal is dated
        // inside the window, so after one showing the normal rules apply.
        $window = null !== self::campaign() ? self::campaign_window() : null;
        if (null !== $window && $state['dismissed_at'] < $window[0]) {
            return false;
        }

        return $state['dismissed_at'] + self::SNOOZE_DAYS * DAY_IN_SECONDS >= $this->now();
    }

    /** admin_notices callback. */
    public function render(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY) || ! function_exists('get_current_screen')) {
            return;
        }
        $screen = get_current_screen();
        if (null === $screen || ! $this->should_show(get_current_user_id(), (string) $screen->id)) {
            return;
        }

        $dismiss_url = wp_nonce_url(
            add_query_arg(
                [
                    'action'      => self::DISMISS_ACTION,
                    'redirect_to' => rawurlencode(self::current_url()),
                ],
                admin_url('admin-post.php')
            ),
            self::NONCE_ACTION
        );

        $campaign = self::campaign();
        if (null !== $campaign) {
            $this->render_campaign($campaign, $dismiss_url);
            return;
        }

        $offer    = self::offer();
        $builder  = self::builder();
        $headline = (string) self::builder_headline($builder);
        ?>
        <div class="notice notice-info wpmcp-pro-banner">
            <style>
                .wpmcp-pro-banner { padding: 16px 20px 14px; border-left-color: #1d4ed8; }
                .wpmcp-pro-banner__eyebrow { margin: 0 0 4px; font-size: 11px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: #1d4ed8; }
                .wpmcp-pro-banner h2 { margin: 0 0 8px; padding: 0; font-size: 17px; line-height: 1.3; }
                .wpmcp-pro-banner ul { margin: 0 0 12px; padding: 0; display: flex; flex-wrap: wrap; gap: 4px 24px; list-style: none; }
                .wpmcp-pro-banner li { margin: 0; padding-left: 16px; position: relative; }
                .wpmcp-pro-banner li::before { content: ""; position: absolute; left: 0; top: 9px; width: 7px; height: 7px; border-radius: 50%; background: #1d4ed8; }
                .wpmcp-pro-banner__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin: 0; }
                .wpmcp-pro-banner__actions code { padding: 2px 6px; }
            </style>
            <p class="wpmcp-pro-banner__eyebrow"><?php esc_html_e('WPMCP Pro', 'wpmcp'); ?></p>
            <h2><?php echo '' !== $headline ? esc_html($headline) : esc_html__('Pro keeps every snapshot, and builds Elementor pages too.', 'wpmcp'); ?></h2>
            <ul>
                <li><?php esc_html_e('Unlimited snapshot history while your licence is active', 'wpmcp'); ?></li>
                <?php if ('gutenberg' === $builder || 'elementor' === $builder) : ?>
                    <li><?php esc_html_e('Deep Elementor editing and page building', 'wpmcp'); ?></li>
                <?php else : ?>
                    <li><?php esc_html_e('Editing for Elementor, Bricks, Divi and other page builders', 'wpmcp'); ?></li>
                <?php endif; ?>
                <li><?php esc_html_e('Custom widget and block builders, forms adapter pack', 'wpmcp'); ?></li>
                <li><?php esc_html_e('WPMCP Cloud sync and priority support', 'wpmcp'); ?></li>
            </ul>
            <p class="wpmcp-pro-banner__actions">
                <a class="button button-primary" href="<?php echo esc_url($offer['url']); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e('See Pro pricing', 'wpmcp'); ?></a>
                <?php if ('' !== $offer['coupon']) : ?>
                <span>
                    <?php
                    printf(
                        /* translators: 1: coupon code, 2: percent off. */
                        esc_html__('Code %1$s takes %2$d%% off at checkout.', 'wpmcp'),
                        '<code>' . esc_html($offer['coupon']) . '</code>',
                        (int) $offer['percent']
                    );
                    ?>
                </span>
                <?php endif; ?>
                <?php $this->render_dismiss_link($dismiss_url); ?>
            </p>
        </div>
        <?php
    }

    /**
     * The dated offer: a lifetime deal that leads, with the yearly sale code
     * as a secondary link. The math comes from CAMPAIGN: the saving is list
     * price less offer price, and the years compared are the smallest whole
     * number of yearly payments that costs more than the offer.
     *
     * @param array{coupon: string, price: int, list_price: int, annual_price: int, sale_coupon: string, sale_percent: int, ends: int, url: string, sale_url: string} $campaign
     */
    private function render_campaign(array $campaign, string $dismiss_url): void
    {
        $until  = wp_date(_x('M j', 'offer end date', 'wpmcp'), $campaign['ends'], new \DateTimeZone('UTC'));
        $price  = '$' . number_format_i18n($campaign['price']);
        $saving = $campaign['list_price'] - $campaign['price'];
        $years  = $campaign['annual_price'] > 0 ? intdiv($campaign['price'], $campaign['annual_price']) + 1 : 0;
        ?>
        <div class="notice notice-info wpmcp-pro-banner wpmcp-pro-banner--offer">
            <style>
                .wpmcp-pro-banner { padding: 16px 20px 14px; border-left-color: #1d4ed8; }
                .wpmcp-pro-banner__eyebrow { margin: 0 0 4px; font-size: 11px; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: #1d4ed8; }
                .wpmcp-pro-banner h2 { margin: 0 0 6px; padding: 0; font-size: 17px; line-height: 1.3; }
                .wpmcp-pro-banner__line { margin: 0 0 12px; max-width: 760px; }
                .wpmcp-pro-banner__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; margin: 0; }
                .wpmcp-pro-banner__actions code { padding: 2px 6px; }
            </style>
            <p class="wpmcp-pro-banner__eyebrow">
                <?php
                /* translators: %s: last day of the offer, as a short date such as "Jan 5". */
                echo esc_html(sprintf(__('WPMCP Pro lifetime offer, until %s', 'wpmcp'), $until));
                ?>
            </p>
            <h2>
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: offer price, 2: usual price, both with the currency sign. */
                    __('WPMCP Pro on unlimited sites, for life: %1$s once instead of %2$s', 'wpmcp'),
                    $price,
                    '$' . number_format_i18n($campaign['list_price'])
                ));
                ?>
            </h2>
            <p class="wpmcp-pro-banner__line">
                <?php
                esc_html_e('Pay once and never renew: every Pro update, on every site you run.', 'wpmcp');
                if ($years > 0) {
                    echo ' ' . esc_html(sprintf(
                        /* translators: 1: number of years, 2: yearly price of the Unlimited plan with the currency sign. */
                        _n(
                            'It costs less than %1$d year of the Unlimited annual plan (%2$s a year).',
                            'It costs less than %1$d years of the Unlimited annual plan (%2$s a year).',
                            $years,
                            'wpmcp'
                        ),
                        $years,
                        '$' . number_format_i18n($campaign['annual_price'])
                    ));
                }
                if ($saving > 0) {
                    echo ' ' . esc_html(sprintf(
                        /* translators: %s: amount saved with the currency sign. */
                        __('You save %s today.', 'wpmcp'),
                        '$' . number_format_i18n($saving)
                    ));
                }
                ?>
            </p>
            <p class="wpmcp-pro-banner__actions">
                <a class="button button-primary" href="<?php echo esc_url($campaign['url']); ?>" target="_blank" rel="noopener noreferrer">
                    <?php
                    /* translators: %s: offer price with the currency sign. */
                    echo esc_html(sprintf(__('Get lifetime for %s', 'wpmcp'), $price));
                    ?>
                </a>
                <a class="wpmcp-pro-banner__secondary" href="<?php echo esc_url($campaign['sale_url']); ?>" target="_blank" rel="noopener noreferrer">
                    <?php
                    printf(
                        /* translators: 1: coupon code, 2: percent off. */
                        esc_html__('Prefer a yearly plan? Code %1$s takes %2$d%% off your first year.', 'wpmcp'),
                        '<code>' . esc_html($campaign['sale_coupon']) . '</code>',
                        absint($campaign['sale_percent'])
                    );
                    ?>
                </a>
                <?php $this->render_dismiss_link($dismiss_url); ?>
            </p>
        </div>
        <?php
    }

    /** The dismiss link, labelled for a snooze or for the permanent hide. */
    private function render_dismiss_link(string $dismiss_url): void
    {
        ?>
        <a href="<?php echo esc_url($dismiss_url); ?>">
            <?php
            if ($this->next_dismissal_is_permanent(get_current_user_id())) {
                esc_html_e('Do not show this again', 'wpmcp');
            } else {
                printf(
                    /* translators: %d: number of days the banner stays hidden. */
                    esc_html__('Hide for %d days', 'wpmcp'),
                    absint(self::SNOOZE_DAYS)
                );
            }
            ?>
        </a>
        <?php
    }

    /**
     * admin_post handler for dismissals: management capability + nonce, then a
     * redirect back to the referring screen.
     *
     * @param callable|null $redirector Test seam: receives the redirect URL
     *                                  instead of wp_safe_redirect + exit.
     * @return \WP_Error|null WP_Error on refusal when a $redirector is
     *                        injected; otherwise redirects and exits.
     */
    public function handle_dismiss(?callable $redirector = null)
    {
        $nonce      = is_string($_GET['_wpnonce'] ?? null) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';
        $authorized = current_user_can(Management_Access::CAPABILITY)
            && '' !== $nonce
            && wp_verify_nonce($nonce, self::NONCE_ACTION);

        if (! $authorized) {
            if (null !== $redirector) {
                return new \WP_Error('wpmcp_forbidden', __('You are not allowed to dismiss this notice.', 'wpmcp'));
            }
            wp_die(esc_html__('You are not allowed to dismiss this notice.', 'wpmcp'), 403);
        }

        $this->dismiss(get_current_user_id());

        // Sanitized twice on purpose, as Announcements does: wp_sanitize_redirect()
        // while still rawurlencoded, esc_url_raw() on the decoded URL.
        $redirect = is_string($_GET['redirect_to'] ?? null) ? esc_url_raw(rawurldecode(wp_sanitize_redirect(wp_unslash($_GET['redirect_to'])))) : '';
        $target   = '' !== $redirect ? $redirect : admin_url('admin.php?page=wpmcp');

        if (null !== $redirector) {
            $redirector($target);
            return null;
        }

        wp_safe_redirect($target, 302, 'wpmcp');
        exit;
    }

    /** @return array{dismissed_at: int, dismissals: int} */
    private function state(int $user_id): array
    {
        $raw = $user_id > 0 ? get_user_meta($user_id, self::META_KEY, true) : [];
        $raw = is_array($raw) ? $raw : [];

        return [
            'dismissed_at' => isset($raw['dismissed_at']) && is_numeric($raw['dismissed_at']) ? (int) $raw['dismissed_at'] : 0,
            'dismissals'   => isset($raw['dismissals']) && is_numeric($raw['dismissals']) ? max(0, (int) $raw['dismissals']) : 0,
        ];
    }

    private function now(): int
    {
        return self::clock();
    }

    private static function clock(): int
    {
        return self::$now_override ?? time();
    }

    /** The current wp-admin URL, for the post-dismiss redirect. */
    private static function current_url(): string
    {
        $uri = is_string($_SERVER['REQUEST_URI'] ?? null) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '';

        return '' !== $uri ? $uri : admin_url('admin.php?page=wpmcp');
    }
}
