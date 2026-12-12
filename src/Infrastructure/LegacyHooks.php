<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure;

use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\Log\Logger;
use Fluko\LiqPay\Kernel\Module;

defined('ABSPATH') || exit;

/**
 * Filters and actions of version 1.0.1, prefix pglp_. Those with a
 * counterpart keep working for one major cycle through the deprecated hook
 * functions of WordPress. Those without one are reported, so a store whose
 * own code relies on them learns it from the Diagnostics tab. The full list
 * is in docs/hooks.md.
 */
final class LegacyHooks implements Module
{
    public const SINCE = '2.0.0';

    /**
     * Hooks of 1.0.1 this version never runs, with the reason.
     */
    public const REMOVED = [
        'pglp_api_version' => 'Payments are signed with LiqPay API version 7, orders of 1.0.1 keep version 3.',
        'pglp_payment_action' => 'Payments are always taken at once, a blocked amount (hold) is not supported.',
    ];

    /** One report a day is enough for a hook that stays in a theme. */
    private const REPORTED = 'fluko_liqpay_legacy_hooks_reported';

    /**
     * Status groups of 1.0.1, passed to its actions. A status missing here
     * was unknown to 1.0.1 too.
     */
    private const GROUPS = [
        'success' => 'paid', 'sandbox' => 'paid', 'wait_compensation' => 'paid', 'wait_lc' => 'paid',
        'hold_wait' => 'held',
        'wait_secure' => 'review', 'wait_accept' => 'review',
        'wait_reserve' => 'reserved',
        '3ds_verify' => 'pending', 'captcha_verify' => 'pending', 'cash_wait' => 'pending',
        'cvv_verify' => 'pending', 'invoice_wait' => 'pending', 'ivr_verify' => 'pending',
        'mp_verify' => 'pending', 'otp_verify' => 'pending', 'p24_verify' => 'pending',
        'password_verify' => 'pending', 'phone_verify' => 'pending', 'pin_verify' => 'pending',
        'prepared' => 'pending', 'processing' => 'pending', 'senderapp_verify' => 'pending',
        'wait_card' => 'pending', 'wait_qr' => 'pending', 'wait_sender' => 'pending',
        'error' => 'failed', 'failure' => 'failed', 'try_again' => 'failed', 'expired' => 'failed',
        'reversed' => 'reversed',
        'subscribed' => 'subscription', 'unsubscribed' => 'subscription',
    ];

    public function __construct(private readonly Logger $logger) {}

    public function register(): void
    {
        // Themes add their hooks after plugins_loaded, all are in place here.
        add_action('wp_loaded', [$this, 'reportRemoved']);
    }

    public function reportRemoved(): void
    {
        $hooked = array_values(array_filter(
            array_keys(self::REMOVED),
            static fn(string $hook): bool => has_filter($hook) !== false,
        ));

        if ($hooked === []) {
            return;
        }

        foreach ($hooked as $hook) {
            _deprecated_hook(esc_html($hook), esc_html(self::SINCE), '', esc_html(self::REMOVED[$hook]));
        }

        // The log entry is written from the dashboard only: the storefront
        // stays free of the transient query on every page.
        if (! is_admin() || get_transient(self::REPORTED) !== false) {
            return;
        }

        set_transient(self::REPORTED, 1, DAY_IN_SECONDS);
        $this->logger->warning('Hooks of version 1.0.1 are in use but no longer run.', [
            'event' => 'legacy_hooks', 'hook' => implode(', ', $hooked),
        ]);
    }

    /**
     * Split rules and the info field of 1.0.1. Both are plain checkout
     * parameters now, set through fluko_liqpay_checkout_params.
     *
     * @param array<string, int|string> $params
     *
     * @return array<string, int|string>
     */
    public static function checkoutParams(array $params, \WC_Order $order, Gateway $gateway): array
    {
        $split = apply_filters_deprecated('pglp_split_rules', [[], $order, $gateway], self::SINCE, 'fluko_liqpay_checkout_params');

        if (is_array($split) && $split !== []) {
            $json = wp_json_encode(array_values($split), JSON_UNESCAPED_UNICODE);

            if (is_string($json)) {
                $params['split_rules'] = $json;
            }
        }

        $info = apply_filters_deprecated('pglp_payment_info', ['', $order, $gateway], self::SINCE, 'fluko_liqpay_checkout_params');
        $info = is_scalar($info) ? (string) $info : wp_json_encode($info, JSON_UNESCAPED_UNICODE);

        if (is_string($info) && $info !== '' && $info !== '[]') {
            $params['info'] = $info;
        }

        return $params;
    }

    /**
     * The fields of a LiqPay answer the status actions receive. Buyer data,
     * such as the name, email and IP address, is left out on purpose.
     *
     * @return array<string, int|string>
     */
    public static function payload(Notification $event): array
    {
        return array_filter([
            'order_id' => $event->reference,
            'status' => $event->rawStatus,
            'payment_id' => $event->paymentId,
            'amount' => $event->amount,
            'currency' => $event->currency,
            'refund_amount' => $event->refundAmount,
            'public_key' => $event->publicKey,
            'version' => $event->version?->value,
            'err_code' => $event->errorCode,
            'err_description' => $event->errorDescription,
            'paytype' => $event->details->paytype,
            'sender_card_mask2' => $event->details->cardMask,
            'sender_card_type' => $event->details->cardType,
            'sender_card_bank' => $event->details->cardBank,
            'receiver_commission' => $event->details->commission,
        ], static fn($value): bool => $value !== null && $value !== '');
    }

    /**
     * The status group 1.0.1 would have passed to its actions.
     */
    public static function group(string $rawStatus): string
    {
        return self::GROUPS[$rawStatus] ?? 'unknown';
    }
}
