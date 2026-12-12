<?php
/**
 * Shown on the order received page while LiqPay has not confirmed the payment yet.
 *
 * A theme can override it by copying it to
 * vitaliihura-checkout-for-liqpay/order-received/pending.php.
 *
 * @version 2.0.0
 *
 * @var \WC_Order $order The order.
 *
 * @package Fluko\LiqPay
 */

defined('ABSPATH') || exit;
?>
<div class="woocommerce-info fluko-liqpay-pending" role="status">
    <?php esc_html_e('LiqPay is still processing the payment. This usually takes under a minute. You will get an email once the payment is confirmed, or refresh this page a little later.', 'vitaliihura-checkout-for-liqpay'); ?>
</div>
