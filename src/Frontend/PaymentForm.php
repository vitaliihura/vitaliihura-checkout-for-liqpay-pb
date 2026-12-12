<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Infrastructure\LiqPay\Client;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\WooCommerce\CheckoutBuilder;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * The order-pay step after process_payment(): a form that posts the signed
 * payment to LiqPay, sent by a script, with a button for when the script
 * does not run.
 */
final class PaymentForm
{
    public const SCRIPT = 'fluko-liqpay-order-pay';

    public function __construct(
        private readonly TemplateLoader $templates,
        private readonly CheckoutBuilder $builder,
        private readonly Credentials $credentials,
        private readonly Logger $logger,
    ) {}

    /**
     * @param int|string $orderId
     */
    public function render($orderId, Gateway $gateway): void
    {
        $order = wc_get_order($orderId);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the order key is the access check, as on the WooCommerce order-pay page.
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';

        if (! $order instanceof \WC_Order || ! $order->key_is_valid($key) || ! $order->needs_payment()) {
            return;
        }

        // The store switched between test and live mode after this attempt was
        // created. Its form would go to the old mode, so the buyer starts again
        // and process_payment() creates an attempt in the current mode.
        if ($gateway->enabled !== 'yes') {
            $this->unavailable($order);

            return;
        }

        if (PaymentStore::mode($order) !== $gateway->mode()) {
            $this->unavailable($order, __('The payment settings of the store have changed. Please start the payment again.', 'vitaliihura-checkout-for-liqpay'));

            return;
        }

        $keys = $this->credentials->pair(PaymentStore::mode($order));

        if ($keys === null || PaymentStore::ownRef($order) === '') {
            $this->unavailable($order);

            return;
        }

        try {
            $signed = $this->builder->build($order, $gateway, $keys);
        } catch (DomainException) {
            $this->logger->warning('LiqPay payment form could not be built.', ['event' => 'checkout_form', 'order_id' => $order->get_id()]);
            $this->unavailable($order);

            return;
        }

        wp_register_script(self::SCRIPT, false, [], \Fluko\LiqPay\VERSION, ['in_footer' => true]);
        wp_enqueue_script(self::SCRIPT);
        wp_add_inline_script(self::SCRIPT, 'document.getElementById("fluko-liqpay-form")?.submit();');

        $html = $this->templates->render('order-pay/redirect', [
            'action' => Client::CHECKOUT,
            'data' => $signed['data'],
            'signature' => $signed['signature'],
            'order' => $order,
        ]);

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes its own output.
        echo $html;
    }

    private function unavailable(\WC_Order $order, string $message = ''): void
    {
        $message = $message !== '' ? $message : __('LiqPay is not available right now. Please choose another payment method.', 'vitaliihura-checkout-for-liqpay');
        echo '<p class="woocommerce-error">' . esc_html($message) . '</p>';
        echo '<p><a class="button" href="' . esc_url($order->get_checkout_payment_url()) . '">' . esc_html__('Back to payment options', 'vitaliihura-checkout-for-liqpay') . '</a></p>';
    }
}
