<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

defined('ABSPATH') || exit;

/**
 * One writer per order across PHP processes: a callback, the status poller
 * and the buyer's retry never change the same order at once. Uses the
 * database named lock, which MySQL and MariaDB both have.
 */
final class OrderLock
{
    private const TIMEOUT = 5;

    /**
     * @template T
     * @param callable(): T $work
     * @return T
     * @throws LockBusy When another process holds the order for longer than the timeout.
     */
    public function run(int $orderId, callable $work, int $timeout = self::TIMEOUT)
    {
        global $wpdb;

        $name = self::name($orderId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $timeout));

        if ((string) $acquired !== '1') {
            throw new LockBusy();
        }

        try {
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a named lock is not data.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /**
     * A named lock belongs to the whole database server, not to one database.
     * The name carries the database and the table prefix, so a staging copy
     * or another shop on the same server with the same order numbers does
     * not wait for this one. MySQL allows 64 characters.
     */
    public static function name(int $orderId): string
    {
        global $wpdb;

        $database = defined('DB_NAME') ? (string) constant('DB_NAME') : '';

        return 'fluko_liqpay_order_' . substr(md5($database . '|' . $wpdb->prefix), 0, 12) . '_' . $orderId;
    }

    /**
     * Reads the order from the database again. Work done under the lock
     * starts from this copy: another process may have changed the order
     * while this one waited.
     */
    public static function fresh(int $orderId): ?\WC_Order
    {
        if (class_exists(\Automattic\WooCommerce\Caches\OrderCache::class)) {
            wc_get_container()->get(\Automattic\WooCommerce\Caches\OrderCache::class)->remove($orderId);
        }

        clean_post_cache($orderId);
        $order = wc_get_order($orderId);

        return $order instanceof \WC_Order ? $order : null;
    }
}
