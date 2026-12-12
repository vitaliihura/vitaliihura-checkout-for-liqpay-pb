<?php
/**
 * The LiqPay method content at checkout: the description, the test mode
 * note and the optional Fluko credit line. The Checkout block builds the same markup in checkout-block.js.
 *
 * A theme can override it by copying it to
 * vitaliihura-checkout-for-liqpay/checkout/method.php.
 *
 * @version 2.0.0
 *
 * @var string $description Method description, plain text.
 * @var string $style       theme, brand or none.
 * @var bool   $test        Whether test mode is on.
 * @var bool   $credit      Whether the store owner turned on the Fluko credit line.
 * @var string $creditUrl   The author's site, linked from the name in the credit line.
 *
 * @package Fluko\LiqPay
 */

defined('ABSPATH') || exit;

// A new tab keeps the checkout open; nofollow, as for any link a plugin prints on many sites.
$fluko_liqpay_author = sprintf('<a href="%s" target="_blank" rel="noopener nofollow">%s</a>', esc_url($creditUrl ?? ''), esc_html('Vitalii Hura'));
?>
<div class="fluko-liqpay-method" data-fluko-style="<?php echo esc_attr($style); ?>">
    <p class="fluko-liqpay-method__text"<?php echo $description === '' ? ' hidden' : ''; ?>>
        <svg class="fluko-liqpay-method__icon" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 1a3.5 3.5 0 0 0-3.5 3.5V6H4a1.5 1.5 0 0 0-1.5 1.5v6A1.5 1.5 0 0 0 4 15h8a1.5 1.5 0 0 0 1.5-1.5v-6A1.5 1.5 0 0 0 12 6h-.5V4.5A3.5 3.5 0 0 0 8 1Zm2 5H6V4.5a2 2 0 1 1 4 0V6Z"/></svg>
        <span class="fluko-liqpay-method__description"><?php echo esc_html($description); ?></span>
    </p>
    <p class="fluko-liqpay-method__test"<?php echo $test ? '' : ' hidden'; ?>>
        <span class="fluko-liqpay-method__badge"><?php esc_html_e('Test mode', 'vitaliihura-checkout-for-liqpay'); ?></span>
        <span><?php esc_html_e('No money is taken.', 'vitaliihura-checkout-for-liqpay'); ?></span>
    </p>
    <p class="fluko-liqpay-method__credit"<?php echo empty($credit) ? ' hidden' : ''; ?>><?php /* translators: %s: the author's name, linked to the author's site. */ echo wp_kses(sprintf(esc_html__('Fluko payments by %s', 'vitaliihura-checkout-for-liqpay'), $fluko_liqpay_author), ['a' => ['href' => true, 'target' => true, 'rel' => true]]); ?></p>
</div>
