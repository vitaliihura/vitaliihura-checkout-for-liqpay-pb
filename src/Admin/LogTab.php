<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Infrastructure\Order\EventStore;
use Fluko\LiqPay\Kernel\Admin\Diagnostics;

defined('ABSPATH') || exit;

/**
 * Log tab: callbacks, status checks and refunds as the plugin recorded them
 * in its own table. The detailed text log is kept by WooCommerce.
 */
final class LogTab
{
    private const PER_PAGE = 20;
    /** Events counted for the pager; past this the day or order filter helps. */
    private const COUNT_CAP = 1000;

    public function __construct(
        private readonly EventStore $events,
        private readonly Diagnostics $diagnostics,
    ) {}

    public function render(): void
    {
        $days = $this->events->days();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only filters.
        $day = isset($_GET['day']) ? sanitize_text_field(wp_unslash($_GET['day'])) : '';
        $order = isset($_GET['order']) ? absint(wp_unslash($_GET['order'])) : 0;
        $page = isset($_GET['paged']) ? max(1, absint(wp_unslash($_GET['paged']))) : 1;
        // phpcs:enable

        $day = in_array($day, $days, true) ? $day : '';
        $total = $this->events->count($day !== '' ? $day : null, $order, self::COUNT_CAP);
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);
        $rows = $this->events->recent($day !== '' ? $day : null, $order, self::PER_PAGE, ($page - 1) * self::PER_PAGE);
        $orders = [];
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__card-head">
                <div>
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Log', 'vitaliihura-checkout-for-liqpay'); ?></h2>
                    <p class="fluko-admin__hint">
                        <?php
                        /* translators: %d: number of days. */
                        echo esc_html(sprintf(__('Callbacks, status checks and refunds. Kept for %d days.', 'vitaliihura-checkout-for-liqpay'), EventStore::KEEP_DAYS));
        ?>
                    </p>
                </div>
            </div>

            <form class="fluko-admin__filters" method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>">
                <input type="hidden" name="page" value="<?php echo esc_attr(SettingsPage::SLUG); ?>">
                <input type="hidden" name="tab" value="log">
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-log-day"><?php esc_html_e('Day', 'vitaliihura-checkout-for-liqpay'); ?></label>
                    <select class="fluko-field fluko-field--sm" id="fluko-log-day" name="day">
                        <option value=""><?php esc_html_e('Latest events', 'vitaliihura-checkout-for-liqpay'); ?></option>
                        <?php foreach ($days as $value) : ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($value, $day); ?>><?php echo esc_html(wp_date((string) get_option('date_format'), (int) strtotime($value . ' 12:00:00 UTC')) ?: $value); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="fluko-admin__field">
                    <label class="fluko-label" for="fluko-log-order"><?php esc_html_e('Order ID', 'vitaliihura-checkout-for-liqpay'); ?></label>
                    <input class="fluko-field fluko-field--sm" id="fluko-log-order" type="search" inputmode="numeric" name="order" value="<?php echo $order > 0 ? esc_attr((string) $order) : ''; ?>">
                </div>
                <button type="submit" class="fluko-btn fluko-btn--line fluko-btn--sm"><?php esc_html_e('Show', 'vitaliihura-checkout-for-liqpay'); ?></button>
            </form>

            <?php if ($rows === []) : ?>
                <p class="fluko-admin__empty"><?php esc_html_e('No events for this filter.', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <?php else : ?>
                <table class="fluko-rows fluko-rows--pairs">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Time', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('Order', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('Event', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('LiqPay status', 'vitaliihura-checkout-for-liqpay'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $row) : ?>
                            <?php
            $tone = Labels::tone($row['status']);
                            // An order often has several events on a page: load it once.
                            $wcOrder = $row['order_id'] > 0 ? ($orders[$row['order_id']] ??= wc_get_order($row['order_id'])) : false;
                            ?>
                            <tr>
                                <td><?php echo esc_html(Labels::when($row['created_at'])); ?></td>
                                <td>
                                    <?php if ($wcOrder instanceof \WC_Order) : ?>
                                        <a href="<?php echo esc_url($wcOrder->get_edit_order_url()); ?>">#<?php echo esc_html($wcOrder->get_order_number()); ?></a>
                                    <?php elseif ($row['order_id'] > 0) : ?>
                                        #<?php echo esc_html((string) $row['order_id']); ?>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html(Labels::source($row['source'])); ?></td>
                                <td><span class="fluko-badge<?php echo $tone !== '' ? ' fluko-badge--' . esc_attr($tone) : ''; ?>"><?php echo esc_html($row['status']); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php $this->renderPager($page, $pages, $total, count($rows), ['day' => $day, 'order' => $order > 0 ? (string) $order : '']); ?>
            <?php endif; ?>

            <hr class="fluko-admin__divider">
            <?php $this->diagnostics->renderLog('log'); ?>
        </section>
        <?php
    }

    /**
     * @param array<string, string> $filter Current filter, kept in the links.
     */
    private function renderPager(int $page, int $pages, int $total, int $shown, array $filter): void
    {
        $first = ($page - 1) * self::PER_PAGE + 1;
        $url = static fn(int $to): string => add_query_arg(
            array_filter(['page' => SettingsPage::SLUG, 'tab' => 'log', 'paged' => $to > 1 ? (string) $to : ''] + $filter, static fn(string $v): bool => $v !== ''),
            admin_url('admin.php'),
        );
        ?>
        <nav class="fluko-pager" aria-label="<?php esc_attr_e('Log pages', 'vitaliihura-checkout-for-liqpay'); ?>">
            <span>
                <?php
                echo esc_html($total >= self::COUNT_CAP
                    /* translators: 1: first event on the page, 2: last event on the page, 3: number of events. */
                    ? sprintf(__('Events %1$d to %2$d of more than %3$s. Pick a day or an order to see older ones.', 'vitaliihura-checkout-for-liqpay'), $first, $first + $shown - 1, number_format_i18n(self::COUNT_CAP))
                    /* translators: 1: first event on the page, 2: last event on the page, 3: number of events. */
                    : sprintf(__('Events %1$d to %2$d of %3$s', 'vitaliihura-checkout-for-liqpay'), $first, $first + $shown - 1, number_format_i18n($total)));
        ?>
            </span>
            <?php if ($pages > 1) : ?>
                <span class="fluko-pager__links">
                    <?php if ($page > 1) : ?>
                        <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page - 1)); ?>" rel="prev"><?php esc_html_e('Newer', 'vitaliihura-checkout-for-liqpay'); ?></a>
                    <?php endif; ?>
                    <?php if ($page < $pages) : ?>
                        <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($url($page + 1)); ?>" rel="next"><?php esc_html_e('Older', 'vitaliihura-checkout-for-liqpay'); ?></a>
                    <?php endif; ?>
                </span>
            <?php endif; ?>
        </nav>
        <?php
    }
}
