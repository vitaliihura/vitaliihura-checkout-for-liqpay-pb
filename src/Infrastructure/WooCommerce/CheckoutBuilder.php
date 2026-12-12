<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

use Fluko\LiqPay\Infrastructure\Languages;
use Fluko\LiqPay\Infrastructure\LegacyHooks;
use Fluko\LiqPay\Infrastructure\Order\LockBusy;
use Fluko\LiqPay\Infrastructure\Order\OrderLock;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Domain\CheckoutRequest;
use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Money;
use Fluko\LiqPay\Domain\PaymentRef;
use Fluko\LiqPay\Domain\Signature;

defined('ABSPATH') || exit;

/**
 * Turns an order and the gateway settings into the signed `data` and
 * `signature` pair the LiqPay checkout page expects.
 */
final class CheckoutBuilder
{
    public const CALLBACK_ROUTE = 'fluko-liqpay/v1/callback';
    /** Kept between the end of the link and the hold stock cancellation, for a payment still in 3-D Secure. */
    private const HOLD_MARGIN = 3 * MINUTE_IN_SECONDS;
    /** With less time than this left before the cancellation, the hold starts again. */
    private const MIN_PAY_TIME = 10 * MINUTE_IN_SECONDS;

    public function __construct(private readonly OrderLock $lock) {}

    /**
     * May save the order: see holdDeadline().
     *
     * @return array{data: string, signature: string}
     */
    public function build(\WC_Order $order, Gateway $gateway, KeyPair $keys): array
    {
        $reference = PaymentRef::restore(PaymentStore::ownRef($order), $order->get_id(), PaymentStore::attempt($order));

        $request = new CheckoutRequest(
            $keys->publicKey,
            $reference,
            Money::fromDecimal((string) $order->get_total('edit'), $order->get_currency(), wc_get_price_decimals()),
            $this->purpose($order, $gateway),
            $this->language($order, $gateway),
            $gateway->get_return_url($order),
            self::callbackUrl(),
            $this->expiry($order, $gateway),
            [],
            $this->extras($order, $gateway),
        );

        $params = LegacyHooks::checkoutParams($request->toParams(), $order, $gateway);

        /**
         * Filters the parameters signed and sent to the LiqPay checkout page.
         *
         * @since 2.0.0
         *
         * @param array<string, int|string> $params Checkout parameters.
         * @param \WC_Order                 $order  Order being paid.
         */
        $filtered = apply_filters('fluko_liqpay_checkout_params', $params, $order);
        $filtered = apply_filters_deprecated('pglp_checkout_params', [$filtered, $order, $gateway], '2.0.0', 'fluko_liqpay_checkout_params');

        if (is_array($filtered)) {
            // The amount, currency, reference and key are not open to filters.
            $params = array_merge($filtered, array_intersect_key($params, array_flip(['version', 'public_key', 'action', 'amount', 'currency', 'order_id'])));
        }

        $data = Signature::encode($params);

        return ['data' => $data, 'signature' => Signature::sign($data, $keys->privateKey)];
    }

    public static function callbackUrl(): string
    {
        /**
         * Filters the address LiqPay posts payment results to. A test stand behind
         * a tunnel points it to the public address.
         *
         * @since 2.0.0
         *
         * @param string $url REST URL of the callback route.
         */
        $url = apply_filters('fluko_liqpay_callback_url', rest_url(self::CALLBACK_ROUTE));
        $url = apply_filters_deprecated('pglp_callback_url', [$url], '2.0.0', 'fluko_liqpay_callback_url');

        return is_string($url) ? $url : rest_url(self::CALLBACK_ROUTE);
    }

    private function purpose(\WC_Order $order, Gateway $gateway): string
    {
        $template = trim($gateway->localized('description_template', $order));

        if ($template === '') {
            /* translators: %s: order number. */
            $template = sprintf(__('Payment for order %s', 'vitaliihura-checkout-for-liqpay'), '{order_number}');
        }

        return strtr($template, [
            '{order_number}' => (string) $order->get_order_number(),
            '{order_id}' => (string) $order->get_id(),
            '{site_title}' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
            '{total}' => (string) $order->get_total('edit'),
            '{currency}' => $order->get_currency(),
        ]);
    }

    private function language(\WC_Order $order, Gateway $gateway): string
    {
        $setting = (string) $gateway->get_option('language', 'auto');

        if (in_array($setting, CheckoutRequest::LANGUAGES, true)) {
            return $setting;
        }

        return str_starts_with(Languages::current($order), 'uk') ? 'uk' : 'en';
    }

    /**
     * The earlier of the plugin's own link lifetime and the hold stock
     * deadline, so a buyer cannot pay an order the shop has cancelled.
     */
    private function expiry(\WC_Order $order, Gateway $gateway): ?\DateTimeImmutable
    {
        $deadlines = [];
        $own = (int) $gateway->get_option('expiry_minutes', '0');

        if ($own > 0) {
            $deadlines[] = time() + $own * MINUTE_IN_SECONDS;
        }

        $hold = $this->holdDeadline($order);

        if ($hold !== null) {
            $deadlines[] = $hold;
        }

        return $deadlines === [] ? null : new \DateTimeImmutable('@' . min($deadlines));
    }

    /**
     * WooCommerce cancels an unpaid order once it has not changed for the
     * hold stock time, so the link ends a little before that moment. A buyer
     * who comes back to the payment page late has too little time left: the
     * hold starts again, as sending the checkout form does. Null when
     * WooCommerce does not cancel unpaid orders.
     */
    private function holdDeadline(\WC_Order $order): ?int
    {
        $hold = (int) get_option('woocommerce_hold_stock_minutes', '60') * MINUTE_IN_SECONDS;

        if ($hold <= 0 || get_option('woocommerce_manage_stock') !== 'yes') {
            return null;
        }

        $margin = min(self::HOLD_MARGIN, intdiv($hold, 4));
        $changed = $order->get_date_modified('edit')?->getTimestamp() ?? time();

        if ($changed + $hold - $margin < time() + self::MIN_PAY_TIME && $this->restartHold($order->get_id())) {
            $changed = time();
        }

        return $changed + $hold - $margin;
    }

    /**
     * Saves a fresh copy under the order lock: with orders in the posts
     * table, a new modified date also writes the status, and the copy read
     * at the start of the request may be older than a payment that has just
     * arrived. Only an order still waiting for payment is touched.
     */
    private function restartHold(int $orderId): bool
    {
        try {
            return $this->lock->run($orderId, static function () use ($orderId): bool {
                $order = OrderLock::fresh($orderId);

                if ($order === null || ! $order->has_status('pending')) {
                    return false;
                }

                $order->set_date_modified(time());
                $order->save();

                return true;
            });
        } catch (LockBusy) {
            // A callback is changing the order right now; the link keeps the time it has.
            return false;
        }
    }

    /**
     * @return array<string, string>
     */
    private function extras(\WC_Order $order, Gateway $gateway): array
    {
        $extras = [];

        if ($gateway->get_option('send_customer_details', 'no') === 'yes') {
            $extras += [
                'sender_first_name' => $order->get_billing_first_name(),
                'sender_last_name' => $order->get_billing_last_name(),
                'sender_address' => trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2()),
                'sender_city' => $order->get_billing_city(),
                'sender_postal_code' => $order->get_billing_postcode(),
                'sender_country_code' => Countries::numeric($order->get_billing_country()),
            ];
        }

        if ($gateway->get_option('send_product_details', 'no') === 'yes') {
            $names = [];

            foreach ($order->get_items() as $item) {
                $names[] = $item->get_name();
            }

            $extras += [
                'product_name' => implode(', ', $names),
                'product_description' => implode(', ', $names),
                'product_url' => $order->get_view_order_url(),
            ];
        }

        return $extras;
    }
}
