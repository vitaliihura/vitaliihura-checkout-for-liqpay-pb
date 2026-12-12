<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Infrastructure\Languages;
use Fluko\LiqPay\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Puts the language of the checkout page into the classic checkout and
 * order-pay forms, so the order keeps the buyer's language even when the
 * multilingual plugin does not know it in the AJAX checkout request. The
 * Checkout block sends the same value from checkout-block.js.
 */
final class CheckoutLanguage implements Module
{
    public function register(): void
    {
        add_action('woocommerce_checkout_before_customer_details', [$this, 'field']);
        add_action('woocommerce_pay_order_before_submit', [$this, 'field']);
    }

    public function field(): void
    {
        if (count(Languages::all()) < 2) {
            return;
        }

        printf('<input type="hidden" name="%s" value="%s">', esc_attr(Languages::FIELD), esc_attr(determine_locale()));
    }
}
