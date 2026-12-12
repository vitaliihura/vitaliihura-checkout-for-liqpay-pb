<?php

/**
 * Removes plugin data when the plugin is deleted, but only if the owner asked
 * for it in the settings. Deleting a plugin to reinstall it must not wipe
 * its configuration. Orders keep their payment meta: it belongs to the
 * store's sales history, not to the plugin.
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

(static function (): void {
    $options = [
        'fluko_liqpay_options',
        'fluko_liqpay_schema_version',
        'fluko_liqpay_safe_mode',
        'fluko_liqpay_debug_until',
        'fluko_liqpay_recent_errors',
        'fluko_liqpay_digest',
        'fluko_liqpay_digest_sent',
        'fluko_liqpay_boot_failure',
        'fluko_liqpay_connection',
        'fluko_liqpay_last_callback',
        'fluko_liqpay_private_key',
        'fluko_liqpay_sandbox_private_key',
        // The gateway settings and the options of version 1.0.1.
        'woocommerce_pglp_liqpay_settings',
        'pglp_db_version',
        'pglp_import_dismissed',
        'pglp_last_callback',
    ];

    $cleanSite = static function () use ($options): void {
        global $wpdb;

        $settings = get_option('fluko_liqpay_options', []);

        if (! is_array($settings) || empty($settings['delete_data'])) {
            return;
        }

        foreach ($options as $option) {
            delete_option($option);
        }

        delete_transient('fluko_liqpay_failures');
        delete_transient('fluko_liqpay_api_trouble');
        delete_transient('fluko_liqpay_api_trouble_background');
        delete_transient('fluko_liqpay_migration_failed');
        delete_transient('fluko_liqpay_legacy_hooks_reported');
        wp_clear_scheduled_hook('fluko_liqpay_daily');
        wp_clear_scheduled_hook('pglp_reconcile_payments');

        // Status checks and emails still queued for this plugin.
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'fluko-liqpay');
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- the plugin's own table goes with its data.
        $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'fluko_liqpay_events'));

        // The plugin is not loaded here, so a moved log directory set through
        // the fluko_liqpay_log_directory filter is not seen.
        $uploads = wp_upload_dir(null, false);
        $directory = $uploads['basedir'] . '/fluko-logs';
        $found = glob($directory . '/*.log');

        foreach ($found === false ? [] : $found as $file) {
            if (preg_match('/^vitaliihura-checkout-for-liqpay(?:\.\d+)?-\d{4}-\d{2}-\d{2}-[a-f0-9]{16}\.log$/', basename($file)) === 1) {
                wp_delete_file($file);
            }
        }

        // The directory itself stays: other Fluko plugins may log there, and
        // removing it needs rmdir, which the catalogue checks reject.
    };

    if (! is_multisite()) {
        $cleanSite();
    } else {
        // Options and uploads are per site, so each site is cleaned separately.
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            $cleanSite();
            restore_current_blog();
        }
    }

    delete_metadata('user', 0, 'fluko_liqpay_errors_dismissed', '', true);
})();
