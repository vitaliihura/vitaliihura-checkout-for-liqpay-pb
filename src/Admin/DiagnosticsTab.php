<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Kernel\Admin\Diagnostics;

defined('ABSPATH') || exit;

/**
 * Diagnostics tab: what the plugin needs from the server and WooCommerce,
 * recent errors, debug logging and the error digest.
 */
final class DiagnosticsTab
{
    public function __construct(
        private readonly Diagnostics $diagnostics,
        private readonly Credentials $credentials,
    ) {}

    public function render(): void
    {
        ?>
        <div class="fluko-admin__columns">
            <div class="fluko-admin__stack">
                <section class="fluko-admin__card">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Environment', 'vitaliihura-checkout-for-liqpay'); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('What the plugin needs from the server and WooCommerce.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <ul class="fluko-checks">
                        <?php $this->renderEnvironment(); ?>
                        <?php $this->diagnostics->renderSafeModeRow(); ?>
                    </ul>
                </section>
                <?php $this->diagnostics->renderRecentErrorsCard(); ?>
            </div>
            <div class="fluko-admin__stack">
                <?php $this->diagnostics->renderDebugCard(); ?>
                <?php $this->diagnostics->renderDigestCard(); ?>
            </div>
        </div>
        <?php
    }

    private function renderEnvironment(): void
    {
        $this->row('', sprintf('PHP %s', PHP_VERSION), __('8.1 or newer is required.', 'vitaliihura-checkout-for-liqpay'));

        $hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $this->row(
            '',
            sprintf('WooCommerce %s', defined('WC_VERSION') ? WC_VERSION : ''),
            $hpos
                ? __('High-performance order storage is on.', 'vitaliihura-checkout-for-liqpay')
                : __('Orders are stored as posts. The plugin works with both storages.', 'vitaliihura-checkout-for-liqpay'),
        );

        $this->row(
            '',
            __('Private keys are encrypted', 'vitaliihura-checkout-for-liqpay'),
            $this->credentials->usesDerivedEncryptionKey()
                ? __('The key comes from the WordPress salts. A separate FLUKO_LIQPAY_ENCRYPTION_KEY in wp-config.php keeps the keys readable if the salts change.', 'vitaliihura-checkout-for-liqpay')
                : __('The key comes from FLUKO_LIQPAY_ENCRYPTION_KEY.', 'vitaliihura-checkout-for-liqpay'),
        );

        $late = $this->lateTasks();

        if ($late > 0) {
            $this->row(
                'warning',
                __('Scheduled tasks are late', 'vitaliihura-checkout-for-liqpay'),
                sprintf(
                    /* translators: %d: number of overdue tasks. */
                    _n('%d task is overdue, so status checks of unpaid orders may wait too. WP-Cron does not reach the site, set a server cron.', '%d tasks are overdue, so status checks of unpaid orders may wait too. WP-Cron does not reach the site, set a server cron.', $late, 'vitaliihura-checkout-for-liqpay'),
                    $late,
                ),
                'https://developer.wordpress.org/plugins/cron/hooking-wp-cron-into-the-system-task-scheduler/',
                __('How to fix', 'vitaliihura-checkout-for-liqpay'),
            );
        } else {
            $this->row('', __('Scheduled tasks run on time', 'vitaliihura-checkout-for-liqpay'), __('Status checks of unpaid orders run when planned.', 'vitaliihura-checkout-for-liqpay'));
        }
    }

    /**
     * Pending Action Scheduler tasks more than ten minutes past their time.
     */
    private function lateTasks(): int
    {
        if (! function_exists('as_get_scheduled_actions')) {
            return 0;
        }

        $late = as_get_scheduled_actions([
            'status' => \ActionScheduler_Store::STATUS_PENDING,
            'date' => gmdate('Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS),
            'date_compare' => '<=',
            'per_page' => 100,
        ], 'ids');

        return is_array($late) ? count($late) : 0;
    }

    private function row(string $state, string $title, string $detail, string $url = '', string $action = ''): void
    {
        ?>
        <li <?php echo $state !== '' ? 'data-state="' . esc_attr($state) . '"' : ''; ?>>
            <strong><?php echo esc_html($title); ?></strong>
            <span class="fluko-checks__detail"><?php echo esc_html($detail); ?></span>
            <?php if ($url !== '') : ?>
                <a class="fluko-btn fluko-btn--ink fluko-btn--sm fluko-checks__action" href="<?php echo esc_url($url); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html($action); ?></a>
            <?php endif; ?>
        </li>
        <?php
    }
}
