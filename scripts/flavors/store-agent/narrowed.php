<?php
/**
 * What the store-agent edition must
 * never ship: the WooCommerce edition's list (scripts/flavors/woocommerce/
 * narrowed.php, read here) plus every remote administrative ability and its
 * handler code.
 *
 * scripts/flavors/woocommerce/assert-narrowed.php checks the stage and the
 * zip against this list; it is written out on purpose rather than derived
 * from manifest.php, so the check does not trust the surgery. The shape of
 * each key is documented in the WooCommerce list.
 *
 * overlay/Not_In_Build.php must refuse exactly the abilities and actions
 * listed here.
 */

declare(strict_types=1);

$woocommerce = require __DIR__ . '/../woocommerce/narrowed.php';

$administration = 'site administration';

return [
    'abilities' => $woocommerce['abilities'] + [
        'wpmcp/list-plugins'                => $administration,
        'wpmcp/activate-plugin'             => $administration,
        'wpmcp/deactivate-plugin'           => $administration,
        'wpmcp/install-plugin'              => $administration,
        'wpmcp/update-plugin'               => $administration,
        'wpmcp/delete-plugin'               => $administration,
        'wpmcp/list-themes'                 => $administration,
        'wpmcp/switch-theme'                => $administration,
        'wpmcp/install-theme'               => $administration,
        'wpmcp/update-theme'                => $administration,
        'wpmcp/delete-theme'                => $administration,
        'wpmcp/manage-updates'              => $administration,
        'wpmcp/search-plugins'              => $administration,
        'wpmcp/get-plugin-info'             => $administration,
        'wpmcp/search-themes'               => $administration,
        'wpmcp/create-user'                 => $administration,
        'wpmcp/update-user'                 => $administration,
        'wpmcp/update-governance-settings'  => $administration,
        'wpmcp/create-identity'             => $administration,
        'wpmcp/delete-identity'             => $administration,
        'wpmcp/gateway-provision'           => $administration,
        'wpmcp/gateway-status'              => $administration,
        'wpmcp/gateway-revoke'              => $administration,
        'wpmcp/update-settings'             => $administration,
        'wpmcp/get-option'                  => $administration,
        'wpmcp/update-option'               => $administration,
        'wpmcp/get-maintenance-status'      => $administration,
        'wpmcp/enable-maintenance'          => $administration,
        'wpmcp/disable-maintenance'         => $administration,
        'wpmcp/list-cron-events'            => $administration,
        'wpmcp/schedule-event'              => $administration,
        'wpmcp/unschedule-event'            => $administration,
        'wpmcp/run-event'                   => $administration,
        'wpmcp/get-debug-config'            => $administration,
        'wpmcp/get-debug-log'               => $administration,
        'wpmcp/get-site-health'             => $administration,
        'wpmcp/analyze-performance'         => $administration,
        'wpmcp/scan-security'               => $administration,
        'wpmcp/incident-response'           => $administration,
        'wpmcp/trigger-backup'              => $administration,
        'wpmcp/get-backup-status'           => $administration,
        'wpmcp/list-backup-jobs'            => $administration,
        'wpmcp/cancel-backup-job'           => $administration,
        'wpmcp/get-backup-manifest'         => $administration,
        'wpmcp/delete-backup-archive'       => $administration,
        'wpmcp/list-tables'                 => $administration,
        'wpmcp/describe-table'              => $administration,
        'wpmcp/site-templates-write'        => 'theme template and global styles writes',
        'wpmcp/set-stock-key'               => 'storing third-party API keys',
    ],

    'classes' => array_merge($woocommerce['classes'], [
        'WPMCP\\Tools\\Packages\\Install_Plugin',
        'WPMCP\\Tools\\Packages\\Activate_Plugin',
        'WPMCP\\Tools\\Packages\\Deactivate_Plugin',
        'WPMCP\\Tools\\Packages\\Update_Plugin',
        'WPMCP\\Tools\\Packages\\Delete_Plugin',
        'WPMCP\\Tools\\Packages\\Install_Theme',
        'WPMCP\\Tools\\Packages\\Switch_Theme',
        'WPMCP\\Tools\\Packages\\Update_Theme',
        'WPMCP\\Tools\\Packages\\Delete_Theme',
        'WPMCP\\Tools\\Packages\\Manage_Updates',
        'WPMCP\\Tools\\Packages\\Package_Guard',
        'WPMCP\\Tools\\Users\\Create_User',
        'WPMCP\\Tools\\Users\\Update_User',
        'WPMCP\\Tools\\Identity\\Create_Identity',
        'WPMCP\\Tools\\Identity\\Delete_Identity',
        'WPMCP\\Tools\\Governance\\Update_Governance_Settings',
        'WPMCP\\Tools\\Gateway\\Gateway_Provision',
        'WPMCP\\Tools\\Gateway\\Gateway_Revoke',
        'WPMCP\\Tools\\Gateway\\Gateway_Status',
        'WPMCP\\Tools\\Settings\\Update_Settings',
        'WPMCP\\Tools\\Settings\\Site_Locale',
        'WPMCP\\Tools\\Meta\\Get_Option',
        'WPMCP\\Tools\\Meta\\Update_Option',
        'WPMCP\\Tools\\Maintenance\\Enable_Maintenance',
        'WPMCP\\Tools\\Maintenance\\Disable_Maintenance',
        'WPMCP\\Tools\\Cron\\Schedule_Event',
        'WPMCP\\Tools\\Cron\\Unschedule_Event',
        'WPMCP\\Tools\\Cron\\Run_Event',
        'WPMCP\\Tools\\Diagnostics\\Get_Debug_Log',
        'WPMCP\\Tools\\Diagnostics\\Get_Debug_Config',
        'WPMCP\\Tools\\Diagnostics\\Get_Site_Health',
        'WPMCP\\Tools\\Diagnostics\\Mail_Check',
        'WPMCP\\Tools\\Performance\\Analyze_Performance',
        'WPMCP\\Tools\\Security\\Scan_Security',
        'WPMCP\\Tools\\Security\\Incident_Response',
        'WPMCP\\Tools\\Security\\Malware_Audit',
        'WPMCP\\Tools\\Security\\Compromise_Audit',
        'WPMCP\\Tools\\Filesystem\\Php_Edit_Guard',
        'WPMCP\\Tools\\Filesystem\\Filesystem_Guard',
        'WPMCP\\Tools\\Filesystem\\Legacy_Backup_Migration',
        'WPMCP\\Tools\\Backup\\Trigger_Backup',
        'WPMCP\\Tools\\Backup\\Run_Backup_Job',
        'WPMCP\\Tools\\Backup\\Chunked_Archive_Build',
        'WPMCP\\Tools\\Backup\\Site_Archive_Builder',
        'WPMCP\\Tools\\Backup\\Restore_Files',
        'WPMCP\\Tools\\Database\\List_Tables',
        'WPMCP\\Tools\\Database\\Describe_Table',
        'WPMCP\\Tools\\SiteEditor\\Site_Templates_Write',
        'WPMCP\\Tools\\Media\\Stock\\Set_Stock_Key',
    ]),

    'paths' => array_merge($woocommerce['paths'], [
        'src/Tools/Packages',
        'src/Tools/Gateway',
        'src/Tools/Cron',
        'src/Tools/Maintenance',
        'src/Tools/Security',
        'src/Tools/Database/List_Tables.php',
        'src/Tools/Database/Describe_Table.php',
        'src/Tools/Filesystem',
        'src/Tools/Backup',
        'src/Tools/Performance',
    ]),

    'methods' => $woocommerce['methods'],

    'actions' => $woocommerce['actions'],
];
