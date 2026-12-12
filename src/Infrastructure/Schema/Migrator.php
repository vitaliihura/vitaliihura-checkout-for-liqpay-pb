<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Schema;

use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\Order\EventStore;
use Fluko\LiqPay\Infrastructure\StatusPoller;
use Fluko\LiqPay\Kernel\Log\Logger;
use Fluko\LiqPay\Kernel\Module;
use Fluko\LiqPay\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Schema versioning.
 *
 * Migrations run on plugins_loaded rather than on activation: the activation
 * hook does not fire when a plugin is updated, so activation based migrations
 * silently skip every release after the first. An update that lands under
 * traffic must not run the steps in every request at once: one request takes
 * a database lock and migrates, the others go on with the schema they find.
 * Every step is safe to run again.
 */
final class Migrator implements Module
{
    private const OPTION = 'fluko_liqpay_schema_version';
    private const CURRENT = 5;
    /**
     * A failed step waits this long before the next try, so a broken
     * migration runs once a minute instead of in every request. It is still
     * an error of the plugin: one that keeps failing turns on safe mode.
     */
    private const RETRY_AFTER = MINUTE_IN_SECONDS;
    private const FAILED = 'fluko_liqpay_migration_failed';
    public const LOCK = 'fluko_liqpay_migrate';
    /** Settings of 1.0.1 live under the same gateway ID. */
    private const LEGACY_SETTINGS = 'woocommerce_pglp_liqpay_settings';
    /** The reconcile window of 1.0.1 when its setting is empty, in hours. */
    private const LEGACY_WINDOW = 72;
    private const AFTER_WOOCOMMERCE_INIT = 20;

    public function __construct(
        private readonly Logger $logger,
        private readonly Credentials $credentials,
        private readonly StatusPoller $poller,
    ) {}

    public function register(): void
    {
        // Called straight away rather than hooked: modules register from within
        // plugins_loaded, so any hook on that same action has already fired.
        // The check below is a single option read on requests that need nothing.
        $this->migrate();
    }

    public function migrate(): void
    {
        $installed = (int) get_option(self::OPTION, 0);

        if ($installed >= self::CURRENT || get_transient(self::FAILED) !== false) {
            return;
        }

        global $wpdb;
        // A named lock belongs to the whole database server. Another site
        // migrating at the same second only moves this one to its next request.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::LOCK));

        if ((string) $acquired !== '1') {
            return;
        }

        try {
            $this->runSteps($installed);
        } catch (\Throwable $error) {
            set_transient(self::FAILED, 1, self::RETRY_AFTER);

            throw $error;
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::LOCK));
        }
    }

    private function runSteps(int $installed): void
    {
        $this->logger->info('Schema migration started.', ['from_version' => $installed, 'to_version' => self::CURRENT]);

        foreach ($this->steps() as $version => $step) {
            if ($version <= $installed) {
                continue;
            }

            try {
                $step();
            } catch (\Throwable $error) {
                // The version stays at the last finished step, so the next
                // request retries from here instead of skipping it.
                $this->logger->error('Schema migration step failed.', ['step' => $version, 'exception' => $error]);

                throw $error;
            }

            update_option(self::OPTION, $version, true);
        }

        $this->logger->info('Schema migration finished.', ['to_version' => self::CURRENT]);
    }

    /**
     * @return array<int, callable(): void>
     */
    private function steps(): array
    {
        return [
            1 => static function (): void {
                // First release: nothing to migrate yet.
            },
            2 => static function (): void {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                dbDelta(EventStore::schema());
            },
            3 => static function (): void {
                require_once ABSPATH . 'wp-admin/includes/upgrade.php';
                // Adds the source column and the order index for the Log tab.
                dbDelta(EventStore::schema());
            },
            4 => function (): void {
                // Upgrade from 1.0.1: private keys out of the plain settings,
                // and its reconcile cron, which the status poller replaces.
                $moved = $this->credentials->moveLegacyPrivateKeys();

                if ($moved !== []) {
                    $this->logger->info('LiqPay private keys of version 1.0.1 moved to encrypted storage.', ['event' => 'key_migration', 'fields' => $moved]);
                }

                wp_clear_scheduled_hook('pglp_reconcile_payments');

                // The cron also watched unpaid orders, the status checks take
                // them over. Migrations run on plugins_loaded, when orders
                // cannot be read yet: WooCommerce registers their post types
                // and statuses on init, up to priority 9.
                $watch = fn() => $this->watchLegacyOrders();

                if (did_action('init') > 0) {
                    $watch();
                } else {
                    add_action('init', $watch, self::AFTER_WOOCOMMERCE_INIT);
                }
            },
            5 => static function (): void {
                // Both are read on every request. Autoloaded, they come with
                // the options WordPress loads anyway and cost no query; safe
                // mode keeps an empty record while it is off for that reason.
                wp_set_option_autoload(self::OPTION, true);

                if (! add_option(SafeMode::OPTION, [], '', true)) {
                    wp_set_option_autoload(SafeMode::OPTION, true);
                }
            },
        ];
    }

    private function watchLegacyOrders(): void
    {
        $settings = get_option(self::LEGACY_SETTINGS, []);
        $hours = is_array($settings) ? absint($settings['reconcile_window'] ?? 0) : 0;
        $watched = $this->poller->watchLegacyOrders($hours > 0 ? $hours : self::LEGACY_WINDOW);

        if ($watched > 0) {
            $this->logger->info('Unpaid orders of version 1.0.1 put under status checks.', ['event' => 'legacy_orders', 'count' => $watched]);
        }
    }
}
