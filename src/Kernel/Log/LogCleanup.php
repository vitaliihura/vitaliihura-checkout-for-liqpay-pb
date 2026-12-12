<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Kernel\Log;

use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Deletes log files older than the retention period once a day.
 */
final class LogCleanup implements RunsInSafeMode
{
    public const RETENTION_DAYS = 30;

    public function __construct(
        private readonly LogDirectory $directory,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        add_action('fluko_liqpay_daily', [$this, 'run']);
    }

    public function run(): void
    {
        /**
         * Filters how many days plugin log files are kept.
         *
         * @since 0.1.0
         *
         * @param int $days Days to keep, at least one.
         */
        $days = max(1, (int) apply_filters('fluko_liqpay_log_retention_days', self::RETENTION_DAYS));
        $oldest = gmdate('Y-m-d', time() - $days * DAY_IN_SECONDS);
        $deleted = 0;

        foreach ($this->directory->files() as $date => $files) {
            if ($date >= $oldest) {
                continue;
            }

            foreach ($files as $file) {
                wp_delete_file($file);
                $deleted++;
            }
        }

        if ($deleted > 0) {
            $this->logger->info('Old log files were deleted.', ['deleted' => $deleted]);
        }
    }
}
