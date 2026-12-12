<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Emails the site admin about a double payment. Runs in Action Scheduler so
 * the callback answers LiqPay without waiting for the mail server.
 */
final class AdminNotifier implements RunsInSafeMode
{
    public function register(): void
    {
        add_action(PaymentApplier::NOTIFY_HOOK, [$this, 'doublePayment'], 10, 2);
    }

    /**
     * @param int|string $orderId
     * @param int|string $paymentId
     */
    public function doublePayment($orderId, $paymentId): void
    {
        $order = wc_get_order((int) $orderId);

        if (! $order instanceof \WC_Order) {
            return;
        }

        $first = (string) $order->get_meta(PaymentStore::PAYMENT_ID);

        if ($first === '') {
            // The order was marked paid by hand before this payment came.
            wp_mail(
                (string) get_option('admin_email'),
                sprintf(
                    /* translators: 1: site name, 2: order number. */
                    __('[%1$s] Order %2$s was paid through LiqPay after it was marked paid', 'vitaliihura-checkout-for-liqpay'),
                    wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
                    $order->get_order_number(),
                ),
                sprintf(
                    /* translators: 1: order number, 2: LiqPay payment ID, 3: order edit link. */
                    __("Order %1\$s was already marked paid without LiqPay when LiqPay payment %2\$s arrived. If the order was paid another way, refund this payment in the LiqPay account or from the order screen.\n\n%3\$s", 'vitaliihura-checkout-for-liqpay'),
                    $order->get_order_number(),
                    (string) $paymentId,
                    $order->get_edit_order_url(),
                ),
            );

            return;
        }

        $subject = sprintf(
            /* translators: 1: site name, 2: order number. */
            __('[%1$s] Order %2$s was paid twice through LiqPay', 'vitaliihura-checkout-for-liqpay'),
            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            $order->get_order_number(),
        );

        $body = sprintf(
            /* translators: 1: order number, 2: first payment ID, 3: second payment ID, 4: order edit link. */
            __("Order %1\$s already had LiqPay payment %2\$s when payment %3\$s arrived. One of them has to be refunded in the LiqPay account or from the order screen.\n\n%4\$s", 'vitaliihura-checkout-for-liqpay'),
            $order->get_order_number(),
            $first,
            (string) $paymentId,
            $order->get_edit_order_url(),
        );

        wp_mail((string) get_option('admin_email'), $subject, $body);
    }
}
