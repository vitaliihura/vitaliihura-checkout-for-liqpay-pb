<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Infrastructure\StatusPoller;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\Admin\AdminUi;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * The LiqPay box on the order screen: the payment, card and commission,
 * refunds, cases that need a person, and a status check button. Works with
 * HPOS and with orders stored as posts.
 */
final class OrderPaymentBox implements RunsInSafeMode
{
    public const BOX_ID = 'fluko-liqpay-payment';
    public const CONFIRM_ACTION = 'fluko_liqpay_refund_checked';
    public const RESOLVE_ACTION = 'fluko_liqpay_attention_resolved';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly AdminUi $adminUi,
    ) {}

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addBox'], 10, 2);
        add_action('admin_post_' . self::CONFIRM_ACTION, [$this, 'confirmRefundChecked']);
        add_action('admin_post_' . self::RESOLVE_ACTION, [$this, 'resolveAttention']);
    }

    /**
     * @param string $screen
     * @param mixed $object Post or order, depending on the order storage.
     */
    public function addBox($screen, $object = null): void
    {
        $orderScreen = function_exists('wc_get_page_screen_id') ? wc_get_page_screen_id('shop-order') : 'shop_order';

        if ($screen !== $orderScreen || $this->order($object) === null) {
            return;
        }

        // At the top of the side column: it answers "was it paid" first.
        add_meta_box(self::BOX_ID, 'LiqPay', [$this, 'render'], $orderScreen, 'side', 'high');
        AdminAssets::enqueue($this->info, $this->adminUi);
    }

    /**
     * @param mixed $object
     */
    public function render($object): void
    {
        $order = $this->order($object);

        if ($order === null) {
            return;
        }

        $details = PaymentStore::details($order);
        $attention = PaymentStore::attention($order);
        $pending = PaymentStore::pendingRefund($order);
        $paid = $order->is_paid() || $order->has_status('refunded');
        $checkedAt = (int) $order->get_meta(PaymentStore::STATUS_AT);
        [$tone, $label] = Labels::order($order);

        if ($this->isDouble($attention)) {
            [$tone, $label] = ['error', __('Paid twice', 'vitaliihura-checkout-for-liqpay')];
        }
        ?>
        <div class="fluko-admin fluko-admin--box">
            <div class="fluko-admin__box-head">
                <span class="fluko-badge<?php echo $tone !== '' ? ' fluko-badge--' . esc_attr($tone) : ''; ?>"><?php echo esc_html($label); ?></span>
                <?php if (PaymentStore::mode($order) === Mode::Test) : ?>
                    <span class="fluko-badge fluko-badge--warning"><?php esc_html_e('Test', 'vitaliihura-checkout-for-liqpay'); ?></span>
                <?php endif; ?>
                <?php if ($pending !== null) : ?>
                    <span class="fluko-badge fluko-badge--warning"><?php esc_html_e('Refund unclear', 'vitaliihura-checkout-for-liqpay'); ?></span>
                <?php endif; ?>
            </div>

            <p class="fluko-admin__box-amount">
                <?php echo esc_html(Labels::money($order->get_total('edit'), $order->get_currency())); ?>
                <small><?php echo esc_html($this->subtitle($order, $paid, $details === null ? '' : $details->paytype)); ?></small>
            </p>

            <?php $this->renderAttention($order, $attention); ?>
            <?php $this->renderPendingRefund($order, $pending); ?>

            <dl class="fluko-facts">
                <?php
                foreach ($this->facts($order, $paid, $attention) as $term => [$value, $mono]) {
                    if ($value === '') {
                        continue;
                    }

                    printf('<dt>%s</dt><dd%s>%s</dd>', esc_html($term), $mono ? ' class="fluko-mono"' : '', esc_html($value));
                }
        ?>
            </dl>

            <?php $this->renderRefunds($order); ?>

            <?php if (PaymentStore::currentRef($order) !== '') : ?>
                <div class="fluko-admin__box-actions">
                    <button type="button" class="fluko-btn <?php echo $paid ? 'fluko-btn--line' : 'fluko-btn--ink'; ?>" data-fluko-liqpay-check="<?php echo esc_attr((string) $order->get_id()); ?>">
                        <?php echo esc_html($paid ? __('Check status in LiqPay', 'vitaliihura-checkout-for-liqpay') : __('Check status now', 'vitaliihura-checkout-for-liqpay')); ?>
                    </button>
                </div>
            <?php endif; ?>

            <p class="fluko-admin__box-foot" role="status" data-fluko-liqpay-result>
                <?php
        if (! $paid && $order->has_status('pending')) {
            esc_html_e('The order is paid automatically when LiqPay confirms it.', 'vitaliihura-checkout-for-liqpay');
        } elseif ($checkedAt > 0) {
            /* translators: %s: time span such as 2 mins ago. */
            echo esc_html(sprintf(__('Status from LiqPay %s', 'vitaliihura-checkout-for-liqpay'), Labels::ago($checkedAt)));
        }
        ?>
            </p>
        </div>
        <?php
    }

    public function confirmRefundChecked(): void
    {
        $order = $this->authorizedOrder(self::CONFIRM_ACTION);
        $pending = PaymentStore::pendingRefund($order);

        if ($pending !== null) {
            $order->delete_meta_data(PaymentStore::REFUND_PENDING);
            $order->add_order_note(sprintf(
                /* translators: 1: refund amount with currency, 2: user name. */
                __('LiqPay: the unanswered refund request for %1$s was checked in the LiqPay account by %2$s. New refunds are allowed again.', 'vitaliihura-checkout-for-liqpay'),
                $pending['amount'] . ' ' . $order->get_currency(),
                wp_get_current_user()->display_name,
            ));
            $order->save();
        }

        wp_safe_redirect($order->get_edit_order_url());
        exit;
    }

    public function resolveAttention(): void
    {
        $order = $this->authorizedOrder(self::RESOLVE_ACTION);

        if (PaymentStore::attention($order) !== []) {
            $order->delete_meta_data(PaymentStore::ATTENTION);
            $order->add_order_note(sprintf(
                /* translators: %s: user name. */
                __('LiqPay: %s marked the payment issue as resolved.', 'vitaliihura-checkout-for-liqpay'),
                wp_get_current_user()->display_name,
            ));
            $order->save();
        }

        wp_safe_redirect($order->get_edit_order_url());
        exit;
    }

    /**
     * @param list<array{reason: string, payment_id: int, amount: string, at: int}> $attention
     */
    private function renderAttention(\WC_Order $order, array $attention): void
    {
        if ($attention === []) {
            return;
        }
        ?>
        <div class="fluko-admin__message fluko-admin__message--error">
            <?php foreach ($attention as $item) : ?>
                <p>
                    <?php
                    echo esc_html(Labels::attention($item['reason']));

                if ($item['amount'] !== '') {
                    echo ' ' . esc_html(sprintf(
                        /* translators: 1: amount with currency, 2: date and time. */
                        __('Payment of %1$s on %2$s.', 'vitaliihura-checkout-for-liqpay'),
                        $item['amount'],
                        Labels::when($item['at']),
                    ));
                }
                ?>
                </p>
            <?php endforeach; ?>
            <a class="fluko-btn fluko-btn--ink" href="<?php echo esc_url($this->actionUrl(self::RESOLVE_ACTION, $order)); ?>"><?php esc_html_e('Mark as resolved', 'vitaliihura-checkout-for-liqpay'); ?></a>
        </div>
        <?php
    }

    /**
     * @param array{amount: string, at: int}|null $pending
     */
    private function renderPendingRefund(\WC_Order $order, ?array $pending): void
    {
        if ($pending === null) {
            return;
        }
        ?>
        <div class="fluko-admin__message fluko-admin__message--warning">
            <p>
                <?php
                echo esc_html(sprintf(
                    /* translators: 1: refund amount with currency, 2: date and time. */
                    __('The refund request for %1$s got no answer from LiqPay on %2$s. It may have gone through.', 'vitaliihura-checkout-for-liqpay'),
                    Labels::money($pending['amount'], $order->get_currency()),
                    Labels::when($pending['at']),
                ));
        ?>
            </p>
            <p><?php esc_html_e('Find the payment in the LiqPay account. New refunds stay blocked until you confirm.', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <a class="fluko-btn fluko-btn--ink" href="<?php echo esc_url($this->actionUrl(self::CONFIRM_ACTION, $order)); ?>"><?php esc_html_e('I checked it in LiqPay', 'vitaliihura-checkout-for-liqpay'); ?></a>
        </div>
        <?php
    }

    private function renderRefunds(\WC_Order $order): void
    {
        $refunds = PaymentStore::refunds($order);

        if ($refunds === []) {
            return;
        }
        ?>
        <div class="fluko-admin__box-section">
            <p class="fluko-admin__box-label"><?php esc_html_e('Refunds', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <ul class="fluko-admin__box-list">
                <?php foreach ($refunds as $refund) : ?>
                    <li>
                        <b>-<?php echo esc_html(Labels::money($refund['amount'], $order->get_currency())); ?></b>
                        <span>
                            <?php
                            echo esc_html(Labels::when($refund['at']) . '. ' . ($refund['wait_amount']
                                ? __('LiqPay pays it out from the next payments.', 'vitaliihura-checkout-for-liqpay')
                                /* translators: %s: LiqPay status. */
                                : sprintf(__('LiqPay status %s.', 'vitaliihura-checkout-for-liqpay'), $refund['status'])));
                    ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php
    }

    /**
     * @param list<array{reason: string, payment_id: int, amount: string, at: int}> $attention
     *
     * @return array<string, array{0: string, 1: bool}> Value and whether it is set in monospace.
     */
    private function facts(\WC_Order $order, bool $paid, array $attention): array
    {
        $details = PaymentStore::details($order);
        $paymentId = PaymentStore::paymentId($order);
        $refs = PaymentStore::refs($order);
        $paidRef = PaymentStore::paidRef($order);
        $second = '';

        foreach ($attention as $item) {
            if ($item['reason'] === 'double_payment' && $item['payment_id'] > 0) {
                $second = (string) $item['payment_id'];
            }

            // The order was paid by hand: the LiqPay payment is the only one the plugin knows.
            if ($item['reason'] === 'paid_outside_liqpay' && $item['payment_id'] > 0 && $paymentId === null) {
                $paymentId = $item['payment_id'];
            }
        }

        $facts = [
            ($second !== '' ? __('First payment', 'vitaliihura-checkout-for-liqpay') : __('Payment ID', 'vitaliihura-checkout-for-liqpay')) => [$paymentId === null ? '' : (string) $paymentId, true],
            __('Second payment', 'vitaliihura-checkout-for-liqpay') => [$second, true],
            __('Attempt', 'vitaliihura-checkout-for-liqpay') => [$paidRef !== '' ? $paidRef : PaymentStore::currentRef($order), true],
            __('All attempts', 'vitaliihura-checkout-for-liqpay') => [count($refs) > 1 ? implode(', ', $refs) : '', true],
        ];

        if (! $paid) {
            $status = (string) $order->get_meta(PaymentStore::STATUS);
            $facts[__('Last status', 'vitaliihura-checkout-for-liqpay')] = [$status !== '' ? $status : __('No payment yet', 'vitaliihura-checkout-for-liqpay'), false];
            $facts[__('Next check', 'vitaliihura-checkout-for-liqpay')] = [$this->nextCheck($order), false];
        }

        $facts[__('Method', 'vitaliihura-checkout-for-liqpay')] = [$paid ? '' : Labels::paytype($details->paytype ?? ''), false];
        $facts[__('Card', 'vitaliihura-checkout-for-liqpay')] = [$details === null ? '' : Labels::card($details->cardMask, $details->cardType), false];
        $facts[__('Bank', 'vitaliihura-checkout-for-liqpay')] = [$details->cardBank ?? '', false];
        $facts[__('Commission', 'vitaliihura-checkout-for-liqpay')] = [$details?->commission === null ? '' : Labels::money($details->commission, $order->get_currency()), false];

        return $facts;
    }

    private function subtitle(\WC_Order $order, bool $paid, string $paytype): string
    {
        $date = $order->get_date_paid() ?? $order->get_date_created();
        $when = $date !== null ? Labels::when($date->getTimestamp()) : '';

        if ($paid) {
            return trim(Labels::paytype($paytype) . ', ' . $when, ', ');
        }

        /* translators: %s: date and time. */
        return sprintf(__('Sent to LiqPay %s', 'vitaliihura-checkout-for-liqpay'), $when);
    }

    private function nextCheck(\WC_Order $order): string
    {
        if (! function_exists('as_next_scheduled_action')) {
            return '';
        }

        $next = as_next_scheduled_action(StatusPoller::HOOK, [$order->get_id()], StatusPoller::GROUP);

        if ($next === true) {
            return __('running now', 'vitaliihura-checkout-for-liqpay');
        }

        /* translators: %s: time span such as 8 mins. */
        return is_int($next) ? sprintf(__('in %s', 'vitaliihura-checkout-for-liqpay'), human_time_diff(time(), max(time(), $next))) : '';
    }

    /**
     * @param list<array{reason: string, payment_id: int, amount: string, at: int}> $attention
     */
    private function isDouble(array $attention): bool
    {
        return array_intersect(['double_payment', 'paid_outside_liqpay'], array_column($attention, 'reason')) !== [];
    }

    private function actionUrl(string $action, \WC_Order $order): string
    {
        return wp_nonce_url(admin_url('admin-post.php?action=' . $action . '&order_id=' . $order->get_id()), $action . '_' . $order->get_id());
    }

    private function authorizedOrder(string $action): \WC_Order
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is checked right below, with the ID in its action.
        $orderId = isset($_GET['order_id']) ? absint($_GET['order_id']) : 0;
        check_admin_referer($action . '_' . $orderId);

        $order = wc_get_order($orderId);

        if (! current_user_can('edit_shop_orders') || ! $order instanceof \WC_Order) {
            wp_die(esc_html__('You are not allowed to change this order.', 'vitaliihura-checkout-for-liqpay'), '', ['response' => 403]);
        }

        return $order;
    }

    /**
     * @param mixed $object
     */
    private function order($object): ?\WC_Order
    {
        $order = $object instanceof \WC_Order ? $object : ($object instanceof \WP_Post ? wc_get_order($object->ID) : null);

        return $order instanceof \WC_Order && $order->get_payment_method() === Gateway::ID ? $order : null;
    }
}
