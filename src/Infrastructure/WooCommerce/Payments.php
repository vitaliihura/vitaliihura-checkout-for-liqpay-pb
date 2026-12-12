<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Fluko\LiqPay\Frontend\PaymentForm;
use Fluko\LiqPay\Frontend\ReturnPage;
use Fluko\LiqPay\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Connects the gateway to WooCommerce: the payment method list, the
 * order-pay step, the order received page and the checkout block.
 */
final class Payments implements Module
{
    /**
     * @param \Closure(): Gateway $gateway Built on first use, after WooCommerce loaded its gateways.
     */
    public function __construct(
        private readonly \Closure $gateway,
        private readonly PaymentForm $form,
        private readonly ReturnPage $returnPage,
        private readonly \Closure $blocks,
    ) {}

    public function register(): void
    {
        add_filter('woocommerce_payment_gateways', [$this, 'addGateway']);
        add_action('woocommerce_receipt_' . Gateway::ID, [$this, 'renderForm']);
        add_action('woocommerce_thankyou_' . Gateway::ID, [$this->returnPage, 'render']);
        // Both the classic and the block order received page pass the order to these.
        add_filter('woocommerce_thankyou_order_failed_text', [$this->returnPage, 'failedText'], 10, 2);
        add_filter('woocommerce_thankyou_order_received_title', [$this->returnPage, 'failedTitle'], 10, 2);
        add_action('woocommerce_blocks_payment_method_type_registration', [$this, 'registerBlocks']);
    }

    /**
     * @param mixed $gateways
     * @return array<int|string, mixed>
     */
    public function addGateway($gateways): array
    {
        $gateways = is_array($gateways) ? $gateways : [];
        $gateways[] = ($this->gateway)();

        return $gateways;
    }

    /**
     * @param int|string $orderId
     */
    public function renderForm($orderId): void
    {
        $this->form->render($orderId, ($this->gateway)());
    }

    /**
     * @param mixed $registry
     */
    public function registerBlocks($registry): void
    {
        if ($registry instanceof PaymentMethodRegistry) {
            $registry->register(($this->blocks)());
        }
    }
}
