<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Api\CallbackController;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Infrastructure\StatusPoller;
use Fluko\LiqPay\Infrastructure\WooCommerce\CheckoutBuilder;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;

defined('ABSPATH') || exit;

/**
 * Overview tab: the connection state with the callback address, recent
 * LiqPay orders and orders that need a person.
 */
final class OverviewTab
{
    /** Orders listed in Needs attention; the rest open in the orders list. */
    private const ATTENTION_SHOWN = 20;

    /** @var \Closure(): Gateway */
    private \Closure $gateway;

    /**
     * @param callable(): Gateway $gateway
     */
    public function __construct(
        callable $gateway,
        private readonly Credentials $credentials,
        private readonly ConnectionCheck $check,
    ) {
        $this->gateway = \Closure::fromCallable($gateway);
    }

    /**
     * Pills on the hero: mode, keys and the last callback.
     *
     * @return list<array{0: string, 1: string}> Modifier and text.
     */
    public function heroPills(): array
    {
        $mode = ($this->gateway)()->mode();
        $pills = [$mode === Mode::Test
            ? ['warning', __('Test mode', 'vitaliihura-checkout-for-liqpay')]
            : ['', __('Live mode', 'vitaliihura-checkout-for-liqpay')]];

        $pills[] = match ($this->connection()) {
            'none' => ['error', __('No keys', 'vitaliihura-checkout-for-liqpay')],
            'unchecked' => ['warning', __('Keys not checked', 'vitaliihura-checkout-for-liqpay')],
            'ok' => ['', __('Connected', 'vitaliihura-checkout-for-liqpay')],
            default => ['error', __('Keys rejected', 'vitaliihura-checkout-for-liqpay')],
        };

        $last = (int) get_option(CallbackController::LAST_CALLBACK_OPTION, 0);
        $pills[] = ['plain', $last > 0
            /* translators: %s: time span such as 12 mins ago. */
            ? sprintf(__('Last callback %s', 'vitaliihura-checkout-for-liqpay'), Labels::ago($last))
            : __('No callbacks yet', 'vitaliihura-checkout-for-liqpay')];

        return $pills;
    }

    /**
     * State of the keys of the current mode: none, unchecked, ok or rejected.
     */
    public function connection(): string
    {
        $mode = ($this->gateway)()->mode();

        if ($this->credentials->pair($mode) === null) {
            return 'none';
        }

        $result = $this->check->results()[$mode->value] ?? null;

        if ($result === null) {
            return 'unchecked';
        }

        return $result['state'] === 'ok' ? 'ok' : 'rejected';
    }

    public function render(): void
    {
        ?>
        <div class="fluko-admin__columns">
            <div class="fluko-admin__stack">
                <?php $this->renderConnection(); ?>
                <?php $this->renderOrders(); ?>
            </div>
            <div class="fluko-admin__stack">
                <?php $this->renderAttention(); ?>
                <section class="fluko-admin__card fluko-admin__card--soft">
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Help', 'vitaliihura-checkout-for-liqpay'); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('Setup steps, test cards and answers to common questions are on the plugin page at wordpress.org.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <a class="fluko-btn fluko-btn--ink fluko-btn--sm" href="https://wordpress.org/plugins/vitaliihura-checkout-for-liqpay/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open the guide', 'vitaliihura-checkout-for-liqpay'); ?></a>
                </section>
            </div>
        </div>
        <?php
    }

    private function renderConnection(): void
    {
        $gateway = ($this->gateway)();
        $mode = $gateway->mode();
        $results = $this->check->results();
        $checked = array_filter(array_map(static fn(array $r): int => $r['at'], $results));
        $settings = admin_url('admin.php?page=' . SettingsPage::SLUG . '&tab=settings');
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__card-head">
                <div>
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Connection', 'vitaliihura-checkout-for-liqpay'); ?></h2>
                    <p class="fluko-admin__hint">
                        <?php
                        echo esc_html($checked === []
                            ? __('The keys have not been checked yet.', 'vitaliihura-checkout-for-liqpay')
                            /* translators: %s: time span such as 2 mins ago. */
                            : sprintf(__('Keys checked %s.', 'vitaliihura-checkout-for-liqpay'), Labels::ago(max($checked))));
        ?>
                    </p>
                </div>
                <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url($settings . '#keys'); ?>"><?php esc_html_e('Keys and mode', 'vitaliihura-checkout-for-liqpay'); ?></a>
            </div>
            <ul class="fluko-checks">
                <?php
                if ($gateway->enabled !== 'yes') {
                    $this->item('warning', __('LiqPay is off at checkout', 'vitaliihura-checkout-for-liqpay'), __('Customers do not see the method until it is turned on.', 'vitaliihura-checkout-for-liqpay'), $settings . '#method', __('Turn on', 'vitaliihura-checkout-for-liqpay'));
                } elseif (! in_array(get_woocommerce_currency(), $gateway->currencies(), true)) {
                    /* translators: 1: store currency, 2: list of supported currencies. */
                    $this->item('error', __('The store currency is not supported', 'vitaliihura-checkout-for-liqpay'), sprintf(__('The store sells in %1$s, LiqPay takes %2$s.', 'vitaliihura-checkout-for-liqpay'), get_woocommerce_currency(), implode(', ', $gateway->currencies())));
                }

        if ($mode === Mode::Test) {
            $this->item(
                'warning',
                __('Test mode is on', 'vitaliihura-checkout-for-liqpay'),
                $gateway->get_option('test_mode_for_admins', 'yes') === 'yes'
                    ? __('Customers pay with test cards and no money is taken. Only shop managers see the method at checkout.', 'vitaliihura-checkout-for-liqpay')
                    : __('Customers pay with test cards and no money is taken. Everyone sees the method at checkout.', 'vitaliihura-checkout-for-liqpay'),
                $settings . '#keys',
                __('Go live', 'vitaliihura-checkout-for-liqpay'),
            );
        } else {
            $this->item('ok', __('Live mode', 'vitaliihura-checkout-for-liqpay'), __('Payments take real money.', 'vitaliihura-checkout-for-liqpay'));
        }

        foreach ([Mode::Live, Mode::Test] as $keysMode) {
            $this->renderKeys($keysMode, $results[$keysMode->value] ?? null, $mode);
        }

        $last = (int) get_option(CallbackController::LAST_CALLBACK_OPTION, 0);
        $last > 0
            /* translators: %s: time span such as 12 mins ago. */
            ? $this->item('ok', __('Callbacks arrive', 'vitaliihura-checkout-for-liqpay'), sprintf(__('The last one came %s.', 'vitaliihura-checkout-for-liqpay'), Labels::ago($last)))
            : $this->item('off', __('No callbacks yet', 'vitaliihura-checkout-for-liqpay'), __('They come after the first payment. Until then the status checks below keep orders up to date.', 'vitaliihura-checkout-for-liqpay'));

        $this->renderPolls();
        ?>
                <li data-state="off">
                    <strong><?php esc_html_e('Callback address', 'vitaliihura-checkout-for-liqpay'); ?></strong>
                    <span class="fluko-checks__detail"><?php esc_html_e('The plugin sends it with every payment, there is nothing to set in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'); ?></span>
                    <div class="fluko-checks__detail fluko-copy">
                        <code><?php echo esc_html(CheckoutBuilder::callbackUrl()); ?></code>
                        <button type="button" class="fluko-btn fluko-btn--line fluko-btn--sm" data-fluko-copy="<?php echo esc_attr(CheckoutBuilder::callbackUrl()); ?>"><?php esc_html_e('Copy', 'vitaliihura-checkout-for-liqpay'); ?></button>
                    </div>
                </li>
            </ul>
        </section>
        <?php
    }

    /**
     * @param array{state: string, code: string, at: int}|null $result
     */
    private function renderKeys(Mode $mode, ?array $result, Mode $active): void
    {
        $live = $mode === Mode::Live;
        $pair = $this->credentials->pair($mode);

        if ($pair === null) {
            $this->item(
                $mode === $active ? 'error' : 'off',
                $live ? __('Live keys are not set', 'vitaliihura-checkout-for-liqpay') : __('Sandbox keys are not set', 'vitaliihura-checkout-for-liqpay'),
                __('Both keys are in the LiqPay account, store settings, API section.', 'vitaliihura-checkout-for-liqpay'),
            );

            return;
        }

        $where = match ($this->credentials->source($mode, 'private')) {
            'constant' => __('private key from wp-config.php', 'vitaliihura-checkout-for-liqpay'),
            'env' => __('private key from the server environment', 'vitaliihura-checkout-for-liqpay'),
            default => __('private key saved encrypted', 'vitaliihura-checkout-for-liqpay'),
        };
        /* translators: 1: shortened public key, 2: where the private key comes from. */
        $detail = sprintf(__('Public key %1$s, %2$s.', 'vitaliihura-checkout-for-liqpay'), self::short($pair->publicKey), $where);

        if ($result === null) {
            $this->item('warning', $live ? __('Live keys are not checked', 'vitaliihura-checkout-for-liqpay') : __('Sandbox keys are not checked', 'vitaliihura-checkout-for-liqpay'), $detail . ' ' . __('Press Check connection at the top.', 'vitaliihura-checkout-for-liqpay'));

            return;
        }

        if ($result['state'] === 'ok') {
            $this->item('ok', $live ? __('Live keys work', 'vitaliihura-checkout-for-liqpay') : __('Sandbox keys work', 'vitaliihura-checkout-for-liqpay'), $detail . ' ' . ConnectionCheck::describe($mode, $result));

            return;
        }

        $this->item('error', $live ? __('Live keys do not work', 'vitaliihura-checkout-for-liqpay') : __('Sandbox keys do not work', 'vitaliihura-checkout-for-liqpay'), ConnectionCheck::describe($mode, $result));
    }

    private function renderPolls(): void
    {
        if (! function_exists('as_get_scheduled_actions')) {
            return;
        }

        $pending = ['hook' => StatusPoller::HOOK, 'group' => StatusPoller::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING];
        $late = as_get_scheduled_actions($pending + ['date' => gmdate('Y-m-d H:i:s', time() - 10 * MINUTE_IN_SECONDS), 'date_compare' => '<=', 'per_page' => 1], 'ids');

        if (is_array($late) && $late !== []) {
            $this->item('warning', __('Status checks are late', 'vitaliihura-checkout-for-liqpay'), __('Scheduled tasks do not run on time, so unpaid orders are checked late. The Diagnostics tab says how to fix it.', 'vitaliihura-checkout-for-liqpay'), admin_url('admin.php?page=' . SettingsPage::SLUG . '&tab=diagnostics'), __('Diagnostics', 'vitaliihura-checkout-for-liqpay'));

            return;
        }

        $next = as_next_scheduled_action(StatusPoller::HOOK, null, StatusPoller::GROUP);
        // One query: the checks of an order are chained, so one waits in the
        // queue per order and the number of actions is the number of orders.
        $orders = (int) \ActionScheduler::store()->query_actions($pending, 'count');

        $this->item(
            'ok',
            __('Status checks run', 'vitaliihura-checkout-for-liqpay'),
            $orders === 0
                ? __('No unpaid orders wait for a check.', 'vitaliihura-checkout-for-liqpay')
                : sprintf(
                    /* translators: 1: number of orders, 2: time span such as 8 mins. */
                    _n('%1$d order waits for a check, the next one in %2$s.', '%1$d orders wait for a check, the next one in %2$s.', $orders, 'vitaliihura-checkout-for-liqpay'),
                    $orders,
                    is_int($next) ? human_time_diff(time(), max(time(), $next)) : __('a minute', 'vitaliihura-checkout-for-liqpay'),
                ),
        );
    }

    private function renderOrders(): void
    {
        $orders = wc_get_orders(['payment_method' => Gateway::ID, 'limit' => 5, 'orderby' => 'date', 'order' => 'DESC', 'type' => 'shop_order']);
        $orders = is_array($orders) ? array_filter($orders, static fn($o): bool => $o instanceof \WC_Order) : [];
        ?>
        <section class="fluko-admin__card">
            <div class="fluko-admin__card-head">
                <div>
                    <h2 class="fluko-admin__card-title"><?php esc_html_e('Recent LiqPay orders', 'vitaliihura-checkout-for-liqpay'); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('The last 5 orders paid or started with LiqPay.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                </div>
                <a class="fluko-btn fluko-btn--line fluko-btn--sm" href="<?php echo esc_url(OrdersFilter::url()); ?>"><?php esc_html_e('All LiqPay orders', 'vitaliihura-checkout-for-liqpay'); ?></a>
            </div>
            <?php if ($orders === []) : ?>
                <p class="fluko-admin__empty"><?php esc_html_e('No orders with LiqPay yet.', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <?php else : ?>
                <table class="fluko-rows fluko-rows--pairs">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Order', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('Date', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('Total', 'vitaliihura-checkout-for-liqpay'); ?></th>
                            <th><?php esc_html_e('LiqPay', 'vitaliihura-checkout-for-liqpay'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order) : ?>
                            <?php [$tone, $label] = Labels::order($order); ?>
                            <tr>
                                <td><a href="<?php echo esc_url($order->get_edit_order_url()); ?>">#<?php echo esc_html($order->get_order_number()); ?></a> <?php echo esc_html(self::buyer($order)); ?></td>
                                <td><?php echo esc_html($order->get_date_created() !== null ? Labels::when($order->get_date_created()->getTimestamp()) : ''); ?></td>
                                <td><?php echo esc_html(Labels::money($order->get_total('edit'), $order->get_currency())); ?></td>
                                <td><span class="fluko-badge<?php echo $tone !== '' ? ' fluko-badge--' . esc_attr($tone) : ''; ?>"><?php echo esc_html($label); ?></span></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
        <?php
    }

    private function renderAttention(): void
    {
        $found = wc_get_orders(OrdersFilter::attentionArgs() + [
            'payment_method' => Gateway::ID,
            'type' => 'shop_order',
            'limit' => self::ATTENTION_SHOWN,
            'orderby' => 'date',
            'order' => 'DESC',
            'paginate' => true,
        ]);
        $orders = is_object($found) && isset($found->orders) && is_array($found->orders) ? $found->orders : [];
        $total = is_object($found) && isset($found->total) ? (int) $found->total : count($orders);
        $items = [];

        foreach ($orders as $order) {
            if (! $order instanceof \WC_Order) {
                continue;
            }

            foreach (PaymentStore::attention($order) as $item) {
                $items[] = [$order, 'error', Labels::attention($item['reason'])];
            }

            if ($order->get_meta(PaymentStore::REFUND_PENDING) !== '') {
                $items[] = [$order, 'warning', __('A refund request got no answer. Check it in the LiqPay account.', 'vitaliihura-checkout-for-liqpay')];
            }
        }
        ?>
        <section class="fluko-admin__card">
            <h2 class="fluko-admin__card-title">
                <?php esc_html_e('Needs attention', 'vitaliihura-checkout-for-liqpay'); ?>
                <?php if ($total > 0) : ?>
                    <span class="fluko-badge fluko-badge--error"><?php echo esc_html(number_format_i18n($total)); ?></span>
                <?php endif; ?>
            </h2>
            <p class="fluko-admin__hint"><?php esc_html_e('Orders the plugin could not settle on its own.', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <?php if ($items === []) : ?>
                <ul class="fluko-checks">
                    <li><strong><?php esc_html_e('Nothing needs attention', 'vitaliihura-checkout-for-liqpay'); ?></strong></li>
                </ul>
            <?php else : ?>
                <div class="fluko-scroll" data-fluko-fit tabindex="0" role="region" aria-label="<?php esc_attr_e('Orders that need attention', 'vitaliihura-checkout-for-liqpay'); ?>">
                    <ul class="fluko-checks">
                        <?php foreach ($items as [$order, $state, $text]) : ?>
                            <li data-state="<?php echo esc_attr($state); ?>">
                                <strong><a href="<?php echo esc_url($order->get_edit_order_url()); ?>">
                                    <?php
                                    /* translators: %s: order number. */
                                    echo esc_html(sprintf(__('Order #%s', 'vitaliihura-checkout-for-liqpay'), $order->get_order_number()));
                            ?>
                                </a></strong>
                                <span class="fluko-checks__detail"><?php echo esc_html($text); ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <p class="fluko-admin__more">
                    <?php if ($total > count($orders)) : ?>
                        <?php
                        /* translators: 1: number of orders shown, 2: number of all such orders. */
                        echo esc_html(sprintf(__('%1$d of %2$s shown.', 'vitaliihura-checkout-for-liqpay'), count($orders), number_format_i18n($total)));
                        ?>
                    <?php endif; ?>
                    <a href="<?php echo esc_url(OrdersFilter::url(OrdersFilter::ATTENTION)); ?>"><?php esc_html_e('Open them in the orders list', 'vitaliihura-checkout-for-liqpay'); ?></a>
                </p>
            <?php endif; ?>
        </section>
        <?php
    }

    private function item(string $state, string $title, string $detail, string $url = '', string $action = ''): void
    {
        ?>
        <li data-state="<?php echo esc_attr($state); ?>">
            <strong><?php echo esc_html($title); ?></strong>
            <span class="fluko-checks__detail"><?php echo esc_html($detail); ?></span>
            <?php if ($url !== '') : ?>
                <a class="fluko-btn fluko-btn--ink fluko-btn--sm fluko-checks__action" href="<?php echo esc_url($url); ?>"><?php echo esc_html($action); ?></a>
            <?php endif; ?>
        </li>
        <?php
    }

    private static function short(string $key): string
    {
        return strlen($key) > 16 ? substr($key, 0, 10) . '...' . substr($key, -4) : $key;
    }

    /**
     * First name and the first letter of the last name: enough to tell orders
     * apart on the overview without listing full names.
     */
    private static function buyer(\WC_Order $order): string
    {
        $last = $order->get_billing_last_name();

        return trim($order->get_billing_first_name() . ' ' . ($last !== '' ? mb_substr($last, 0, 1) . '.' : ''));
    }
}
