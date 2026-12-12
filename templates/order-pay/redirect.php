<?php
/**
 * The form that takes the buyer to the LiqPay payment page.
 *
 * A theme can override it by copying it to
 * vitaliihura-checkout-for-liqpay/order-pay/redirect.php.
 *
 * @version 2.0.0
 *
 * @var string    $action    LiqPay checkout address.
 * @var string    $data      Signed payment data.
 * @var string    $signature Signature of the data.
 * @var \WC_Order $order     Order being paid.
 *
 * @package Fluko\LiqPay
 */

defined('ABSPATH') || exit;
?>
<form id="fluko-liqpay-form" class="fluko-liqpay-redirect" method="post" action="<?php echo esc_url($action); ?>" accept-charset="utf-8">
    <input type="hidden" name="data" value="<?php echo esc_attr($data); ?>">
    <input type="hidden" name="signature" value="<?php echo esc_attr($signature); ?>">
    <p><?php esc_html_e('Taking you to the LiqPay payment page...', 'vitaliihura-checkout-for-liqpay'); ?></p>
    <p><button type="submit" class="button alt"><?php esc_html_e('Go to payment', 'vitaliihura-checkout-for-liqpay'); ?></button></p>
</form>
