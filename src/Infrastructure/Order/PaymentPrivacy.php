<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * The plugin's part of the WooCommerce personal data tools. The masked card
 * and the issuing bank stored with an order go into the order export and are
 * erased with the order's personal data. Payment IDs stay: the shop needs
 * them for refunds and accounting, as WooCommerce keeps the transaction ID.
 */
final class PaymentPrivacy implements RunsInSafeMode
{
    private const PROP = 'fluko_liqpay_card';

    public function register(): void
    {
        add_action('woocommerce_privacy_remove_order_personal_data', [$this, 'erase']);
        add_filter('woocommerce_privacy_export_order_personal_data_props', [$this, 'exportProps'], 10, 2);
        add_filter('woocommerce_privacy_export_order_personal_data_prop', [$this, 'exportValue'], 10, 3);
    }

    /**
     * @param mixed $order
     */
    public function erase($order): void
    {
        if ($order instanceof \WC_Order && $order->meta_exists(PaymentStore::DETAILS)) {
            $order->delete_meta_data(PaymentStore::DETAILS);
            $order->save();
        }
    }

    /**
     * @param mixed $props prop => label.
     * @param mixed $order
     *
     * @return mixed
     */
    public function exportProps($props, $order)
    {
        if (! is_array($props) || ! $order instanceof \WC_Order || $this->card($order) === '') {
            return $props;
        }

        $props[self::PROP] = __('Card used with LiqPay', 'vitaliihura-checkout-for-liqpay');

        return $props;
    }

    /**
     * @param mixed  $value
     * @param string $prop
     * @param mixed  $order
     *
     * @return mixed
     */
    public function exportValue($value, $prop, $order)
    {
        return $prop === self::PROP && $order instanceof \WC_Order ? $this->card($order) : $value;
    }

    /**
     * Masked card and bank as one line, for example "4731****8216, PrivatBank".
     */
    private function card(\WC_Order $order): string
    {
        $details = PaymentStore::details($order);

        if ($details === null) {
            return '';
        }

        return implode(', ', array_filter([$details->cardMask, $details->cardBank], static fn(string $part): bool => $part !== ''));
    }
}
