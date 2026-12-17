<?php

declare(strict_types=1);

namespace WPMCP\Admin;

use WPMCP\Freemius\Bootstrap;
use WPMCP\Pro\Gate;
use WPMCP\RateLimit\Rate_Limiter;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * WPMCP > Upgrade: the Pro plans for a free install, on one plain screen.
 *
 * Plans, site counts, billing cycles and prices come from Freemius at
 * runtime (Pro_Pricing, cached); none are written here. The running offers
 * come from Promotions, so the page, like every surface that reads it,
 * switches them on and off on the same second. Without pricing data the page
 * says so and links to the public pricing page.
 *
 * Each plan card opens Freemius Checkout with its plan, site count, billing
 * cycle and coupon preset. When the plan has a free trial (Freemius
 * trial_period, public since 2026-12-17) and this site has not used one, a
 * trial action stands before the cards and opens the same checkout in trial
 * mode for the plan's smallest tier, with no coupon. When the licensing SDK's own checkout screen is
 * registered (the install has answered the opt-in), the link goes through it,
 * so the licence activates on this site when the purchase completes; before
 * that, it is a plain link to the hosted checkout.
 *
 * It replaces the SDK's stock pricing screen as the entry point: the SDK's
 * "Upgrade" submenu and Plugins-list link are hidden in favour of this page's,
 * and a visit to the SDK screen without a checkout in progress lands here.
 * The SDK screen stays registered (hidden), because its checkout=true mode is
 * the hand-off that activates the licence after a purchase.
 *
 * Managers only (Management_Access), never with an active Pro licence. The
 * off-directory flavors strip it with the Pro banner
 * (scripts/flavors/wporg/policy.php).
 *
 * @phpstan-import-type Pricing from Pro_Pricing
 * @phpstan-type Checkout array{url: string, external: bool}
 * @phpstan-type Offer array{list: float, price: ?float, code: string, deal: bool, checkout: Checkout}
 * @phpstan-type Card array{licenses: int, featured: bool, cycles: array<string, Offer>}
 * @phpstan-type PlanView array{id: int, title: string, cards: non-empty-list<Card>}
 * @phpstan-type Deal array{code: string, amount_off: int, ends: int, price: ?float, list_price: ?float, checkout: ?Checkout}
 * @phpstan-type Sale array{code: string, percent: int, ends: int}
 * @phpstan-type Trial array{days: int, card: bool, checkout: Checkout}
 * @phpstan-type View array{available: bool, cycle: string, currency: string, plans: list<PlanView>, deal: ?Deal, sale: ?Sale, trial: ?Trial, money_back_days: int, free_localhost: bool, pricing_url: string}
 */
final class Upgrade_Page
{
    public const SLUG = 'wpmcp-upgrade';

    /** The public pricing page, the fallback when Freemius cannot be reached. */
    public const PRICING_URL = 'https://wpmcp-pro.com/pricing';

    /** The SDK's pricing screen: the menu slug plus its "pricing" page id. */
    private const SDK_PRICING_SLUG = 'wpmcp-pricing';

    private const CHECKOUT_URL = 'https://checkout.freemius.com/plugin/%d/plan/%d/';

    /** Test seam: the clock. Guarded by WPMCP_TESTING. */
    private static ?int $now_override = null;

    public static function set_now_for_tests(?int $now): void
    {
        if (! defined('WPMCP_TESTING') || true !== constant('WPMCP_TESTING')) {
            return;
        }
        self::$now_override = $now;
    }

    /**
     * Hooks the screen and the redirects onto it. Every callback self-gates
     * on available(), so registration is always safe.
     */
    public static function register(): self
    {
        $instance = new self();
        add_action('admin_menu', [$instance, 'add_menu'], 20);
        add_action('admin_init', [$instance, 'redirect_sdk_pricing']);
        // The SDK's apply_filters name for its submenu visibility
        // (FS_Admin_Menu_Manager::is_submenu_item_visible), affixed with the
        // product slug.
        add_filter('fs_is_submenu_visible_wpmcp', [self::class, 'filter_sdk_submenu'], 10, 2);
        add_filter('wpmcp_pro_banner_offer', [self::class, 'filter_banner_offer'], 20);
        $file = defined('WPMCP_FILE') ? constant('WPMCP_FILE') : null;
        if (is_string($file)) {
            add_filter('plugin_action_links_' . plugin_basename($file), [self::class, 'filter_action_links']);
        }

        return $instance;
    }

    /** Whether the current user gets this page: a manager on a free install. */
    public static function available(): bool
    {
        return current_user_can(Management_Access::CAPABILITY) && ! Gate::is_pro();
    }

    /** admin_menu callback: the "Upgrade" entry, last under WPMCP. */
    public function add_menu(): void
    {
        if (! self::available()) {
            return;
        }
        $hook = add_submenu_page(
            'wpmcp',
            __('WPMCP Pro', 'wpmcp'),
            _x('Upgrade', 'admin menu', 'wpmcp'),
            Management_Access::CAPABILITY,
            self::SLUG,
            [$this, 'render']
        );
        if (is_string($hook) && '' !== $hook) {
            add_action('load-' . $hook, [self::class, 'quiet_notices']);
        }
    }

    /**
     * The page is the offer, so the Pro banner (and every other notice) stays
     * off it, as the SDK's pricing screen it replaces kept them off.
     */
    public static function quiet_notices(): void
    {
        remove_all_actions('admin_notices');
        remove_all_actions('all_admin_notices');
    }

    /**
     * This page's URL with query arguments.
     *
     * @param array<string, string> $args
     */
    public static function url(array $args = []): string
    {
        return add_query_arg(array_map('rawurlencode', $args), admin_url('admin.php?page=' . self::SLUG));
    }

    /**
     * Hides the SDK's own "Upgrade" submenu (and with it its Plugins-list
     * link, which checks the same visibility) wherever this page stands in.
     *
     */
    public static function filter_sdk_submenu(mixed $visible, mixed $id = ''): mixed
    {
        return 'pricing' === $id && self::available() ? false : $visible;
    }

    /**
     * Points the Pro banner at this page instead of the public pricing page,
     * once this page is registered for the current user. The banner appends
     * its coupon and UTM parameters to whatever base this returns, and the
     * page carries both on to checkout. Outside wp-admin (an MCP tool refusal
     * builds the same offer during a REST request) the public page stays.
     *
     */
    public static function filter_banner_offer(mixed $offer): mixed
    {
        if (! is_array($offer) || ! is_admin() || '' === menu_page_url(self::SLUG, false)) {
            return $offer;
        }
        $offer['url'] = self::url();

        return $offer;
    }

    /**
     * The Plugins-list "Upgrade" link, replacing the SDK's.
     */
    public static function filter_action_links(mixed $links): mixed
    {
        if (! is_array($links) || ! self::available()) {
            return $links;
        }
        $links['upgrade'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(self::url(Promotions::utm(self::clock(), 'plugins-list', 'upgrade-page'))),
            esc_html_x('Upgrade', 'plugins list action', 'wpmcp')
        );

        return $links;
    }

    /**
     * admin_init: a visit to the SDK's pricing screen that is not part of a
     * checkout lands on this page (see sdk_pricing_redirect()).
     */
    public function redirect_sdk_pricing(): void
    {
        $target = self::sdk_pricing_redirect(wp_unslash($_GET)); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing of a GET screen.
        if (null === $target) {
            return;
        }
        wp_safe_redirect($target, 302, 'wpmcp');
        exit;
    }

    /**
     * Where a request for the SDK's pricing screen goes instead, or null to
     * let it through. Only a plain visit is redirected, so every SDK
     * "Upgrade" or "Pricing" link shows this page; anything carrying
     * checkout (the purchase hand-off and its return) is left to the SDK.
     * The billing cycle it asked for is kept.
     *
     * @param array<mixed> $query The request's GET values, unslashed.
     */
    public static function sdk_pricing_redirect(array $query): ?string
    {
        $page = isset($query['page']) && is_string($query['page']) ? sanitize_key($query['page']) : '';
        if (self::SDK_PRICING_SLUG !== $page || isset($query['checkout']) || ! self::available()) {
            return null;
        }
        $args = Promotions::utm(self::clock(), 'freemius-menu', 'upgrade-page');
        if (isset($query['billing_cycle']) && 'lifetime' === $query['billing_cycle']) {
            $args['billing_cycle'] = 'lifetime';
        }

        return self::url($args);
    }

    /**
     * Everything the screen shows, computed from the pricing data, the clock
     * and the request; render() only prints it.
     *
     * $query carries the request's coupon, billing_cycle and utm_* values
     * (cleaned here). A coupon in the request (the banner's) applies to
     * every card no running offer covers.
     *
     * @param Pricing|null          $pricing Pro_Pricing::get() output.
     * @param array<string, string> $query
     * @return View
     */
    public static function view(?array $pricing, int $now, array $query = []): array
    {
        $sale   = Promotions::sale($now);
        $deal   = Promotions::lifetime_deal($now);
        $utm    = self::utm($query, $now);
        $coupon = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $query['coupon'] ?? '');
        $coupon = strlen($coupon) <= 32 ? $coupon : '';

        $view = [
            'available'       => false,
            'cycle'           => 'lifetime' === ($query['billing_cycle'] ?? '') ? 'lifetime' : 'annual',
            'currency'        => null !== $pricing ? $pricing['currency'] : 'usd',
            'plans'           => [],
            'deal'            => null,
            'sale'            => null === $sale ? null : ['code' => $sale['code'], 'percent' => $sale['percent'], 'ends' => $sale['ends']],
            'trial'           => null,
            'money_back_days' => null !== $pricing ? $pricing['money_back_days'] : 0,
            'free_localhost'  => null !== $pricing && $pricing['free_localhost'],
            'pricing_url'     => add_query_arg($utm + ('' !== $coupon ? ['coupon' => $coupon] : []), self::PRICING_URL),
        ];
        if (null !== $deal) {
            $view['deal'] = ['code' => $deal['code'], 'amount_off' => $deal['amount_off'], 'ends' => $deal['ends'], 'price' => null, 'list_price' => null, 'checkout' => null];
        }
        if (null === $pricing) {
            return $view;
        }

        foreach ($pricing['plans'] as $plan) {
            $cards = [];
            foreach ($plan['tiers'] as $tier) {
                $card = ['licenses' => $tier['licenses'], 'featured' => false, 'cycles' => []];
                foreach (['annual' => $tier['annual'], 'lifetime' => $tier['lifetime']] as $cycle => $list) {
                    if (null === $list) {
                        continue;
                    }
                    $is_deal = null !== $deal && $deal['cycle'] === $cycle && $deal['licenses'] === $tier['licenses'] && $list > $deal['amount_off'];
                    $code    = $coupon;
                    $price   = null;
                    if (null !== $deal && $is_deal) {
                        $code  = $deal['code'];
                        $price = round($list - $deal['amount_off'], 2);
                    } elseif (null !== $sale) {
                        $code  = $sale['code'];
                        $price = round($list * (100 - $sale['percent']) / 100, 2);
                    }
                    $checkout                = self::checkout($plan['id'], $tier['licenses'], $cycle, $code, $utm);
                    $card['cycles'][ $cycle ] = ['list' => $list, 'price' => $price, 'code' => $code, 'deal' => $is_deal, 'checkout' => $checkout];
                    if (null === $deal || ! $is_deal) {
                        continue;
                    }
                    $card['featured'] = true;
                    $view['deal']     = ['code' => $deal['code'], 'amount_off' => $deal['amount_off'], 'ends' => $deal['ends'], 'price' => $price, 'list_price' => $list, 'checkout' => $checkout];
                }
                if ([] !== $card['cycles']) {
                    $cards[] = $card;
                }
            }
            if ([] !== $cards) {
                $view['plans'][] = ['id' => $plan['id'], 'title' => $plan['title'], 'cards' => $cards];
            }
        }
        $view['available'] = [] !== $view['plans'];
        if ($view['available']) {
            $view['trial'] = self::trial($pricing, $utm);
        }

        return $view;
    }

    /**
     * The free trial offer: the first plan with a trial, for its smallest
     * tier (this site), annual, without a coupon. Null when no plan has one
     * or this site has already used its trial (the licensing SDK knows once
     * the install is connected; before that, Freemius checks at checkout).
     *
     * @param Pricing               $pricing
     * @param array<string, string> $utm
     * @return Trial|null
     */
    private static function trial(array $pricing, array $utm): ?array
    {
        $fs   = Bootstrap::fs();
        $used = null !== $fs && is_callable([$fs, 'is_trial_utilized']) ? call_user_func([$fs, 'is_trial_utilized']) : false;
        if (true === $used) {
            return null;
        }
        foreach ($pricing['plans'] as $plan) {
            if ($plan['trial_days'] <= 0) {
                continue;
            }

            return [
                'days'     => $plan['trial_days'],
                'card'     => $plan['trial_card'],
                'checkout' => self::checkout($plan['id'], $plan['tiers'][0]['licenses'], 'annual', '', $utm, true, $plan['trial_card']),
            ];
        }

        return null;
    }

    /**
     * The checkout link for one card. Through the SDK's checkout screen when
     * it is registered, so the purchase activates the licence here; the
     * hosted checkout otherwise. Every value is a preset the buyer can still
     * change on the checkout.
     *
     * With $trial the checkout opens in trial mode: through the SDK screen
     * as its own trial flag, on the hosted checkout as trial=free (no
     * payment method) or trial=paid ($card).
     *
     * The coupon goes out as its in-dashboard alias
     * (Promotions::checkout_code(): YEAREND20WP, LIFETIME199WP), the marker
     * that keeps the website's purchase tracker from joining this purchase
     * to a website visitor's session. The page itself shows the public code.
     *
     * @param array<string, string> $utm
     * @return Checkout
     */
    public static function checkout(int $plan_id, int $licenses, string $cycle, string $coupon, array $utm, bool $trial = false, bool $card = false): array
    {
        $params = [
            'plan_id'       => (string) $plan_id,
            'licenses'      => 0 === $licenses ? 'unlimited' : (string) $licenses,
            'billing_cycle' => $cycle,
        ];
        if ('' !== $coupon) {
            $params['coupon'] = Promotions::checkout_code($coupon);
        }
        $params += $utm;

        $fs = Bootstrap::fs();
        if (null !== $fs && self::sdk_checkout_registered()) {
            $sdk_checkout = [$fs, 'checkout_url'];
            $url          = is_callable($sdk_checkout) ? call_user_func($sdk_checkout, $cycle, $trial, $params) : null;
            if (is_string($url) && '' !== $url) {
                return ['url' => $url, 'external' => false];
            }
        }

        $id = defined('WPMCP_FS_ID') ? constant('WPMCP_FS_ID') : 0;
        $id = is_numeric($id) ? (int) $id : 0;
        unset($params['plan_id']);
        if ($trial) {
            $params = ['trial' => $card ? 'paid' : 'free'] + $params;
        }

        return ['url' => add_query_arg(array_map('rawurlencode', $params), sprintf(self::CHECKOUT_URL, $id, $plan_id)), 'external' => true];
    }

    /** The clock: the test override, else now. */
    private static function clock(): int
    {
        return self::$now_override ?? time();
    }

    /** Whether the SDK's pricing screen (hidden or not) is a registered admin page. */
    private static function sdk_checkout_registered(): bool
    {
        $pages = $GLOBALS['_registered_pages'] ?? [];
        if (! is_array($pages)) {
            return false;
        }
        foreach (array_keys($pages) as $hook) {
            if (str_ends_with((string) $hook, '_page_' . self::SDK_PRICING_SLUG)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The attribution the page carries on to checkout and the pricing page:
     * the request's utm_* values, cleaned, over the page's own defaults
     * (Promotions::utm() for the upgrade-page screen at $now).
     *
     * @param array<string, string> $query
     * @return array<string, string>
     */
    private static function utm(array $query, int $now): array
    {
        $utm = Promotions::utm($now, 'upgrade-page', 'upgrade-page');
        foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
            $value = (string) preg_replace('/[^a-z0-9_-]/', '', strtolower($query[ $key ] ?? ''));
            if ('' !== $value && strlen($value) <= 64) {
                $utm[ $key ] = $value;
            }
        }

        return $utm;
    }

    /** A price in the page's currency: "$49", "$39.20". */
    public static function money(float $amount, string $currency): string
    {
        $symbols = ['usd' => '$', 'eur' => "\u{20AC}", 'gbp' => "\u{00A3}"];
        $number  = floor($amount) === $amount ? number_format_i18n($amount) : number_format_i18n($amount, 2);

        return isset($symbols[ $currency ]) ? $symbols[ $currency ] . $number : strtoupper($currency) . ' ' . $number;
    }

    /** "1 site", "10 sites", "Unlimited sites". */
    private static function sites_label(int $licenses): string
    {
        if (0 === $licenses) {
            return __('Unlimited sites', 'wpmcp');
        }

        /* translators: %s: number of sites a licence covers. */
        return sprintf(_n('%s site', '%s sites', $licenses, 'wpmcp'), number_format_i18n($licenses));
    }

    /** An offer's end, in UTC: "<day> <month> <year> at <HH:MM> UTC". */
    private static function ends_label(int $ends): string
    {
        $utc = new \DateTimeZone('UTC');

        /* translators: 1: date, 2: time of day, both in UTC. */
        return sprintf(__('%1$s at %2$s UTC', 'wpmcp'), wp_date('j F Y', $ends, $utc), wp_date('H:i', $ends, $utc));
    }

    /**
     * What Pro adds, in the words the readme and the banner already use, so
     * the page claims nothing those do not.
     *
     * @return list<string>
     */
    private static function features(): array
    {
        return [
            __('Unlimited snapshot history while your licence is active, so every change your assistant makes can be rolled back', 'wpmcp'),
            __('Deep Elementor editing and page building, plus editing for Bricks, Divi and other page builders', 'wpmcp'),
            __('Custom widget and block builders, with WPMCP Cloud sync for their specs', 'wpmcp'),
            __('The forms adapter pack: Gravity Forms, WPForms, Formidable, Ninja Forms and Fluent Forms', 'wpmcp'),
            __('The Pro integrations for courses, memberships, funnels and the other plugins marked Pro in the readme', 'wpmcp'),
            __('Priority support', 'wpmcp'),
        ];
    }

    /** Submenu callback. */
    public function render(): void
    {
        if (! current_user_can(Management_Access::CAPABILITY)) {
            return;
        }
        echo '<div class="wrap wpmcp-upgrade">';
        if (Gate::is_pro()) {
            echo '<h1>' . esc_html__('WPMCP Pro', 'wpmcp') . '</h1>';
            echo '<p>' . esc_html__('Your Pro licence is active on this site.', 'wpmcp') . '</p></div>';
            return;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only: coupon, cycle and attribution presets.
        $query = [];
        foreach (['coupon', 'billing_cycle', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content'] as $key) {
            if (isset($_GET[ $key ]) && is_string($_GET[ $key ])) {
                $query[ $key ] = sanitize_text_field(wp_unslash($_GET[ $key ]));
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        $view = self::view(Pro_Pricing::get(), self::clock(), $query);
        $this->print_styles();
        echo '<hr class="wp-header-end">';
        $this->print_intro();
        $this->print_offers($view);
        if ($view['available']) {
            $this->print_plans($view);
        } else {
            $this->print_fallback($view);
        }
        $this->print_features();
        $this->print_notes($view);
        echo '</div>';
    }

    private function print_intro(): void
    {
        $usage = sprintf(
            /* translators: %d: default number of actions a minute the safety speed limit allows. */
            __('No usage caps or credits: use your own Claude, ChatGPT, Cursor or any MCP client as much as your AI plan allows. A built-in safety speed limit (%d actions a minute, adjustable) stops a runaway agent from flooding your site.', 'wpmcp'),
            Rate_Limiter::DEFAULT_LIMIT
        );
        ?>
        <header class="wpmcp-upgrade__hero">
            <svg class="wpmcp-upgrade__arc" viewBox="0 0 400 400" aria-hidden="true" focusable="false">
                <circle cx="200" cy="200" r="172" fill="none" stroke="rgba(34,211,238,.12)" stroke-width="1.5" />
                <path d="M212 372 A172 172 0 0 1 188 28" fill="none" stroke="#22d3ee" stroke-width="9" stroke-linecap="round" />
                <path d="M186 11 L236 39 L186 68 Z" fill="#22d3ee" />
            </svg>
            <div class="wpmcp-upgrade__hero-text">
                <h1 class="wpmcp-upgrade__product"><?php esc_html_e('WPMCP Pro', 'wpmcp'); ?></h1>
                <p class="wpmcp-upgrade__headline"><?php esc_html_e('Let your AI assistant do the site work for you, and undo any of it.', 'wpmcp'); ?></p>
                <p class="wpmcp-upgrade__lead"><?php esc_html_e('Pro takes the assistant you already use past posts and blocks: it builds and edits in your page builder, works with your forms, courses, memberships and funnels, and keeps every snapshot, so nothing it changes is permanent.', 'wpmcp'); ?></p>
                <p class="wpmcp-upgrade__lead"><?php echo esc_html($usage); ?></p>
            </div>
        </header>
        <?php
    }

    /** @param View $view */
    private function print_offers(array $view): void
    {
        $deal = $view['deal'];
        $sale = $view['sale'];
        if (null === $deal && null === $sale) {
            return;
        }
        $currency = $view['currency'];
        ?>
        <section class="wpmcp-upgrade__offer" aria-labelledby="wpmcp-upgrade-offer-title">
            <?php if (null !== $deal) : ?>
                <p class="wpmcp-upgrade__eyebrow" id="wpmcp-upgrade-offer-title"><?php esc_html_e('December offer', 'wpmcp'); ?></p>
                <p class="wpmcp-upgrade__offer-line">
                    <?php
                    if (null !== $deal['price']) {
                        printf(
                            /* translators: 1: offer price, 2: list price (struck through). */
                            esc_html__('Unlimited sites, lifetime licence: %1$s once instead of %2$s.', 'wpmcp'),
                            '<strong>' . esc_html(self::money($deal['price'], $currency)) . '</strong>',
                            '<del>' . esc_html(self::money((float) $deal['list_price'], $currency)) . '</del>'
                        );
                    } else {
                        printf(
                            /* translators: %s: amount off in US dollars. */
                            esc_html__('Unlimited sites, lifetime licence: %s off.', 'wpmcp'),
                            '<strong>' . esc_html(self::money((float) $deal['amount_off'], 'usd')) . '</strong>'
                        );
                    }
                    ?>
                </p>
                <p>
                    <?php
                    printf(
                        /* translators: 1: coupon code, 2: end date and time in UTC. */
                        esc_html__('Code %1$s is applied at checkout. Ends %2$s.', 'wpmcp'),
                        '<code>' . esc_html($deal['code']) . '</code>',
                        esc_html(self::ends_label($deal['ends']))
                    );
                    ?>
                </p>
                <?php if (null !== $deal['checkout']) : ?>
                    <p><?php $this->print_checkout_link($deal['checkout'], __('Get the lifetime offer', 'wpmcp'), __('Get the December offer: unlimited sites, lifetime licence', 'wpmcp'), true); ?></p>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (null !== $sale) : ?>
                <p class="wpmcp-upgrade__offer-sale"<?php echo null === $deal ? ' id="wpmcp-upgrade-offer-title"' : ''; ?>>
                    <?php
                    printf(
                        null !== $deal
                            /* translators: 1: coupon code, 2: percent off, 3: end date and time in UTC. */
                            ? esc_html__('Year-end sale: code %1$s takes %2$d%% off the first payment of every other plan. Ends %3$s.', 'wpmcp')
                            /* translators: 1: coupon code, 2: percent off, 3: end date and time in UTC. */
                            : esc_html__('Year-end sale: code %1$s takes %2$d%% off the first payment of every plan. Ends %3$s.', 'wpmcp'),
                        '<code>' . esc_html($sale['code']) . '</code>',
                        absint($sale['percent']),
                        esc_html(self::ends_label($sale['ends']))
                    );
                    if ($view['available']) {
                        echo ' ' . esc_html__('The plan links below apply it for you.', 'wpmcp');
                    }
                    ?>
                </p>
            <?php endif; ?>
        </section>
        <?php
    }

    /** @param View $view */
    private function print_plans(array $view): void
    {
        $currency = $view['currency'];
        $lifetime = 'lifetime' === $view['cycle'];
        ?>
        <section class="wpmcp-upgrade__pricing" aria-labelledby="wpmcp-upgrade-plans-title">
            <h2 id="wpmcp-upgrade-plans-title"><?php esc_html_e('Choose your plan', 'wpmcp'); ?></h2>
            <?php $this->print_trial($view); ?>
            <input type="radio" class="wpmcp-upgrade__radio screen-reader-text" name="wpmcp_upgrade_cycle" id="wpmcp-upgrade-annual" value="annual"<?php checked(! $lifetime); ?>>
            <input type="radio" class="wpmcp-upgrade__radio screen-reader-text" name="wpmcp_upgrade_cycle" id="wpmcp-upgrade-lifetime" value="lifetime"<?php checked($lifetime); ?>>
            <div class="wpmcp-upgrade__toggle" role="group" aria-label="<?php esc_attr_e('Billing', 'wpmcp'); ?>">
                <label for="wpmcp-upgrade-annual"><?php esc_html_e('Yearly', 'wpmcp'); ?></label>
                <label for="wpmcp-upgrade-lifetime"><?php esc_html_e('Lifetime', 'wpmcp'); ?></label>
            </div>
            <?php foreach ($view['plans'] as $plan) : ?>
                <?php if (count($view['plans']) > 1) : ?>
                    <h3><?php echo esc_html($plan['title']); ?></h3>
                <?php endif; ?>
                <ul class="wpmcp-upgrade__cards">
                    <?php foreach ($plan['cards'] as $card) : ?>
                        <?php $sites = self::sites_label($card['licenses']); ?>
                        <li class="wpmcp-upgrade__card<?php echo $card['featured'] ? ' is-featured' : ''; ?>">
                            <h3 class="wpmcp-upgrade__sites"><?php echo esc_html($sites); ?></h3>
                            <?php foreach ($card['cycles'] as $cycle => $offer) : ?>
                                <div class="wpmcp-upgrade__cycle wpmcp-upgrade__cycle--<?php echo esc_attr($cycle); ?>">
                                    <?php if ($offer['deal']) : ?>
                                        <span class="wpmcp-upgrade__badge"><?php esc_html_e('December offer', 'wpmcp'); ?></span>
                                    <?php endif; ?>
                                    <?php $this->print_price($offer, $cycle, $currency); ?>
                                    <?php
                                    $this->print_checkout_link(
                                        $offer['checkout'],
                                        __('Choose', 'wpmcp'),
                                        sprintf(
                                            /* translators: 1: site count ("10 sites"), 2: billing ("yearly" or "lifetime"). */
                                            __('Choose Pro for %1$s, %2$s', 'wpmcp'),
                                            $sites,
                                            'lifetime' === $cycle ? __('lifetime licence', 'wpmcp') : __('billed yearly', 'wpmcp')
                                        ),
                                        $offer['deal']
                                    );
                                    ?>
                                </div>
                            <?php endforeach; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endforeach; ?>
        </section>
        <?php
    }

    /** @param View $view */
    private function print_trial(array $view): void
    {
        $trial = $view['trial'];
        if (null === $trial) {
            return;
        }
        $days     = $trial['days'];
        $checkout = $trial['checkout'];
        /* translators: %d: number of days the free trial lasts. */
        $label = sprintf(__('Start your free %d-day trial', 'wpmcp'), $days);
        ?>
        <div class="wpmcp-upgrade__trial" id="wpmcp-upgrade-trial">
            <div class="wpmcp-upgrade__trial-text">
                <p class="wpmcp-upgrade__trial-title">
                    <?php
                    /* translators: %d: number of days the free trial lasts. */
                    echo esc_html(sprintf(__('Try Pro free for %d days on this site', 'wpmcp'), $days));
                    ?>
                </p>
                <p>
                    <?php
                    if ($trial['card']) {
                        esc_html_e('Starting the trial asks for a payment method. Cancel before it ends and nothing is charged.', 'wpmcp');
                    } else {
                        esc_html_e('No card needed. When the trial ends nothing is charged: the Pro tools stop and everything free keeps working.', 'wpmcp');
                    }
                    ?>
                </p>
            </div>
            <?php
            printf(
                '<a class="button wpmcp-upgrade__trial-button" href="%1$s"%2$s>%3$s<span class="screen-reader-text"> (%4$s)</span></a>',
                esc_url($checkout['url']),
                $checkout['external'] ? ' target="_blank" rel="noopener noreferrer"' : '',
                esc_html($label),
                esc_html($checkout['external'] ? __('opens Freemius Checkout in a new tab', 'wpmcp') : __('opens Freemius Checkout', 'wpmcp'))
            );
            ?>
        </div>
        <?php
    }

    /** @param Offer $offer */
    private function print_price(array $offer, string $cycle, string $currency): void
    {
        $unit = 'lifetime' === $cycle ? __('once', 'wpmcp') : __('per year', 'wpmcp');
        if ($offer['deal']) {
            ?>
            <p class="wpmcp-upgrade__price">
                <span class="wpmcp-upgrade__amount"><?php echo esc_html(self::money((float) $offer['price'], $currency)); ?></span>
                <span class="wpmcp-upgrade__unit"><?php echo esc_html($unit); ?></span>
            </p>
            <p class="wpmcp-upgrade__note">
                <?php
                printf(
                    /* translators: 1: list price (struck through), 2: coupon code. */
                    esc_html__('Instead of %1$s, with %2$s', 'wpmcp'),
                    '<del>' . esc_html(self::money($offer['list'], $currency)) . '</del>',
                    '<code>' . esc_html($offer['code']) . '</code>'
                );
                ?>
            </p>
            <?php
            return;
        }
        ?>
        <p class="wpmcp-upgrade__price">
            <span class="wpmcp-upgrade__amount"><?php echo esc_html(self::money($offer['list'], $currency)); ?></span>
            <span class="wpmcp-upgrade__unit"><?php echo esc_html($unit); ?></span>
        </p>
        <p class="wpmcp-upgrade__note">
            <?php
            if (null !== $offer['price']) {
                printf(
                    'lifetime' === $cycle
                        /* translators: 1: sale price, 2: coupon code. */
                        ? esc_html__('%1$s with %2$s', 'wpmcp')
                        /* translators: 1: sale price, 2: coupon code. */
                        : esc_html__('%1$s the first year with %2$s', 'wpmcp'),
                    '<strong>' . esc_html(self::money($offer['price'], $currency)) . '</strong>',
                    '<code>' . esc_html($offer['code']) . '</code>'
                );
            } elseif ('' !== $offer['code']) {
                printf(
                    /* translators: %s: coupon code. */
                    esc_html__('Code %s is applied at checkout', 'wpmcp'),
                    '<code>' . esc_html($offer['code']) . '</code>'
                );
            } else {
                echo '&nbsp;';
            }
            ?>
        </p>
        <?php
    }

    /** @param Checkout $checkout */
    private function print_checkout_link(array $checkout, string $label, string $accessible, bool $primary): void
    {
        printf(
            '<a class="button %1$s" href="%2$s"%3$s>%4$s<span class="screen-reader-text"> (%5$s)</span></a>',
            $primary ? 'button-primary button-hero' : 'button-primary',
            esc_url($checkout['url']),
            $checkout['external'] ? ' target="_blank" rel="noopener noreferrer"' : '',
            esc_html($label),
            esc_html($checkout['external'] ? $accessible . ', ' . __('opens Freemius Checkout in a new tab', 'wpmcp') : $accessible)
        );
    }

    /** @param View $view */
    private function print_fallback(array $view): void
    {
        ?>
        <div class="notice notice-warning inline wpmcp-upgrade__fallback">
            <p><?php esc_html_e('Current plans and prices could not be loaded from Freemius, the licensing service, just now.', 'wpmcp'); ?></p>
            <p>
                <a class="button button-primary" href="<?php echo esc_url($view['pricing_url']); ?>" target="_blank" rel="noopener noreferrer">
                    <?php esc_html_e('See plans and prices on wpmcp-pro.com', 'wpmcp'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'wpmcp'); ?></span>
                </a>
            </p>
        </div>
        <?php
    }

    private function print_features(): void
    {
        ?>
        <section class="wpmcp-upgrade__features" aria-labelledby="wpmcp-upgrade-features-title">
            <h2 id="wpmcp-upgrade-features-title"><?php esc_html_e('What you get with Pro', 'wpmcp'); ?></h2>
            <ul>
                <?php foreach (self::features() as $feature) : ?>
                    <li><?php echo esc_html($feature); ?></li>
                <?php endforeach; ?>
            </ul>
        </section>
        <?php
    }

    /** @param View $view */
    private function print_notes(array $view): void
    {
        if ($view['money_back_days'] <= 0 && ! $view['free_localhost'] && ! $view['available']) {
            return;
        }
        ?>
        <ul class="wpmcp-upgrade__notes">
            <?php if ($view['money_back_days'] > 0) : ?>
                <li>
                    <?php
                    printf(
                        /* translators: %d: number of days. */
                        esc_html__('%d-day money-back guarantee.', 'wpmcp'),
                        absint($view['money_back_days'])
                    );
                    ?>
                </li>
            <?php endif; ?>
            <?php if ($view['free_localhost']) : ?>
                <li><?php esc_html_e('Local development sites (localhost) do not use up a licence.', 'wpmcp'); ?></li>
            <?php endif; ?>
            <?php if ($view['available']) : ?>
                <li><?php esc_html_e('Checkout is handled by Freemius, the licensing service WPMCP uses.', 'wpmcp'); ?></li>
                <li>
                    <a href="<?php echo esc_url($view['pricing_url']); ?>" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('Compare plans on wpmcp-pro.com', 'wpmcp'); ?><span class="screen-reader-text"> <?php esc_html_e('(opens in a new tab)', 'wpmcp'); ?></span>
                    </a>
                </li>
            <?php endif; ?>
        </ul>
        <?php
    }

    private function print_styles(): void
    {
        ?>
        <style>
            .wpmcp-upgrade { --u-night: #0c1620; --u-night-2: #17293a; --u-arc: #22d3ee; --u-teal: #0a7286; --u-ink: #13212c; --u-slate: #55636f; --u-quiet: #6b7883; --u-line: #dce3e8; --u-mist: #f3f6f8; max-width: 1120px; color: var(--u-slate); font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Oxygen-Sans, Ubuntu, Cantarell, "Helvetica Neue", sans-serif; }
            .wpmcp-upgrade *, .wpmcp-upgrade *::before, .wpmcp-upgrade *::after { box-sizing: border-box; }
            .wpmcp-upgrade a { color: var(--u-teal); }
            .wpmcp-upgrade a:focus-visible, .wpmcp-upgrade label:focus-visible { outline: 2px solid var(--u-teal); outline-offset: 2px; box-shadow: none; border-radius: 6px; }
            .wpmcp-upgrade__hero { position: relative; overflow: hidden; margin: 18px 0 0; padding: 44px 48px; background: var(--u-night); border-radius: 20px; color: #e6eef3; isolation: isolate; }
            .wpmcp-upgrade__arc { position: absolute; z-index: -1; top: 50%; right: -60px; width: 360px; height: 360px; transform: translateY(-50%); }
            .wpmcp-upgrade__hero-text { max-width: 640px; }
            .wpmcp-upgrade .wpmcp-upgrade__product { margin: 0 0 14px; padding: 0; color: var(--u-arc); font-size: 14px; font-weight: 600; line-height: 1.3; }
            .wpmcp-upgrade__headline { margin: 0 0 16px; color: #fff; font-size: 30px; font-weight: 600; letter-spacing: -0.02em; line-height: 1.2; }
            .wpmcp-upgrade__lead { margin: 0 0 10px; color: #a9bac6; font-size: 14.5px; line-height: 1.6; }
            .wpmcp-upgrade__lead:last-child { margin-bottom: 0; }
            .wpmcp-upgrade h2 { margin: 44px 0 16px; color: var(--u-ink); font-size: 20px; font-weight: 600; letter-spacing: -0.01em; }
            .wpmcp-upgrade h3 { color: var(--u-ink); }
            .wpmcp-upgrade code { padding: 1px 6px; background: var(--u-mist); border: 1px solid var(--u-line); border-radius: 6px; color: var(--u-ink); font-size: 12.5px; white-space: nowrap; }
            .wpmcp-upgrade__offer { margin: 20px 0 0; padding: 24px 28px; background: #fff; border: 1px solid #bfe3ea; border-radius: 16px; box-shadow: 0 1px 2px rgba(12,22,32,.05); }
            .wpmcp-upgrade__offer p { margin: 0 0 10px; }
            .wpmcp-upgrade__offer p:last-child { margin-bottom: 0; }
            .wpmcp-upgrade__eyebrow { color: var(--u-teal); font-size: 13px; font-weight: 600; }
            .wpmcp-upgrade__offer-line { color: var(--u-ink); font-size: 18px; line-height: 1.45; }
            .wpmcp-upgrade__offer-line strong { font-size: 22px; }
            .wpmcp-upgrade__offer-line del { color: var(--u-quiet); }
            .wpmcp-upgrade__offer-sale { padding-top: 12px; border-top: 1px solid var(--u-mist); color: var(--u-slate); font-size: 13.5px; }
            .wpmcp-upgrade .button.button-primary { height: auto; min-height: 44px; padding: 0 22px; background: var(--u-night); border: 0; border-radius: 12px; box-shadow: none; color: #fff; font-size: 14px; font-weight: 600; line-height: 44px; text-shadow: none; }
            .wpmcp-upgrade .button.button-primary:hover { background: var(--u-night-2); color: #fff; }
            .wpmcp-upgrade .button.button-primary:focus-visible { outline: 3px solid var(--u-teal); outline-offset: 3px; box-shadow: none; }
            .wpmcp-upgrade .button.button-hero { min-height: 48px; padding: 0 26px; font-size: 15px; line-height: 48px; }
            .wpmcp-upgrade__trial { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px 28px; margin: 0 0 22px; padding: 20px 24px; background: #effafc; border: 1px solid #bfe3ea; border-radius: 16px; }
            .wpmcp-upgrade__trial-text { flex: 1 1 360px; }
            .wpmcp-upgrade__trial p { margin: 0; color: var(--u-slate); font-size: 13.5px; line-height: 1.55; }
            .wpmcp-upgrade .wpmcp-upgrade__trial-title { margin: 0 0 4px; color: var(--u-ink); font-size: 16px; font-weight: 600; }
            .wpmcp-upgrade .button.wpmcp-upgrade__trial-button { height: auto; min-height: 44px; padding: 0 22px; background: var(--u-teal); border: 0; border-radius: 12px; box-shadow: none; color: #fff; font-size: 14px; font-weight: 600; line-height: 44px; text-shadow: none; }
            .wpmcp-upgrade .button.wpmcp-upgrade__trial-button:hover { background: #085d6e; color: #fff; }
            .wpmcp-upgrade .button.wpmcp-upgrade__trial-button:focus-visible { outline: 3px solid var(--u-teal); outline-offset: 3px; box-shadow: none; }
            .wpmcp-upgrade__toggle { display: inline-flex; margin: 0 0 20px; padding: 3px; background: #e9eef2; border-radius: 10px; }
            .wpmcp-upgrade__toggle label { padding: 7px 18px; border-radius: 8px; color: var(--u-slate); cursor: pointer; font-size: 13.5px; font-weight: 500; }
            #wpmcp-upgrade-annual:checked ~ .wpmcp-upgrade__toggle label[for="wpmcp-upgrade-annual"],
            #wpmcp-upgrade-lifetime:checked ~ .wpmcp-upgrade__toggle label[for="wpmcp-upgrade-lifetime"] { background: #fff; box-shadow: 0 1px 2px rgba(12,22,32,.12); color: var(--u-ink); }
            #wpmcp-upgrade-annual:focus-visible ~ .wpmcp-upgrade__toggle label[for="wpmcp-upgrade-annual"],
            #wpmcp-upgrade-lifetime:focus-visible ~ .wpmcp-upgrade__toggle label[for="wpmcp-upgrade-lifetime"] { outline: 2px solid var(--u-teal); outline-offset: 2px; }
            #wpmcp-upgrade-annual:checked ~ .wpmcp-upgrade__cards .wpmcp-upgrade__cycle--lifetime,
            #wpmcp-upgrade-lifetime:checked ~ .wpmcp-upgrade__cards .wpmcp-upgrade__cycle--annual { display: none; }
            .wpmcp-upgrade__cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 16px; margin: 0; padding: 0; list-style: none; }
            .wpmcp-upgrade__card { position: relative; display: flex; flex-direction: column; margin: 0; padding: 24px; background: #fff; border: 1px solid var(--u-line); border-radius: 16px; transition: border-color .15s ease, box-shadow .15s ease; }
            .wpmcp-upgrade__card:hover { border-color: #b8c6d0; box-shadow: 0 12px 28px -18px rgba(12,22,32,.35); }
            #wpmcp-upgrade-lifetime:checked ~ .wpmcp-upgrade__cards .is-featured { border: 2px solid var(--u-teal); padding: 23px; }
            .wpmcp-upgrade__cycle { display: flex; flex: 1; flex-direction: column; }
            .wpmcp-upgrade__cycle .button { margin-top: auto; }
            .wpmcp-upgrade__badge { position: absolute; top: -11px; left: 18px; padding: 2px 10px; background: var(--u-teal); border-radius: 999px; color: #fff; font-size: 12px; font-weight: 600; line-height: 18px; }
            .wpmcp-upgrade .wpmcp-upgrade__sites { margin: 0 0 14px; color: var(--u-ink); font-size: 15px; font-weight: 600; }
            .wpmcp-upgrade__price { margin: 0; }
            .wpmcp-upgrade__amount { color: var(--u-ink); font-size: 36px; font-weight: 600; letter-spacing: -0.02em; line-height: 1.1; }
            .wpmcp-upgrade__unit { margin-left: 4px; color: var(--u-quiet); font-size: 13.5px; }
            .wpmcp-upgrade__note { min-height: 2.8em; margin: 8px 0 18px; color: var(--u-slate); font-size: 13px; line-height: 1.6; }
            .wpmcp-upgrade__card .button { width: 100%; text-align: center; }
            .wpmcp-upgrade__card:not(.is-featured) .button.button-primary { background: #fff; border: 1px solid var(--u-line); color: var(--u-ink); }
            .wpmcp-upgrade__card:not(.is-featured) .button.button-primary:hover { background: var(--u-night); border-color: var(--u-night); color: #fff; }
            .wpmcp-upgrade__features ul { margin: 0; padding: 24px 28px; background: #fff; border: 1px solid var(--u-line); border-radius: 16px; list-style: none; columns: 2 320px; column-gap: 40px; }
            .wpmcp-upgrade__features li { position: relative; break-inside: avoid; margin: 0 0 14px; padding-left: 30px; color: var(--u-ink); font-size: 14px; line-height: 1.55; }
            .wpmcp-upgrade__features li::before { position: absolute; top: 1px; left: 0; width: 20px; height: 20px; background: #e3f4f7; border-radius: 50%; color: var(--u-teal); content: "\2713"; font-size: 12px; font-weight: 700; line-height: 20px; text-align: center; }
            .wpmcp-upgrade__notes { display: flex; flex-wrap: wrap; gap: 8px 28px; margin: 28px 0 0; padding: 20px 0 0; border-top: 1px solid var(--u-line); color: var(--u-quiet); font-size: 13px; list-style: none; }
            .wpmcp-upgrade__notes li { margin: 0; }
            .wpmcp-upgrade__fallback { margin: 24px 0 0; border-radius: 12px; }
            @media (max-width: 782px) { .wpmcp-upgrade__hero { padding: 28px 24px; } .wpmcp-upgrade__headline { font-size: 24px; } .wpmcp-upgrade__arc { right: -170px; opacity: .5; } .wpmcp-upgrade__offer { padding: 20px; } }
            @media (prefers-reduced-motion: reduce) { .wpmcp-upgrade__card { transition: none; } }
        </style>
        <?php
    }
}
