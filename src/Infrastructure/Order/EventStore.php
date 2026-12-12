<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Kernel\DailyCron;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Keys of processed LiqPay events. The unique index makes the claim atomic:
 * of two requests with the same event only one inserts the row, the other
 * sees a duplicate and does nothing.
 */
final class EventStore implements RunsInSafeMode
{
    public const TABLE = 'fluko_liqpay_events';
    public const PROVIDER = 'liqpay';
    public const KEEP_DAYS = 180;

    public function register(): void
    {
        add_action(DailyCron::HOOK, [$this, 'purge']);
    }

    public static function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . self::TABLE;
    }

    public static function schema(): string
    {
        global $wpdb;

        return 'CREATE TABLE ' . self::table() . " (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  provider varchar(20) NOT NULL,
  event_key varchar(191) NOT NULL,
  order_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(40) NOT NULL DEFAULT '',
  source varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY provider_event (provider,event_key),
  KEY created_at (created_at),
  KEY order_id (order_id)
) " . $wpdb->get_charset_collate() . ';';
    }

    /**
     * True when this call recorded the event first and has to process it.
     *
     * @throws PaymentNotApplied When the database refused the row.
     */
    public function claim(string $key, int $orderId, string $status, string $source = ''): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the insert is the lock; caching it would defeat the purpose.
        $inserted = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO %i (provider, event_key, order_id, status, source, created_at) VALUES (%s, %s, %d, %s, %s, %s)',
            self::table(),
            self::PROVIDER,
            $key,
            $orderId,
            substr($status, 0, 40),
            substr($source, 0, 20),
            gmdate('Y-m-d H:i:s'),
        ));

        // INSERT IGNORE skips a duplicate key, but a missing table, a deadlock or
        // a lock wait timeout still fail: that is not a duplicate.
        if ($inserted === false) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log, never to a page.
            throw new PaymentNotApplied('Could not record the LiqPay event: ' . $wpdb->last_error);
        }

        return $inserted === 1;
    }

    /**
     * True when the event was recorded earlier. A plain read that does not
     * wait for the order lock.
     */
    public function has(string $key): bool
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, the answer must be current.
        return $wpdb->get_var($wpdb->prepare('SELECT 1 FROM %i WHERE provider = %s AND event_key = %s', self::table(), self::PROVIDER, $key)) !== null;
    }

    /**
     * Drops a claim whose processing failed, so the retried event is handled.
     */
    public function forget(string $key): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, write path.
        $wpdb->delete(self::table(), ['provider' => self::PROVIDER, 'event_key' => $key], ['%s', '%s']);
    }

    /**
     * Payment events for the Log tab, the latest first.
     *
     * @return list<array{order_id: int, status: string, source: string, created_at: int}>
     */
    public function recent(?string $day = null, int $orderId = 0, int $limit = 25, int $offset = 0): array
    {
        global $wpdb;

        [$where, $args] = self::filter($day, $orderId);
        $args[] = max(1, min(500, $limit));
        $args[] = max(0, $offset);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, admin screen; $where holds placeholders only, matched by $args.
        $rows = $wpdb->get_results($wpdb->prepare("SELECT order_id, status, source, created_at FROM %i WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", ...$args), ARRAY_A);

        return array_values(array_map(static fn(array $row): array => [
            'order_id' => (int) $row['order_id'],
            'status' => (string) $row['status'],
            'source' => (string) $row['source'],
            'created_at' => (int) strtotime($row['created_at'] . ' UTC'),
        ], is_array($rows) ? $rows : []));
    }

    /**
     * Number of events for the filter, counted up to $cap: the pager needs
     * no more, and half a year of events is not read on every page view.
     */
    public function count(?string $day = null, int $orderId = 0, int $cap = 1000): int
    {
        global $wpdb;

        [$where, $args] = self::filter($day, $orderId);
        $args[] = max(1, $cap);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- own table, admin screen; $where holds placeholders only, matched by $args.
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM (SELECT 1 FROM %i WHERE {$where} LIMIT %d) AS capped", ...$args));
    }

    /**
     * WHERE clause of placeholders and the values for them.
     *
     * @return array{0: string, 1: list<int|string>}
     */
    private static function filter(?string $day, int $orderId): array
    {
        $where = 'provider = %s';
        $args = [self::table(), self::PROVIDER];

        if ($day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1) {
            $where .= ' AND created_at >= %s AND created_at < %s';
            $start = (int) strtotime($day . ' 00:00:00 UTC');
            $args[] = gmdate('Y-m-d H:i:s', $start);
            $args[] = gmdate('Y-m-d H:i:s', $start + DAY_IN_SECONDS);
        }

        if ($orderId > 0) {
            $where .= ' AND order_id = %d';
            $args[] = $orderId;
        }

        return [$where, $args];
    }

    /**
     * Days with events, newest first, as Y-m-d in UTC.
     *
     * @return list<string>
     */
    public function days(int $limit = 30): array
    {
        global $wpdb;

        // DISTINCT DATE(created_at) reads every row of the table. One step back
        // per day through the created_at index costs a short seek each, so the
        // list stays fast with half a year of events.
        $days = [];
        $before = '9999-12-31 00:00:00';

        while (count($days) < $limit) {
            // The optimizer picks a full scan for MAX() here, the index is named.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, admin screen.
            $last = $wpdb->get_var($wpdb->prepare('SELECT created_at FROM %i FORCE INDEX (created_at) WHERE created_at < %s AND provider = %s ORDER BY created_at DESC LIMIT 1', self::table(), $before, self::PROVIDER));

            if (! is_string($last) || $last === '') {
                break;
            }

            $days[] = substr($last, 0, 10);
            $before = substr($last, 0, 10) . ' 00:00:00';
        }

        return $days;
    }

    public function purge(int $days = self::KEEP_DAYS): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, daily cleanup.
        $wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', self::table(), gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS)));
    }
}
