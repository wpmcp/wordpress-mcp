<?php

namespace WPMCP\Tools\Analytics;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Read-only analytics and Search Console reporting, backed by whichever
 * provider is active: Google Site Kit (preferred, when its plugin constant
 * or class is detected), or a minimal explicitly-configured set of
 * credentials stored in the 'wpmcp_analytics_config' option. Mirrors how
 * I18n_Adapter sits in front of Polylang/WPML and Multisite_Adapter sits in
 * front of WordPress's own network API: a thin, static, adapter-shaped class
 * so the tool classes in this namespace stay simple argument-validation
 * wrappers.
 *
 * This is deliberately READ-ONLY: analytics/Search Console summaries and
 * reports, nothing that writes back to Google or to this site.
 *
 * Honesty note on test coverage: Google Site Kit is not installed in this
 * unit-test harness (unlike Polylang, which ships a test-detectable constant
 * here, Site Kit is not one of the plugins bundled into this environment), and
 * a real 'configured' setup would still require an outbound call to Google's
 * GA4 Data API / Search Console API to return real numbers, which this
 * harness has neither credentials nor network access for. That is a
 * production-only gap, not an oversight, matching how Multisite_Adapter
 * documents network_info()/list_sites()/site_details() and how I18n_Adapter
 * documents its WPML paths as untested against a real install.
 *
 * Concretely: fetch_ga4_report() and fetch_gsc_data() read Site Kit's REST
 * datapoints through site_kit_get(), which dispatches the datapoint request in
 * process with rest_do_request() as the signed-in WordPress user
 * (wpmcp-pro#580), so Site Kit's own permission check decides for that user
 * and no HTTP request is made. Every failure (Site Kit not set up, no
 * signed-in user, a refusal, an error status, a failed request, a body that
 * is not a report) is a WP_Error, never a zeroed report. The tests serve
 * those answers from a stand-in google-site-kit/v1 route, with success bodies
 * shaped the way Site Kit's own datapoints return them; no live Site Kit is
 * exercised here.
 *
 * To keep active_provider()'s Site Kit detection unit-testable without
 * installing the real plugin or permanently declaring a throwaway
 * class/constant (which, once defined, cannot be undefined and so could leak
 * into other tests), the check is routed through a filter seam:
 * apply_filters('wpmcp_analytics_site_kit_active', <default detection>). A
 * test can flip this with add_filter()/remove_filter() without touching any
 * global PHP symbol table state.
 */
class Analytics_Adapter
{
    /**
     * The option name holding explicitly-configured analytics credentials,
     * shaped as ['property_id' => string, 'site_url' => string, ...]. Both
     * keys are required (non-empty) for the 'configured' provider to be
     * considered active; any other keys (e.g. a Search Console site
     * verification token) are provider-specific and not required here.
     */
    public const CONFIG_OPTION = 'wpmcp_analytics_config';

    /**
     * Default/max row limits for the "top N" reporting tools (top_pages,
     * search_console_queries). Smaller than Multisite_Adapter's 500-cap:
     * these are reporting rows returned inline in a single tool response,
     * not paginated entity listings, so a much smaller cap keeps responses
     * a reasonable size for an LLM caller to consume in one go.
     */
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT     = 100;

    /**
     * Which analytics provider is active: 'site-kit', 'configured', or ''
     * when neither is. Site Kit is checked first, so it wins if a site
     * somehow has both Site Kit active and a manual config option set,
     * matching I18n_Adapter's Polylang-wins-over-WPML precedence.
     */
    public static function active_provider(): string
    {
        $site_kit_active = apply_filters(
            'wpmcp_analytics_site_kit_active',
            defined('GOOGLESITEKIT_VERSION') || class_exists('Google\\Site_Kit\\Plugin')
        );

        if ($site_kit_active) {
            return 'site-kit';
        }

        $config = get_option(self::CONFIG_OPTION);
        if (self::is_valid_config(is_array($config) ? $config : [])) {
            return 'configured';
        }

        return '';
    }

    /**
     * Whether a configured-credentials array has the minimum required,
     * non-empty keys: property_id and site_url. Pure, so it is directly
     * testable without touching the options table.
     */
    public static function is_valid_config(array $config): bool
    {
        return ! empty($config['property_id']) && ! empty($config['site_url']);
    }

    /**
     * Always-safe connection status: ['provider' => 'site-kit'|'configured'|
     * a stats plugin source id|'none', 'connected' => bool, 'detail' =>
     * string, 'sources' => active stats plugin source ids]. Never a WP_Error, so
     * a caller can always discover state before deciding whether to use the
     * rest of the tool group (compare wpmcp/is-multisite and get-seo-status).
     *
     * 'connected' is true only when a report can be read (wpmcp-pro#338).
     * For 'configured' it is false: the option holds no
     * Google token, so no report can be read through it. For 'site-kit' it
     * is false too, since WPMCP cannot confirm a read without making one;
     * 'site_kit_setup' says whether Site Kit's own setup is done, and
     * 'detail' says what to fix and that a failed read is an error, never
     * zeros.
     */
    public static function connection_status(): array
    {
        $sources = Analytics_Plugin_Sources::active();

        return self::provider_status($sources) + [ 'sources' => $sources ];
    }

    /**
     * The provider part of connection_status(). With neither Site Kit nor
     * configured credentials, the first active stats plugin is the provider
     * (issue #699): the one summary and top-pages read when no source is
     * named.
     *
     * @param string[] $sources Active stats plugin source ids.
     * @return array{provider:string,connected:bool,detail:string,site_kit_setup?:bool}
     */
    private static function provider_status(array $sources): array
    {
        $provider = self::active_provider();

        if ('' === $provider && [] !== $sources) {
            return [
                'provider'  => $sources[0],
                'connected' => true,
                'detail'    => Analytics_Plugin_Sources::label($sources[0]) . ' is active; summary and top pages read from it '
                    . 'unless a source is named. Plugin metrics follow that plugin\'s own definitions.',
            ];
        }

        if ('site-kit' === $provider) {
            $setup = self::site_kit_setup();
            return [
                'provider'       => 'site-kit',
                'connected'      => false,
                'site_kit_setup' => $setup,
                'detail'         => ($setup
                    ? 'Google Site Kit is active and set up, but WPMCP cannot confirm that it can read Site Kit reports without making one. '
                        . 'Reports are read from Site Kit\'s REST API in process as the signed-in user, which Site Kit may refuse. '
                    : 'Google Site Kit is active but not set up: finish its setup in wp-admin (Site Kit > Dashboard) and connect Search Console and Analytics. ')
                    . 'The report tools return an error when a read fails, never zeros.',
            ];
        }

        if ('configured' === $provider) {
            return [
                'provider'  => 'configured',
                'connected' => false,
                'detail'    => 'The ' . self::CONFIG_OPTION . ' option is set, but it holds no Google token, so no report can be read through it. '
                    . 'Use Google Site Kit, or name a stats plugin source.',
            ];
        }

        return [
            'provider'  => 'none',
            'connected' => false,
            'detail'    => 'No analytics provider is active. Activate and connect Google Site Kit, '
                . 'or configure analytics credentials.',
        ];
    }

    /**
     * Validate and coerce a caller-supplied start/end date pair to
     * ['start_date' => 'Y-m-d', 'end_date' => 'Y-m-d'], or a WP_Error when
     * the input cannot be made sense of. Pure aside from reading the current
     * date, so it is directly testable.
     *
     * Rules:
     *  - Both null/empty default to a trailing 28-day window ending
     *    yesterday. Yesterday (not today) is the default end date because
     *    both GA4 and Search Console data lag by roughly 1-3 days; reporting
     *    "today" as the end of a default range would mostly return zeros for
     *    the final day(s) and mislead a caller who didn't ask for a specific
     *    range.
     *  - Both dates must be strict Y-m-d format; anything else is a
     *    wpmcp_invalid_date_range error.
     *  - start must be <= end (after any clamping below); otherwise a
     *    wpmcp_invalid_date_range error.
     *  - end_date is clamped to today when it is in the future, rather than
     *    erroring: a caller asking for "up to next week" most likely means
     *    "up to now", and silently clamping is more useful than a hard
     *    failure for what is likely a benign off-by-a-few-days request.
     *
     * @return array|\WP_Error
     */
    public static function validate_date_range(?string $start, ?string $end)
    {
        $today = gmdate('Y-m-d');

        if (empty($start) && empty($end)) {
            return [
                'start_date' => gmdate('Y-m-d', strtotime('-28 days')),
                'end_date'   => gmdate('Y-m-d', strtotime('-1 day')),
            ];
        }

        if (! self::is_valid_ymd($start) || ! self::is_valid_ymd($end)) {
            return new \WP_Error(
                'wpmcp_invalid_date_range',
                'start_date and end_date must both be in Y-m-d format.'
            );
        }

        if ($end > $today) {
            $end = $today;
        }

        if ($start > $end) {
            return new \WP_Error(
                'wpmcp_invalid_date_range',
                'start_date must not be after end_date.'
            );
        }

        return [
            'start_date' => $start,
            'end_date'   => $end,
        ];
    }

    /**
     * Whether a string is a real calendar date in strict Y-m-d format (not
     * just date-parseable: e.g. rejects "2026-1-1" and "01/01/2026").
     */
    private static function is_valid_ymd(?string $value): bool
    {
        if (null === $value || '' === $value) {
            return false;
        }

        $date = \DateTime::createFromFormat('Y-m-d', $value);

        return $date instanceof \DateTime && $date->format('Y-m-d') === $value;
    }

    /**
     * Clamp a caller-supplied limit to [1, MAX_LIMIT], defaulting to
     * DEFAULT_LIMIT when null. Mirrors Multisite_Adapter::clamp_limit().
     */
    public static function clamp_limit(?int $limit): int
    {
        $limit = $limit ?? self::DEFAULT_LIMIT;
        $limit = max(1, $limit);

        return min($limit, self::MAX_LIMIT);
    }

    /**
     * Normalize a GA4 Data API runReport response into the neutral summary
     * shape: ['start_date'=>, 'end_date'=>, 'sessions'=>int, 'users'=>int,
     * 'pageviews'=>int]. Pure: takes an already-fetched raw payload, so it is
     * testable without a live GA4 call.
     *
     * Expects a single totals-style row (no dimensions requested) with
     * exactly three metricValues in the order [sessions, activeUsers,
     * screenPageViews], matching fetch_ga4_report()'s production request
     * shape. Missing/empty rows default every count to 0 rather than erroring,
     * since an empty report (e.g. a brand-new property with no traffic yet)
     * is a valid, if unexciting, result.
     *
     * Honesty note: this fixture/mapping shape approximates the GA4 Data API
     * runReport response (a "rows" array of objects, each with a
     * "metricValues" array of {"value": "<numeric string>"} objects) based on
     * the public API reference. It has not been verified against a live GA4
     * response.
     */
    public static function normalize_ga4_summary(array $raw, string $start_date, string $end_date): array
    {
        $values = $raw['rows'][0]['metricValues'] ?? [];

        return [
            'start_date' => $start_date,
            'end_date'   => $end_date,
            'sessions'   => (int) ($values[0]['value'] ?? 0),
            'users'      => (int) ($values[1]['value'] ?? 0),
            'pageviews'  => (int) ($values[2]['value'] ?? 0),
        ];
    }

    /**
     * Normalize a GA4 Data API runReport response (one dimension: page path,
     * one metric: screenPageViews) into a list of
     * ['path'=>string,'pageviews'=>int]. Pure, same honesty caveat as
     * normalize_ga4_summary(): the fixture shape approximates, but is not
     * verified against, a live GA4 response.
     */
    public static function normalize_ga4_top_pages(array $raw): array
    {
        $rows = $raw['rows'] ?? [];
        $out  = [];

        foreach ($rows as $row) {
            $out[] = [
                'path'      => (string) ($row['dimensionValues'][0]['value'] ?? ''),
                'pageviews' => (int) ($row['metricValues'][0]['value'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Normalize a Search Console searchanalytics.query response (queried
     * with no dimensions, so a single totals row) into the neutral summary
     * shape: ['start_date'=>, 'end_date'=>, 'clicks'=>int,
     * 'impressions'=>int, 'ctr'=>float, 'position'=>float]. Pure, so it is
     * testable without a live Search Console call.
     *
     * Missing/empty rows default every value to 0/0.0 rather than erroring,
     * matching normalize_ga4_summary()'s treatment of an empty report.
     *
     * Honesty note: this fixture/mapping shape approximates the Search
     * Console searchanalytics.query response (a "rows" array of objects,
     * each with numeric "clicks", "impressions", "ctr", "position" fields
     * directly, unlike GA4's nested value-wrapper) based on the public API
     * reference. It has not been verified against a live Search Console
     * response.
     */
    public static function normalize_gsc_summary(array $raw, string $start_date, string $end_date): array
    {
        $row = self::gsc_rows($raw)[0] ?? [];

        return [
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'clicks'      => (int) ($row['clicks'] ?? 0),
            'impressions' => (int) ($row['impressions'] ?? 0),
            'ctr'         => (float) ($row['ctr'] ?? 0.0),
            'position'    => (float) ($row['position'] ?? 0.0),
        ];
    }

    /**
     * Normalize a Search Console searchanalytics.query response (queried
     * with dimensions=['query']) into a list of
     * ['query'=>string,'clicks'=>int,'impressions'=>int]. Pure, same
     * honesty caveat as normalize_gsc_summary(): the fixture shape
     * approximates, but is not verified against, a live Search Console
     * response. Each row's "keys" array holds the dimension value(s)
     * requested, in this case a single query string.
     */
    public static function normalize_gsc_queries(array $raw): array
    {
        $rows = self::gsc_rows($raw);
        $out  = [];

        foreach ($rows as $row) {
            $out[] = [
                'query'       => (string) ($row['keys'][0] ?? ''),
                'clicks'      => (int) ($row['clicks'] ?? 0),
                'impressions' => (int) ($row['impressions'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * The row list of a Search Console answer: Site Kit's searchanalytics
     * datapoint returns $response->getRows(), a bare list; the raw API
     * shape is {rows: [...]}. Both are read.
     *
     * @param array<mixed> $raw
     * @return list<array<mixed>>
     */
    private static function gsc_rows(array $raw): array
    {
        $rows = array_key_exists('rows', $raw) ? $raw['rows'] : (self::is_list($raw) ? $raw : []);
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }

    /**
     * Whether a decoded JSON value is a list (an empty array counts).
     */
    private static function is_list(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    /**
     * Sessions/users/pageviews summary for a date range. Returns a WP_Error
     * when no provider is active. Otherwise delegates to fetch_ga4_report()
     * (production-only, see its docblock) and normalize_ga4_summary().
     *
     * @return array|\WP_Error
     */
    public static function analytics_summary(string $start_date, string $end_date, ?string $source = null)
    {
        $plugin = self::plugin_source($source);
        if (null !== $plugin) {
            return $plugin instanceof \WP_Error ? $plugin : Analytics_Plugin_Sources::summary($plugin, $start_date, $end_date);
        }

        $raw = self::fetch_ga4_report($start_date, $end_date, ['metrics' => 'sessions,activeUsers,screenPageViews']);
        if ($raw instanceof \WP_Error) {
            return $raw;
        }

        return self::normalize_ga4_summary($raw, $start_date, $end_date);
    }

    /**
     * Top pages by pageviews for a date range, capped at MAX_LIMIT. Returns
     * a WP_Error when no provider is active. Otherwise delegates to
     * fetch_ga4_report() (production-only) and normalize_ga4_top_pages().
     *
     * @return array|\WP_Error
     */
    public static function top_pages(string $start_date, string $end_date, int $limit, ?string $source = null)
    {
        $limit  = self::clamp_limit($limit);
        $plugin = self::plugin_source($source);
        if (null !== $plugin) {
            return $plugin instanceof \WP_Error ? $plugin : Analytics_Plugin_Sources::top_pages($plugin, $start_date, $end_date, $limit);
        }

        $raw = self::fetch_ga4_report($start_date, $end_date, ['metrics' => 'screenPageViews', 'dimensions' => 'pagePath', 'limit' => $limit]);
        if ($raw instanceof \WP_Error) {
            return $raw;
        }

        return self::normalize_ga4_top_pages($raw);
    }

    /**
     * Clicks/impressions/ctr/position summary for a date range. Returns a
     * WP_Error when no provider is active. Otherwise delegates to
     * fetch_gsc_data() (production-only, see its docblock) and
     * normalize_gsc_summary().
     *
     * @return array|\WP_Error
     */
    public static function search_console_summary(string $start_date, string $end_date)
    {
        if ('' === self::active_provider()) {
            return self::not_connected_error();
        }

        $raw = self::fetch_gsc_data($start_date, $end_date, []);
        if ($raw instanceof \WP_Error) {
            return $raw;
        }

        return self::normalize_gsc_summary($raw, $start_date, $end_date);
    }

    /**
     * Top search queries by clicks for a date range, capped at MAX_LIMIT.
     * Returns a WP_Error when no provider is active. Otherwise delegates to
     * fetch_gsc_data() (production-only) and normalize_gsc_queries().
     *
     * @return array|\WP_Error
     */
    public static function search_console_queries(string $start_date, string $end_date, int $limit)
    {
        if ('' === self::active_provider()) {
            return self::not_connected_error();
        }

        $limit = self::clamp_limit($limit);
        $raw   = self::fetch_gsc_data($start_date, $end_date, ['dimensions' => 'query', 'limit' => $limit]);
        if ($raw instanceof \WP_Error) {
            return $raw;
        }

        return self::normalize_gsc_queries($raw);
    }

    /**
     * The WP_Error returned by every data method when active_provider() is
     * ''. Centralized so the code and message stay in sync across all four
     * data methods.
     */
    private static function not_connected_error(): \WP_Error
    {
        return new \WP_Error(
            'wpmcp_analytics_not_connected',
            'Analytics is not connected. Activate and connect Google Site Kit, configure analytics credentials, '
                . 'or activate one of: ' . implode(', ', array_map([ Analytics_Plugin_Sources::class, 'label' ], array_keys(Analytics_Plugin_Sources::SOURCES))) . '.'
        );
    }

    /**
     * Which stats plugin answers a summary or top-pages call (issue #699),
     * null when the Site Kit / configured path does, or the refusal.
     *
     * With no source named, Site Kit or configured credentials keep
     * answering when present (unchanged behaviour), then the first active
     * plugin in Analytics_Plugin_Sources::SOURCES order, else the
     * not-connected error. A named plugin must be active; 'site-kit' names
     * the Google path explicitly.
     *
     * @return string|\WP_Error|null
     */
    private static function plugin_source(?string $source)
    {
        if (null === $source || '' === $source) {
            if ('' !== self::active_provider()) {
                return null;
            }
            $active = Analytics_Plugin_Sources::active();
            return $active[0] ?? self::not_connected_error();
        }

        if ('site-kit' === $source) {
            return '' === self::active_provider() ? self::not_connected_error() : null;
        }
        if (! isset(Analytics_Plugin_Sources::SOURCES[ $source ])) {
            return Analytics_Plugin_Sources::invalid_source($source);
        }

        return Analytics_Plugin_Sources::is_active($source) ? $source : Analytics_Plugin_Sources::inactive_error($source);
    }

    /**
     * Whether Site Kit's site setup is done: it stores the OAuth client
     * credentials it got from its setup service in this option
     * (Google\Site_Kit\Core\Authentication\Credentials::OPTION), encrypted.
     */
    public static function site_kit_setup(): bool
    {
        $credentials = get_option('googlesitekit_credentials');

        return false !== $credentials && '' !== $credentials && [] !== $credentials && null !== $credentials;
    }

    /**
     * Whether the user connected Site Kit to Google themselves: Site Kit
     * keeps each user's access token in this user option
     * (Google\Site_Kit\Core\Authentication\Clients\OAuth_Client_Base::OPTION_ACCESS_TOKEN,
     * stored through its User_Options: a per-site user option, or plain user
     * meta in network mode, which get_user_option() also reads), encrypted.
     * A user without one reads reports only through dashboard sharing, with
     * the module owner's token (wpmcp-pro#582).
     */
    private static function site_kit_user_connected(int $user_id): bool
    {
        $token = get_user_option('googlesitekit_access_token', $user_id);

        return false !== $token && '' !== $token && [] !== $token && null !== $token;
    }

    /**
     * A raw GA4 report from Site Kit's analytics-4 report datapoint, or the
     * reason it could not be read (see site_kit_get()). Site Kit returns the
     * RunReportResponse: a rows list, or no rows key at all for an empty
     * report (rowCount 0, the metric headers present).
     *
     * @param array<string, string|int> $options metrics, dimensions, limit
     * @return array<mixed>|\WP_Error
     */
    private static function fetch_ga4_report(string $start_date, string $end_date, array $options): array|\WP_Error
    {
        $body = self::site_kit_get('modules/analytics-4/data/report', $start_date, $end_date, $options);
        if ($body instanceof \WP_Error) {
            return $body;
        }

        $has_rows = array_key_exists('rows', $body) && self::is_list($body['rows']);
        $empty    = ! array_key_exists('rows', $body) && (array_key_exists('rowCount', $body) || array_key_exists('metricHeaders', $body));
        if (! $has_rows && ! $empty) {
            return self::unexpected_response('modules/analytics-4/data/report');
        }

        return $body;
    }

    /**
     * Raw Search Console rows from Site Kit's searchanalytics datapoint, or
     * the reason they could not be read (see site_kit_get()). Site Kit
     * returns a bare list of rows; {rows: [...]} is read too.
     *
     * @param array<string, string|int> $options dimensions, limit
     * @return array<mixed>|\WP_Error
     */
    private static function fetch_gsc_data(string $start_date, string $end_date, array $options): array|\WP_Error
    {
        $body = self::site_kit_get('modules/search-console/data/searchanalytics', $start_date, $end_date, $options);
        if ($body instanceof \WP_Error) {
            return $body;
        }

        $list = self::is_list($body);
        $rows = array_key_exists('rows', $body) && self::is_list($body['rows']);
        if (! $list && ! $rows) {
            return self::unexpected_response('modules/search-console/data/searchanalytics');
        }

        return $body;
    }

    /**
     * GET one Site Kit REST datapoint and return its decoded body, or a
     * WP_Error naming why not. Never an empty array
     * standing in for a failure, so no caller can turn a failure into a
     * zeroed report.
     *
     * The read is dispatched in process with rest_do_request() as the
     * signed-in user (wpmcp-pro#580), so Site Kit's permission check runs
     * for that user; a refusal (401 or 403) is wpmcp_sitekit_unauthorized.
     * The body is JSON round-tripped, so it has the shape an HTTP client of
     * the same route would decode (Site Kit returns Google model objects).
     *
     * @param array<string, string|int> $options metrics, dimensions, limit
     * @return array<mixed>|\WP_Error
     */
    private static function site_kit_get(string $route, string $start_date, string $end_date, array $options): array|\WP_Error
    {
        if ('configured' === self::active_provider()) {
            return new \WP_Error(
                'wpmcp_analytics_configured_unsupported',
                'The ' . self::CONFIG_OPTION . ' option is set, but it holds no Google token, so no report can be read through it. '
                    . 'Use Google Site Kit, or name a stats plugin source (source: ' . implode(', ', array_keys(Analytics_Plugin_Sources::SOURCES)) . ').',
                [ 'status' => 501 ]
            );
        }
        if ('site-kit' !== self::active_provider()) {
            return self::not_connected_error();
        }
        if (! self::site_kit_setup()) {
            return new \WP_Error(
                'wpmcp_sitekit_not_connected',
                'Google Site Kit is active but not set up, so it has no Google data to report. Finish its setup in wp-admin (Site Kit > Dashboard) and connect Search Console and Analytics.',
                [ 'status' => 424 ]
            );
        }
        if (0 === get_current_user_id()) {
            return new \WP_Error(
                'wpmcp_sitekit_no_user',
                'Site Kit reports are read as the signed-in WordPress user, and this request has none. Call the tool through an authenticated MCP connection.',
                [ 'status' => 401 ]
            );
        }
        if (! self::site_kit_user_connected(get_current_user_id()) && ! (bool) apply_filters('wpmcp_enable_sitekit_shared_reads', false)) {
            return new \WP_Error(
                'wpmcp_sitekit_shared_refused',
                'This WordPress user has not connected Site Kit to Google, so the report would be read with another user\'s Google access through Site Kit\'s dashboard sharing, and WPMCP refuses that by default. '
                    . 'Sign in to Site Kit with Google as this user, or allow shared-dashboard reads: switch on "Google Site Kit: reports through dashboard sharing" on the Opt-in operations screen, or return true from the wpmcp_enable_sitekit_shared_reads filter. No numbers were returned.',
                [ 'status' => 403 ]
            );
        }

        $args = [
            'startDate' => $start_date,
            'endDate'   => $end_date,
        ];
        foreach (['metrics', 'dimensions', 'limit'] as $key) {
            $value = (string) ($options[ $key ] ?? '');
            if ('' !== $value) {
                $args[ $key ] = $value;
            }
        }

        $request = new \WP_REST_Request('GET', '/google-site-kit/v1/' . $route);
        $request->set_query_params($args);
        try {
            $response = \WPMCP\Governance\Call_Source::guard(static fn () => rest_do_request($request));
        } catch (\Throwable $e) {
            return new \WP_Error(
                'wpmcp_sitekit_request_failed',
                'The request to Google Site Kit failed: ' . $e->getMessage(),
                [ 'status' => 502, 'route' => $route ]
            );
        }

        $status = $response->get_status();
        $body   = json_decode((string) wp_json_encode($response->get_data()), true);

        if ($status >= 400) {
            $site_kit_code    = is_array($body) && isset($body['code']) && is_string($body['code']) ? $body['code'] : '';
            $site_kit_message = is_array($body) && isset($body['message']) && is_string($body['message']) ? $body['message'] : '';
            $data             = [ 'status' => $status, 'http_status' => $status, 'site_kit_code' => $site_kit_code, 'route' => $route ];
            if (401 === $status || 403 === $status) {
                return new \WP_Error(
                    'wpmcp_sitekit_unauthorized',
                    sprintf(
                        'Google Site Kit refused the report request for the signed-in user (HTTP %d%s). Site Kit shows its reports only to users it gives dashboard access to: sign in to Site Kit with Google as this user, or have an administrator share the dashboard with this user\'s role. No numbers were returned.',
                        $status,
                        '' === $site_kit_code ? '' : ', ' . $site_kit_code
                    ),
                    $data
                );
            }
            return new \WP_Error(
                'wpmcp_sitekit_error',
                sprintf('Google Site Kit answered HTTP %d%s%s', $status, '' === $site_kit_code ? '' : ' (' . $site_kit_code . ')', '' === $site_kit_message ? '.' : ': ' . $site_kit_message),
                $data
            );
        }

        if (! is_array($body)) {
            return self::unexpected_response($route);
        }

        return $body;
    }

    private static function unexpected_response(string $route): \WP_Error
    {
        return new \WP_Error(
            'wpmcp_sitekit_unexpected_response',
            'Google Site Kit answered with something that is not a report, so no numbers were returned.',
            [ 'status' => 502, 'route' => $route ]
        );
    }
}
