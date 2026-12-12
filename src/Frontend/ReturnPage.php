<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;

defined('ABSPATH') || exit;

/**
 * The order received page LiqPay sends the buyer back to. It never changes
 * the order: only the callback and the status check do. While the order is
 * still Pending payment it says the payment is being processed. The same
 * goes for a Failed order the buyer is paying again: WooCommerce would say
 * the payment was declined, though the new attempt has no answer yet.
 */
final class ReturnPage
{
    public function __construct(private readonly TemplateLoader $templates) {}

    /**
     * @param int|string $orderId
     */
    public function render($orderId): void
    {
        $order = wc_get_order($orderId);

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the access check, as on the WooCommerce order received page.
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

        if (! $order instanceof \WC_Order || ! $order->key_is_valid($key)) {
            return;
        }

        $retry = PaymentStore::awaitsNewAttempt($order);

        if (! $order->has_status('pending') && ! $retry) {
            return;
        }

        /**
         * Fires when the buyer is back from LiqPay and the order still waits
         * for the payment: Pending payment, or Failed with a newer attempt.
         * The status check hooks in here.
         *
         * @since 2.0.0
         *
         * @param \WC_Order $order The order.
         */
        do_action('fluko_liqpay_return_pending', $order);

        // A Failed order shows the same words in place of the declined message.
        if ($retry) {
            return;
        }

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its own output.
        echo $this->templates->render('order-received/pending', ['order' => $order]);
    }

    /**
     * @param mixed $text
     * @param mixed $order
     * @return mixed
     */
    public function failedText($text, $order)
    {
        return $this->retrying($order) ? self::pendingText() : $text;
    }

    /**
     * @param mixed $title
     * @param mixed $order
     * @return mixed
     */
    public function failedTitle($title, $order)
    {
        return $this->retrying($order) ? __('Payment in progress', 'vitaliihura-checkout-for-liqpay') : $title;
    }

    public static function pendingText(): string
    {
        return __('LiqPay is still processing the payment. This usually takes under a minute. You will get an email once the payment is confirmed, or refresh this page a little later.', 'vitaliihura-checkout-for-liqpay');
    }

    /**
     * @param mixed $order
     */
    private function retrying($order): bool
    {
        return $order instanceof \WC_Order && $order->get_payment_method() === Gateway::ID && PaymentStore::awaitsNewAttempt($order);
    }
}
