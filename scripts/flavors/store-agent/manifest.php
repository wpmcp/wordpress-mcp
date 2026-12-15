<?php
/**
 * The store-agent edition of the WooCommerce build (its name and slug are in
 * edition.sh).
 *
 * scripts/build-woo-release.sh --edition=store-agent runs the shared strip
 * (scripts/flavors/wporg/strip.php) with this manifest. It is the
 * WooCommerce edition's manifest (scripts/flavors/woocommerce/manifest.php,
 * read here, never copied) plus the removals below, so the runtime flavor,
 * the Pro strip and the issue #1140 narrowing are identical and only the
 * extra removals differ.
 *
 * What this edition removes on top: every ability that would let a remote
 * AI client administer the site, with its handler code. Plugins and themes
 * (install, activate, update, delete, switch, directory search), creating or
 * updating users, the MCP identities and governance toggles, the gateway
 * credential, site settings writes, wp_options reads and writes, maintenance
 * mode, cron, site backups, debug and site health diagnostics, server and
 * performance audits, security scans and incident response, database schema
 * reads, and block theme template writes (they carry global styles CSS).
 * What stays: posts, pages, media, menus, widgets, taxonomies, comments,
 * redirects and SEO files, WooCommerce products, variations, stock, prices,
 * coupons, tax rates and orders, read-only site context, and the snapshot and
 * undo core. scripts/flavors/store-agent/narrowed.php is the independent list
 * the build checks the stage and the zip against.
 *
 * The full plugin, the directory cut, the GitHub WooCommerce download and Pro
 * are not affected and keep every one of these.
 */

declare(strict_types=1);

$woocommerce = require __DIR__ . '/../woocommerce/manifest.php';

$store_agent = [
    'removed_methods' => [
        // Whole ability groups with nothing this edition keeps.
        'register_cron_abilities',
        'register_backup_abilities',
        'register_gateway_abilities',
        'register_maintenance_abilities',
        // Groups Plugin::FLAVOR_GROUPS['woocommerce'] never registers. The
        // WooCommerce edition already prunes their handlers; this edition
        // drops the dormant registration code too, so nothing in the zip
        // describes a tool it cannot run.
        'register_elementor_abilities',
        'register_acf_abilities',
        'register_i18n_abilities',
        'register_rest_abilities',
        'register_sync_abilities',
        'register_multisite_abilities',
        'register_analytics_abilities',
        'register_dispatch_abilities',
        'register_bridge_abilities',
        'register_integration_abilities',
        'register_theme_builder_abilities',
        'register_search_abilities',
    ],

    'removed_abilities' => [
        // Plugins and themes (remote administration).
        'wpmcp/list-plugins',
        'wpmcp/activate-plugin',
        'wpmcp/deactivate-plugin',
        'wpmcp/install-plugin',
        'wpmcp/update-plugin',
        'wpmcp/delete-plugin',
        'wpmcp/list-themes',
        'wpmcp/switch-theme',
        'wpmcp/install-theme',
        'wpmcp/update-theme',
        'wpmcp/delete-theme',
        'wpmcp/manage-updates',
        'wpmcp/search-plugins',
        'wpmcp/get-plugin-info',
        'wpmcp/search-themes',
        // Users: reads stay, writes go.
        'wpmcp/create-user',
        'wpmcp/update-user',
        // The plugin's own access controls stay readable, never writable
        // by the agent they govern.
        'wpmcp/update-governance-settings',
        'wpmcp/create-identity',
        'wpmcp/delete-identity',
        // Site settings writes and raw options. get-settings (a read of
        // an allowlist) stays.
        'wpmcp/update-settings',
        'wpmcp/get-option',
        'wpmcp/update-option',
        // Diagnostics and audits. The transient tools (cache data) stay.
        'wpmcp/get-debug-config',
        'wpmcp/get-debug-log',
        'wpmcp/get-site-health',
        'wpmcp/analyze-performance',
        'wpmcp/scan-security',
        'wpmcp/incident-response',
        // Database schema reads.
        'wpmcp/list-tables',
        'wpmcp/describe-table',
        // Block theme template and global styles writes (custom CSS).
        'wpmcp/site-templates-write',
        // Storing third-party API keys is a settings write; the stock
        // providers that need a key are not offered in this edition.
        'wpmcp/set-stock-key',
    ],

    'added_files' => [
        'src/MCP/Not_In_Build.php'          => 'overlay/Not_In_Build.php',
        'src/Tools/Export/Export_Path.php'  => 'overlay/Export_Path.php',
    ],

    // The backup and restore jobs section of the request log screen.
    'removed_file_methods' => [
        'src/Admin/Audit_Log_Page.php' => [ 'render_jobs' ],
        'src/Tools/Media/Stock/Search_Stock_Images.php' => [ 'require_key', 'search_pexels', 'search_unsplash' ],
        // The package install undo (it deletes or replaces plugin and theme
        // folders); its one call site is edited to a warning above.
        'src/Safety/Rollback_Service.php' => [ 'apply_package_install_snapshot', 'package_is_active', 'clean_package_caches', 'apply_user_snapshot', 'kept_credential_keys' ],
    ],

    'replaced_files' => [
        // No file tools ship, so the file write snapshot keeps its type and
        // refuses to restore instead of writing files (overlay).
        'src/Safety/File_Write_Snapshot.php' => 'overlay/File_Write_Snapshot.php',
        'src/Safety/Core_Files_Snapshot.php' => 'overlay/Core_Files_Snapshot.php',
        'src/Safety/User_Creation_Snapshot.php' => 'overlay/User_Creation_Snapshot.php',
    ],

    'edits' => [
        'src/Plugin.php' => [
            // The $groups entries of the methods removed above.
            ["            'elementor'      => fn () => \$this->register_elementor_abilities(\$registrar),\n", '', 1],
            ["            'acf'            => fn () => \$this->register_acf_abilities(\$registrar),\n", '', 1],
            ["            'i18n'           => fn () => \$this->register_i18n_abilities(\$registrar),\n", '', 1],
            ["            'cron'           => fn () => \$this->register_cron_abilities(\$registrar),\n", '', 1],
            ["            'maintenance'    => fn () => \$this->register_maintenance_abilities(\$registrar),\n", '', 1],
            ["            'rest'           => fn () => \$this->register_rest_abilities(\$registrar),\n", '', 1],
            ["            'backup'         => fn () => \$this->register_backup_abilities(\$registrar),\n", '', 1],
            ["            'sync'           => fn () => \$this->register_sync_abilities(\$registrar),\n", '', 1],
            ["            'multisite'      => fn () => \$this->register_multisite_abilities(\$registrar),\n", '', 1],
            ["            'analytics'      => fn () => \$this->register_analytics_abilities(\$registrar),\n", '', 1],
            ["            'dispatch'       => fn () => \$this->register_dispatch_abilities(\$registrar),\n", '', 1],
            ["            'bridge'         => fn () => \$this->register_bridge_abilities(\$registrar),\n", '', 1],
            ["            'integration'    => fn () => \$this->register_integration_abilities(\$registrar),\n", '', 1],
            ["            'theme_builder'  => fn () => \$this->register_theme_builder_abilities(\$registrar),\n", '', 1],
            ["            'gateway'        => fn () => \$this->register_gateway_abilities(\$registrar),\n", '', 1],
            ["            'search'         => fn () => \$this->register_search_abilities(\$registrar),\n", '', 1],
            // Edition slots of groups this flavor never registers.
            ["            'builder'        => fn () => \$this->edition()->run('abilities.builder', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'cli'            => fn () => \$this->edition()->run('abilities.cli', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'php_exec'       => fn () => \$this->edition()->run('abilities.php_exec', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'custom_code'    => fn () => \$this->edition()->run('abilities.custom_code', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'widget_builder' => fn () => \$this->edition()->run('abilities.widget_builder', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'block_builder'  => fn () => \$this->edition()->run('abilities.block_builder', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'cloud'          => fn () => \$this->edition()->run('abilities.cloud', \$this->edition_context(\$registrar)),\n", '', 1],
            ["            'memory'         => fn () => \$this->edition()->run('abilities.memory', \$this->edition_context(\$registrar)),\n", '', 1],
            // upload-media's single-use upload links: a REST route whose only
            // credential is a token in its URL. Uploads take data or a URL.
            [
                "            // upload-media grant:true (issue #471): the single-use upload\n"
                    . "            // link route. The token is its only credential, checked inside.\n"
                    . "            add_action('rest_api_init', [Upload_Grant::class, 'register_routes']);\n",
                '',
                1,
            ],
            [
                "            'Upload a file to the Media Library from base64 data, an https url, or grant:true (returns a one-use upload URL and curl, for large files). Type sniffed from the bytes, not mime_type; executables and SVG refused; capped at the upload limit. Undo: rollback-operation',",
                "            'Upload a file to the Media Library from base64 data or an https url. Type sniffed from the bytes, not mime_type; executables and SVG refused; capped at the upload limit. Undo: rollback-operation',",
                1,
            ],
            ["                    'grant'      => [ 'type' => 'boolean' ],\n", '', 1],
            // Scheduled and recurring backups.
            [
                "            // The WP-Cron executor for trigger-backup's scheduled events: runs\n"
                    . "            // the queued job (producing a backup artifact) and flips its\n"
                    . "            // status to completed/failed, in steps under a PHP time limit\n"
                    . "            // (issue #783). See Run_Backup_Job's docblock.\n"
                    . "            add_action(Run_Backup_Job::HOOK, [new Run_Backup_Job(), 'handle_scheduled']);\n"
                    . "            // Recurring backups (issue #455): each run queues the job above.\n"
                    . "            add_action(Backup_Schedule::HOOK, [Backup_Schedule::class, 'run']);\n",
                '',
                1,
            ],
            // Maintenance mode cannot be switched on in this plugin.
            [
                "            // Front-end maintenance-mode enforcement. template_redirect runs after\n"
                    . "            // WordPress has resolved the query but before a template is loaded, and\n"
                    . "            // does not fire for wp-admin or REST requests, so authenticated capable\n"
                    . "            // users, wp-admin, and the REST/MCP endpoints are never affected by it.\n"
                    . "            add_action('template_redirect', [new Maintenance_Guard(), 'enforce']);\n",
                '',
                1,
            ],
            [
                "            // Backup folder served over the web (issue #846): a Dashboard\n"
                    . "            // warning from the stored self-check, no request on page load.\n"
                    . "            Backup_Dir_Notice::register();\n",
                '',
                1,
            ],
            [
                "        // File tool backups written before #609 kept their .php names under\n"
                    . "        // uploads; rename them once to names no server executes (issue #622).\n"
                    . "        add_action('init', [\\WPMCP\\Tools\\Filesystem\\Legacy_Backup_Migration::class, 'maybe_run'], 20);\n",
                '',
                1,
            ],
            [
                "            // The hardening settings set-hardening switches on (issue #847):\n"
                    . "            // WPMCP's own hooks, each a no-op until its setting is on.\n"
                    . "            // src/Tools/Security ships on every flavor.\n"
                    . "            \\WPMCP\\Tools\\Security\\Hardening_Settings::register();\n",
                '',
                1,
            ],
            ["the wpmcp_enable_option_write filter (see Update_Option), so", 'the wpmcp_enable_option_write filter, so', 1],
            [
                "            'Search openly-licensed stock images: openverse (keyless, Creative Commons), pexels and unsplash (own key via set-stock-key). Results carry license, license_url, attribution and source_url for import-stock-image',",
                "            'Search openly-licensed Creative Commons images on Openverse. Off until a site administrator switches on stock images under WPMCP > Opt-in operations. Results carry license, license_url, attribution and source_url for import-stock-image',",
                1,
            ],
            ["                    'provider' => [ 'type' => 'string', 'enum' => [ 'openverse', 'pexels', 'unsplash' ], 'default' => 'openverse' ],\n", "                    'provider' => [ 'type' => 'string', 'enum' => [ 'openverse' ], 'default' => 'openverse' ],\n", 1],
        ],
        'src/flavor-guard.php' => [
            // The premium zip's clean-up of free copies it replaces; this
            // plugin never carries the premium marker, so it never ran here.
            // build-woo-release.sh checks the guard is the source copy minus
            // exactly this block.
            ['if (! function_exists(\'wpmcp_pro_deactivate_free_copies\')) {
    /**
     * When $main_file is the premium zip, deactivate every other active
     * \'full\' build that is not: the free zip the premium one replaces. The
     * free copy already stands down for it (wpmcp_build_rank()), so this
     * only takes the stale entry off the active list. Silent, so no
     * deactivation hook of the free copy runs, and network-wide entries
     * are removed from the network list.
     *
     * Every WPMCP main file is named wpmcp*.php, so the header is read only
     * for active plugins whose basename starts with \'wpmcp\': on a site with
     * no other copy this costs one marker check and no file read.
     *
     * @param string $main_file The calling main file (__FILE__).
     * @return list<string> The basenames deactivated.
     */
    function wpmcp_pro_deactivate_free_copies(string $main_file): array
    {
        if (! wpmcp_is_pro_build($main_file)) {
            return [];
        }

        $self = plugin_basename($main_file);
        $free = [];

        foreach (wpmcp_active_plugin_basenames() as $plugin) {
            if ($plugin === $self || 0 !== strpos(basename($plugin), \'wpmcp\')) {
                continue;
            }

            $path = WP_PLUGIN_DIR . \'/\' . $plugin;

            if (\'full\' === wpmcp_flavor_of($path) && ! wpmcp_is_pro_build($path)) {
                $free[] = $plugin;
            }
        }

        if ([] === $free) {
            return [];
        }

        if (! function_exists(\'deactivate_plugins\')) {
            require_once ABSPATH . \'wp-admin/includes/plugin.php\';
        }

        // A null $network_wide removes each entry from whichever list holds it.
        deactivate_plugins($free, true);

        return $free;
    }
}

', '', 1],
        ],
        // The canonical MCP Adapter (0.7 and later) answers an unknown tool
        // itself, outside rest_post_dispatch, so the refusal that names a
        // tool this plugin leaves out is given where WPMCP answers 2025
        // tools/call requests, before the adapter sees them.
        'src/MCP/Http_Tool_Call.php' => [
            [
                "    public function answer(\\WP_REST_Request \$request, array \$message): ?\\WP_REST_Response\n    {\n",
                "    public function answer(\\WP_REST_Request \$request, array \$message): ?\\WP_REST_Response\n    {\n"
                    . "        \$id           = \$message['id'] ?? null;\n"
                    . "        \$not_in_build = Not_In_Build::for_message(\$message);\n"
                    . "        if (null !== \$not_in_build && (is_int(\$id) || is_string(\$id)) && \$this->session->accepts(\$request)) {\n"
                    . "            return new \\WP_REST_Response([ 'jsonrpc' => '2.0', 'id' => \$id, 'result' => Hidden_Tool_Refusal::result(\$not_in_build) ], 200);\n"
                    . "        }\n",
                1,
            ],
        ],
        'src/MCP/Registrar.php' => [
            ["'An administrator can switch it back on under WPMCP > Abilities in wp-admin, or with wpmcp/update-governance-settings.'", "'An administrator can switch it back on under WPMCP > Abilities in wp-admin.'", 1],
        ],
        'src/MCP/Tool_Availability.php' => [
            ["'An administrator can switch them back on under WPMCP > Abilities in wp-admin, or with wpmcp/update-governance-settings.'", "'An administrator can switch them back on under WPMCP > Abilities in wp-admin.'", 1],
        ],
        'src/Cron_Registry.php' => [
            [
                "            foreach (\$discard as \$progress) {\n"
                    . "                \\WPMCP\\Tools\\Backup\\Site_Archive_Builder::discard_partial(\$progress);\n"
                    . "            }\n",
                '',
                1,
            ],
        ],
        'src/Governance/Opt_In_Gates.php' => [
            [
                "            // Installing a plugin or theme from an uploaded ZIP (issue #282) puts\n"
                    . "            // code from outside the directory on the site.\n"
                    . "            'wpmcp/install-package-from-zip' => ['filter' => 'wpmcp_enable_zip_install', 'is_open' => [Package_Guard::class, 'zip_install_enabled']],\n"
                    . "            // Deleting or updating a plugin or theme (issue #631) replaces or\n"
                    . "            // removes code on disk, and each tool is default-off behind its\n"
                    . "            // own filter, so each is a gate the grid must not appear to open.\n"
                    . "            'wpmcp/delete-plugin' => ['filter' => 'wpmcp_enable_delete_plugin', 'is_open' => [Delete_Plugin::class, 'is_enabled']],\n"
                    . "            'wpmcp/update-plugin' => ['filter' => 'wpmcp_enable_update_plugin', 'is_open' => [Update_Plugin::class, 'is_enabled']],\n"
                    . "            'wpmcp/delete-theme'  => ['filter' => 'wpmcp_enable_delete_theme', 'is_open' => [Delete_Theme::class, 'is_enabled']],\n"
                    . "            'wpmcp/update-theme'  => ['filter' => 'wpmcp_enable_update_theme', 'is_open' => [Update_Theme::class, 'is_enabled']],\n",
                '',
                1,
            ],
        ],
        'src/MCP/Output_Schemas.php' => [
            [
                "            'wpmcp/trigger-backup'    => \$triggered,\n"
                    . "            'wpmcp/cancel-backup-job' => \$handle,\n"
                    . "            'wpmcp/get-backup-status' => \$backup_job,\n"
                    . "            'wpmcp/list-backup-jobs'  => \$backup_jobs,\n",
                '',
                1,
            ],
            [
                "            'wpmcp/list-plugins'       => self::record([ 'plugins' => \$list(self::record([ 'file' => \$s, 'name' => \$s, 'version' => \$s, 'active' => \$b, 'update_available' => \$b ], [ 'file', 'name', 'active' ])) ], [ 'plugins' ]),\n",
                '',
                1,
            ],
            [
                "            'wpmcp/scan-security'      => self::record([ 'summary' => self::record([ 'score' => \$i, 'grade' => \$s, 'counts' => \$o ], [ 'score', 'grade' ]), 'sections' => \$o, 'scan_meta' => \$o ], [ 'summary', 'sections', 'scan_meta' ]),\n",
                '',
                1,
            ],
            [
                "            'wpmcp/analyze-performance'   => self::record([ 'target' => \$o, 'summary' => self::record([ 'score' => \$i, 'grade' => \$s, 'counts' => \$o ], [ 'score', 'grade' ]), 'sections' => \$o ], [ 'target', 'summary', 'sections' ]),\n",
                '',
                1,
            ],
        ],
        'src/MCP/Tasks.php' => [
            [
                "        'backup' => [\n"
                    . "            'start'   => 'wpmcp/trigger-backup',\n"
                    . "            'get'     => 'wpmcp/get-backup-status',\n"
                    . "            'cancel'  => 'wpmcp/cancel-backup-job',\n"
                    . "            // A running backup stops at its next heartbeat (issue #771).\n"
                    . "            'cancels' => [ 'queued', 'running' ],\n"
                    . "            'label'   => 'Backup job',\n"
                    . "        ],\n",
                '',
                1,
            ],
        ],
        'src/Tools/Export/Content_Mirror.php' => [
            ["use WPMCP\\Tools\\Filesystem\\Filesystem_Guard;\n", '', 1],
            ['Filesystem_Guard::resolve_path(', 'Export_Path::resolve_path(', 3],
        ],
        'src/Tools/Export/Import_Content.php' => [
            ["use WPMCP\\Tools\\Filesystem\\Filesystem_Guard;\n", '', 1],
            ['Filesystem_Guard::resolve_path(', 'Export_Path::resolve_path(', 1],
            ['is refused outright; Filesystem_Guard would treat it as a relative', 'is refused outright; Export_Path would treat it as a relative', 1],
        ],
        'src/Tools/Context/Get_Rendered_Html.php' => [
            // Curl_Dns_Pin never ships in the WooCommerce editions, so the
            // pin was always null here; the Page_Audit helper goes with the
            // performance tools.
            ["use WPMCP\\Tools\\Performance\\Page_Audit;\n", '', 1],
            ['$pin  = Page_Audit::dns_pin($host, $port, $ip);', '$pin  = null;', 1],
        ],
        'src/Admin/Audit_Log_Page.php' => [
            ["        \$this->render_jobs();\n", '', 1],
        ],
        // Stock images: Openverse only (the key-based providers need a
        // stored API key, a settings write this edition leaves out), and
        // off until a site administrator switches it on under WPMCP >
        // Opt-in operations, because a search sends its terms to
        // api.openverse.org and an import downloads from the result's host.
        'src/Tools/Media/Upload_Media.php' => [
            ["            'grant' => ! empty(\$args['grant']),\n", '', 1],
            ["'Pass exactly one of \"data\" (base64), \"url\" or \"grant\": true.'", "'Pass exactly one of \"data\" (base64) or \"url\".'", 1],
            ["        if (['grant'] === \$sources) {\n            return Upload_Grant::issue(\$filename, \$args);\n        }\n\n", '', 1],
            [
                " *  - grant (issue #471): a single-use, short-lived upload URL bound to the\n *    calling user (Upload_Grant), so large files never pass through the\n *    model. The bytes arrive at a REST route and come back through store().\n",
                '',
                1,
            ],
            ['Public so Upload_Grant re-checks names the same way.', 'Public for the tool\'s own callers.', 1],
        ],
        'src/Tools/Media/Stock/Search_Stock_Images.php' => [
            [
                "    public function handle(array \$args): array\n    {\n        \$query = trim((string) (\$args['query'] ?? ''));\n",
                "    /** The opt-in filter; WPMCP > Opt-in operations hooks it. */\n"
                    . "    public const OPT_IN_FILTER = 'wpmcp_enable_stock_image_search';\n\n"
                    . "    /** Throws the opt_in_required refusal unless an administrator switched stock images on. */\n"
                    . "    public static function assert_enabled(): void\n"
                    . "    {\n"
                    . "        if (true !== apply_filters('wpmcp_enable_stock_image_search', false)) {\n"
                    . "            throw new \\WPMCP\\MCP\\Opt_In_Required(\n"
                    . "                'Stock image search and import are switched off.',\n"
                    . "                'wpmcp_enable_stock_image_search',\n"
                    . "                '',\n"
                    . "                'A search sends its terms to Openverse (api.openverse.org) and an import downloads the image from its host, so an administrator has to agree to that first.'\n"
                    . "            );\n"
                    . "        }\n"
                    . "    }\n\n"
                    . "    public function handle(array \$args): array\n    {\n        self::assert_enabled();\n        \$query = trim((string) (\$args['query'] ?? ''));\n",
                1,
            ],
            [
                "            case 'pexels':\n"
                    . "                [\$total, \$results] = \$this->search_pexels(\$query, \$page, \$per_page);\n"
                    . "                break;\n"
                    . "            case 'unsplash':\n"
                    . "                [\$total, \$results] = \$this->search_unsplash(\$query, \$page, \$per_page);\n"
                    . "                break;\n",
                '',
                1,
            ],
            ["'Unknown stock provider \"%s\". Supported: openverse, pexels, unsplash.'", "'Unknown stock provider \"%s\". Supported: openverse.'", 1],
            [
                " * source_url). Openverse is keyless; Pexels and Unsplash use BYO keys from\n * the encrypted Stock_Key_Store. Read-only:",
                " * source_url). Openverse is keyless and the only provider in this plugin. Read-only:",
                1,
            ],
        ],
        'src/Tools/Media/Stock/Import_Stock_Image.php' => [
            [
                "    public function handle(array \$args): array\n    {\n        \$url = trim((string) (\$args['image_url'] ?? ''));\n",
                "    public function handle(array \$args): array\n    {\n        Search_Stock_Images::assert_enabled();\n        \$url = trim((string) (\$args['image_url'] ?? ''));\n",
                1,
            ],
        ],
        'src/Governance/Opt_In_Settings.php' => [
            [
                "            'wpmcp_enable_user_credential_restore' => [ 'owner' => 'src/Safety/Rollback_Service.php', 'destructive' => false ], // central-list-ok: a safety-core undo behaviour, not an integration's opt-in\n",
                "            'wpmcp_enable_stock_image_search'      => [ 'owner' => 'src/Tools/Media/Stock/Search_Stock_Images.php', 'destructive' => false ],\n",
                1,
            ],
            [
                "            'wpmcp_enable_user_credential_restore' => __('Undo of a user change: also restore their login sessions and application passwords, bringing back ones revoked after the change', 'wpmcp'), // central-list-ok: a safety-core undo behaviour, not an integration's opt-in\n",
                "            'wpmcp_enable_stock_image_search'      => __('Stock images: search Openverse (sends your search terms to api.openverse.org) and import a chosen image', 'wpmcp'),\n",
                1,
            ],
        ],
        'src/Skills/library/wpmcp-governance/SKILL.md' => [
            [
                "will do with it. `wpmcp/create-identity` and `wpmcp/delete-identity` exist, but\n"
                    . "minting yourself a broader identity to get around a denial is exactly the\n"
                    . "behaviour the audit log is there to catch.",
                "will do with it. Identities are created and changed by a site administrator\n"
                    . "in wp-admin, never through this plugin's tools.",
                1,
            ],
        ],
        // Restores of snapshot types only the removed administrative tools
        // take (plugins and themes, files, core files, users, code, raw
        // rows, templates), and of options other than the ones this edition's
        // own tools write, are refused: 'do_not_allow' is the capability
        // WordPress grants to nobody. Such rows exist only when another WPMCP
        // build wrote them into the shared table.
        'src/Safety/Rollback_Service.php' => [
            [
                "    /** The filters wp_update_user() runs over the profile fields a snapshot holds. */\n    private const USER_SAVE_FILTERS = [\n        'pre_user_display_name',\n        'pre_user_email',\n        'pre_user_url',\n        'pre_user_nickname',\n        'pre_user_first_name',\n        'pre_user_last_name',\n        'pre_user_description',\n    ];\n\n",
                '',
                1,
            ],
            [
                "        if ('user' === \$snapshot['object_type']) {\n            self::apply_user_snapshot(\$snapshot);\n            return;\n        }\n",
                "        if ('user' === \$snapshot['object_type']) {\n            self::warn('A user profile was not restored: this plugin does not create or change users.');\n            return;\n        }\n",
                1,
            ],
            [
                "        if ('package_install' === \$snapshot['object_type']) {\n            self::apply_package_install_snapshot(\$snapshot);\n            return;\n        }\n",
                "        if ('package_install' === \$snapshot['object_type']) {\n            self::warn('A plugin or theme install was not rolled back: this plugin does not install, change or remove plugins or themes.');\n            return;\n        }\n",
                1,
            ],
            [
                "    private static function restore_capabilities(array \$snapshot): array\n    {\n        \$type = \$snapshot['object_type'] ?? '';\n",
                "    private static function restore_capabilities(array \$snapshot): array\n    {\n        \$type = \$snapshot['object_type'] ?? '';\n"
                    . "        if (in_array(\$type, [ 'file_write', 'package_install', 'core_files', 'user', 'user_create', 'php_snippet', 'code_snippet', 'db_rows', 'theme_scaffold', 'site_template' ], true)) {\n"
                    . "            return [ [ 'do_not_allow' ] ];\n"
                    . "        }\n"
                    . "        if ('option' === \$type || 'option_set' === \$type) {\n"
                    . "            \$names = 'option_set' === \$type ? Snapshot::split_option_set_id(self::str_of(\$snapshot['object_id'] ?? '')) : [ self::str_of(\$snapshot['object_id'] ?? '') ];\n"
                    . "            foreach (\$names as \$name) {\n"
                    . "                if (! ('sidebars_widgets' === \$name || 'wpmcp_crawler_files' === \$name || 0 === strpos(\$name, 'widget_') || 0 === strpos(\$name, 'theme_mods_'))) {\n"
                    . "                    return [ [ 'do_not_allow' ] ];\n"
                    . "                }\n"
                    . "            }\n"
                    . "        }\n",
                1,
            ],
        ],
    ],

    'removed_paths' => [
        'src/Tools/Packages',
        'src/Tools/Gateway',
        'src/Tools/Cron',
        'src/Tools/Maintenance',
        'src/Tools/Diagnostics/Access_Log_Search.php',
        'src/Tools/Diagnostics/Debug_Log_Path.php',
        'src/Tools/Diagnostics/Get_Debug_Config.php',
        'src/Tools/Diagnostics/Get_Debug_Log.php',
        'src/Tools/Diagnostics/Get_Site_Health.php',
        'src/Tools/Diagnostics/Mail_Check.php',
        'src/Tools/Settings/Update_Settings.php',
        'src/Tools/Settings/Site_Locale.php',
        'src/Tools/Meta/Get_Option.php',
        'src/Tools/Meta/Update_Option.php',
        'src/Tools/Users/Create_User.php',
        'src/Tools/Users/Update_User.php',
        'src/Tools/Identity/Create_Identity.php',
        'src/Tools/Identity/Delete_Identity.php',
        'src/Tools/Governance/Update_Governance_Settings.php',
        'src/Tools/Performance',
        'src/Tools/Security',
        // Database_Guard stays: redirects, the request log and the rate
        // limiter validate table names through it.
        'src/Tools/Database/List_Tables.php',
        'src/Tools/Database/Describe_Table.php',
        'src/Tools/Filesystem',
        'src/Tools/Backup',
        'src/Tools/SiteEditor/Site_Templates_Write.php',
        'src/Tools/Media/Stock/Set_Stock_Key.php',
        'src/Tools/Media/Stock/Stock_Key_Store.php',
        'src/Maintenance',
        'src/Admin/Backup_Dir_Notice.php',
        'src/Skills/library/wpmcp-performance-caching',
        // Loads pro/ for the full plugin's main file only; nothing here calls it.
        'src/Edition/Pro_Loader.php',
        'src/Tools/Media/Upload_Grant.php',
        // Its two callers (the cloud credential vault and the stock key
        // store) do not ship in this edition.
        'src/Crypto',
    ],

    // Delete the `$handler = new X();` lines in Plugin.php whose variable
    // nothing in the same method uses any more once the registrations above
    // are gone, so the handler classes stop being referenced.
    'prune_orphan_handlers' => true,
];

$manifest = $woocommerce;
$manifest['label'] = 'Store Agent edition';
$manifest['removed_methods'] = array_merge($woocommerce['removed_methods'], $store_agent['removed_methods']);
// restore-site-backup registers inside register_backup_abilities(), which
// this edition deletes whole, so its by-name removal would find nothing.
$manifest['removed_abilities'] = array_merge(
    array_values(array_diff($woocommerce['removed_abilities'], ['wpmcp/restore-site-backup'])),
    $store_agent['removed_abilities']
);
// The refusal overlay lists this edition's removals, so it replaces the
// WooCommerce edition's copy rather than adding to it.
$manifest['added_files'] = $store_agent['added_files'];
foreach ($store_agent['edits'] as $file => $file_edits) {
    foreach ($file_edits as $edit) {
        $manifest['edits'][ $file ][] = $edit;
    }
}
$manifest['removed_paths'] = array_merge($woocommerce['removed_paths'], $store_agent['removed_paths']);
$manifest['replaced_files'] = $store_agent['replaced_files'];
$manifest['removed_file_methods'] = $store_agent['removed_file_methods'];
$manifest['prune_orphan_handlers'] = $store_agent['prune_orphan_handlers'];

return $manifest;
