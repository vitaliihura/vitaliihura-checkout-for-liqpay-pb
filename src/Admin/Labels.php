<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

defined('ABSPATH') || exit;

/**
 * Words and badge tones the admin screens share for orders, LiqPay
 * statuses, payment methods and cards.
 */
final class Labels
{
    /**
     * @return array{0: string, 1: string} Badge modifier and text.
     */
    public static function order(\WC_Order $order): array
    {
        $refunded = (float) $order->get_total_refunded();

        return match ($order->get_status()) {
            'processing', 'completed' => ['ok', $refunded > 0
                /* translators: %s: refunded amount with currency. */
                ? sprintf(__('Paid, refund %s', 'vitaliihura-checkout-for-liqpay'), self::money($refunded, $order->get_currency()))
                : __('Paid', 'vitaliihura-checkout-for-liqpay')],
            'refunded' => ['', __('Refunded', 'vitaliihura-checkout-for-liqpay')],
            'pending' => ['warning', __('Waiting for payment', 'vitaliihura-checkout-for-liqpay')],
            'on-hold' => ['error', __('On hold', 'vitaliihura-checkout-for-liqpay')],
            'failed' => ['error', __('Failed', 'vitaliihura-checkout-for-liqpay')],
            'cancelled' => ['', __('Cancelled', 'vitaliihura-checkout-for-liqpay')],
            default => ['', wc_get_order_status_name($order->get_status())],
        };
    }

    /**
     * Badge tone of a raw LiqPay status or a refund result.
     */
    public static function tone(string $status): string
    {
        return match (true) {
            in_array($status, ['success', 'subscribed', 'reversed', 'ok'], true) => 'ok',
            in_array($status, ['failure', 'error', 'no_answer', 'payment_err_status', 'amount_limit'], true) => 'error',
            str_starts_with($status, 'wait') || in_array($status, ['processing', 'hold_wait', 'prepared', 'cash_wait', 'invoice_wait', 'sender_verify', 'receiver_verify'], true) => 'warning',
            default => '',
        };
    }

    public static function source(string $source): string
    {
        return match ($source) {
            'callback' => __('Callback', 'vitaliihura-checkout-for-liqpay'),
            'status_api' => __('Status check', 'vitaliihura-checkout-for-liqpay'),
            'refund' => __('Refund', 'vitaliihura-checkout-for-liqpay'),
            default => __('Event', 'vitaliihura-checkout-for-liqpay'),
        };
    }

    public static function paytype(string $paytype): string
    {
        return match ($paytype) {
            'card' => __('Card', 'vitaliihura-checkout-for-liqpay'),
            'apay' => 'Apple Pay',
            'gpay' => 'Google Pay',
            'privat24' => 'Privat24',
            'qr' => __('QR code', 'vitaliihura-checkout-for-liqpay'),
            '' => '',
            default => ucfirst(str_replace('_', ' ', $paytype)),
        };
    }

    /**
     * LiqPay sends 424242*42; shown as 4242 42** **42 with the card type.
     */
    public static function card(string $mask, string $type): string
    {
        $shown = preg_match('/^(\d{4})(\d{2})\*+(\d{2,4})$/', $mask, $m) === 1 ? $m[1] . ' ' . $m[2] . '** **' . $m[3] : $mask;
        $type = match ($type) {
            'visa' => 'Visa',
            'mc', 'mastercard' => 'Mastercard',
            'prostir' => 'Prostir',
            '' => '',
            default => ucfirst($type),
        };

        return trim($shown . ' ' . $type);
    }

    public static function attention(string $reason): string
    {
        return match ($reason) {
            'double_payment' => __('A second payment came for an order that is already paid. Refund one of the two payments in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'paid_outside_liqpay' => __('The order was marked paid without LiqPay, and LiqPay took a payment as well. If the order was paid another way, refund the LiqPay payment.', 'vitaliihura-checkout-for-liqpay'),
            'amount_mismatch' => __('The paid amount or currency does not match the order. Check the payment before shipping.', 'vitaliihura-checkout-for-liqpay'),
            'paid_after_cancel' => __('The payment came after the order was cancelled. Fulfil the order or refund the payment.', 'vitaliihura-checkout-for-liqpay'),
            'paid_without_payment_id' => __('LiqPay reported a payment without a payment ID. Check it in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'live_payment_on_test_order' => __('A live payment arrived for an order created in test mode. Check it in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            default => __('LiqPay put the order on hold. The order notes say why.', 'vitaliihura-checkout-for-liqpay'),
        };
    }

    public static function money(float|string $amount, string $currency): string
    {
        return number_format((float) $amount, wc_get_price_decimals(), '.', ',') . ' ' . $currency;
    }

    public static function ago(int $time): string
    {
        /* translators: %s: time span such as 5 mins. */
        return sprintf(__('%s ago', 'vitaliihura-checkout-for-liqpay'), human_time_diff($time, time()));
    }

    public static function when(int $time): string
    {
        return wp_date((string) get_option('date_format') . ', ' . (string) get_option('time_format'), $time) ?: '';
    }
}
