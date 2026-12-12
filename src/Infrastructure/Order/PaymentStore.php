<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Domain\Money;
use Fluko\LiqPay\Domain\OrderState;
use Fluko\LiqPay\Domain\OrderStatus;
use Fluko\LiqPay\Domain\PaymentDetails;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;

defined('ABSPATH') || exit;

/**
 * Order meta of the plugin, read and written only through WC_Order, so HPOS
 * and the posts table behave the same (liqpay-api.md, section 9.3).
 */
final class PaymentStore
{
    public const REF = '_fluko_liqpay_ref';
    public const ATTEMPT = '_fluko_liqpay_attempt';
    public const REFS = '_fluko_liqpay_refs';
    public const REF_AMOUNT = '_fluko_liqpay_ref_amount';
    public const PAID_REF = '_fluko_liqpay_paid_ref';
    public const PAYMENT_ID = '_fluko_liqpay_payment_id';
    public const STATUS = '_fluko_liqpay_status';
    public const MODE = '_fluko_liqpay_mode';
    public const API_VERSION = '_fluko_liqpay_api_version';
    public const DETAILS = '_fluko_liqpay_details';
    public const REFUNDS = '_fluko_liqpay_refunds';
    public const REFUND_PENDING = '_fluko_liqpay_refund_pending';
    public const STATUS_AT = '_fluko_liqpay_status_at';
    public const ATTENTION = '_fluko_liqpay_attention';
    /** When the buyer was last sent to LiqPay, as a Unix time. Written by StatusPoller. */
    public const CHECKS_FROM = '_fluko_liqpay_checks_from';

    /** Plugin 1.0.1 meta, read only. `_pglp_liqpay_order_id` holds LiqPay's own ID, not the reference. */
    public const LEGACY_REF = '_pglp_reference';
    public const LEGACY_ATTEMPT = '_pglp_attempt';
    public const LEGACY_PAYMENT_ID = '_pglp_payment_id';
    public const LEGACY_SANDBOX = '_pglp_sandbox';

    /**
     * The reference this plugin version created, or '' for orders it never sent.
     */
    public static function ownRef(\WC_Order $order): string
    {
        $ref = $order->get_meta(self::REF);

        return is_string($ref) ? $ref : '';
    }

    /**
     * A Failed order stays Failed while the buyer pays again: WooCommerce
     * lets a failed order be paid, and the plugin does not move it back to
     * Pending payment. The status time is written for the current attempt
     * only, so a newer start means the new attempt has no answer yet.
     */
    public static function awaitsNewAttempt(\WC_Order $order): bool
    {
        if (! $order->has_status('failed')) {
            return false;
        }

        $started = (int) $order->get_meta(self::CHECKS_FROM);

        return $started > 0 && $started > (int) $order->get_meta(self::STATUS_AT);
    }

    public static function currentRef(\WC_Order $order): string
    {
        $ref = $order->get_meta(self::REF);

        if (is_string($ref) && $ref !== '') {
            return $ref;
        }

        $legacy = $order->get_meta(self::LEGACY_REF);

        return is_string($legacy) ? $legacy : '';
    }

    /**
     * The highest attempt number used so far, 1.0.1 attempts included, so a
     * new reference never repeats one LiqPay has already seen.
     */
    public static function attempt(\WC_Order $order): int
    {
        return max(0, (int) $order->get_meta(self::ATTEMPT), (int) $order->get_meta(self::LEGACY_ATTEMPT));
    }

    /**
     * Every reference issued for the order, 1.0.1 ones included.
     *
     * @return list<string>
     */
    public static function refs(\WC_Order $order): array
    {
        $refs = $order->get_meta(self::REFS);
        $refs = is_array($refs) ? array_values(array_filter($refs, 'is_string')) : [];

        return array_values(array_unique(array_merge(self::legacyRefs($order), $refs)));
    }

    /**
     * Plugin 1.0.1 kept only the latest reference and the attempt number. It
     * sent `<prefix><id>` first and `<prefix><id>-<n>` from the second try,
     * so the earlier references follow from those two.
     *
     * @return list<string>
     */
    public static function legacyRefs(\WC_Order $order): array
    {
        $last = $order->get_meta(self::LEGACY_REF);

        if (! is_string($last) || $last === '') {
            return [];
        }

        $attempt = (int) $order->get_meta(self::LEGACY_ATTEMPT);
        $suffix = '-' . $attempt;

        if ($attempt < 2 || ! str_ends_with($last, $suffix)) {
            return [$last];
        }

        $base = substr($last, 0, -strlen($suffix));
        $refs = [$base];

        for ($n = 2; $n <= min($attempt, 50); ++$n) {
            $refs[] = $base . '-' . $n;
        }

        return $refs;
    }

    /**
     * An order paid or started on 1.0.1, signed with API version 3.
     */
    public static function isLegacy(\WC_Order $order): bool
    {
        return $order->get_meta(self::API_VERSION) === '' && self::legacyRefs($order) !== [];
    }

    public static function addRef(\WC_Order $order, string $ref, int $attempt, Money $amount, Mode $mode): void
    {
        $refs = self::refs($order);
        $refs[] = $ref;

        $order->update_meta_data(self::REF, $ref);
        $order->update_meta_data(self::ATTEMPT, (string) $attempt);
        $order->update_meta_data(self::REFS, array_values(array_unique($refs)));
        $order->update_meta_data(self::REF_AMOUNT, $amount->minor . ' ' . $amount->currency);
        $order->update_meta_data(self::MODE, $mode->value);
        $order->update_meta_data(self::API_VERSION, '7');
    }

    public static function refAmountChanged(\WC_Order $order, Money $amount): bool
    {
        return $order->get_meta(self::REF_AMOUNT) !== $amount->minor . ' ' . $amount->currency;
    }

    public static function mode(\WC_Order $order): Mode
    {
        $mode = Mode::tryFrom((string) $order->get_meta(self::MODE));

        if ($mode !== null) {
            return $mode;
        }

        return in_array((string) $order->get_meta(self::LEGACY_SANDBOX), ['1', 'yes', 'true'], true) ? Mode::Test : Mode::Live;
    }

    /**
     * Payment state after a LiqPay event. Written by PaymentApplier, saved
     * together with the status change.
     */
    public static function recordStatus(\WC_Order $order, string $reference, string $status): void
    {
        if ($reference === self::currentRef($order)) {
            $order->update_meta_data(self::STATUS, $status);
            $order->update_meta_data(self::STATUS_AT, (string) time());
        }
    }

    public static function recordPayment(\WC_Order $order, string $reference, int $paymentId, ?PaymentDetails $details = null): void
    {
        $order->update_meta_data(self::PAID_REF, $reference);
        $order->update_meta_data(self::PAYMENT_ID, (string) $paymentId);

        if ($details !== null && ! $details->isEmpty()) {
            $order->update_meta_data(self::DETAILS, $details->toArray());
        }
    }

    public static function details(\WC_Order $order): ?PaymentDetails
    {
        $stored = $order->get_meta(self::DETAILS);

        return is_array($stored) ? PaymentDetails::fromArray($stored) : null;
    }

    /**
     * The reference a refund goes to: the paid attempt, or the 1.0.1 one.
     */
    public static function paidRef(\WC_Order $order): string
    {
        $ref = $order->get_meta(self::PAID_REF);

        if (is_string($ref) && $ref !== '') {
            return $ref;
        }

        return self::isLegacy($order) ? self::currentRef($order) : '';
    }

    public static function paymentId(\WC_Order $order): ?int
    {
        $id = $order->get_meta(self::PAYMENT_ID) ?: $order->get_meta(self::LEGACY_PAYMENT_ID);

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * @return list<array{amount: string, at: int, status: string, wait_amount: bool}>
     */
    public static function refunds(\WC_Order $order): array
    {
        $stored = $order->get_meta(self::REFUNDS);
        $refunds = [];

        foreach (is_array($stored) ? $stored : [] as $refund) {
            if (is_array($refund)) {
                $refunds[] = [
                    'amount' => (string) ($refund['amount'] ?? ''),
                    'at' => (int) ($refund['at'] ?? 0),
                    'status' => (string) ($refund['status'] ?? ''),
                    'wait_amount' => ! empty($refund['wait_amount']),
                ];
            }
        }

        return $refunds;
    }

    public static function addRefund(\WC_Order $order, string $amount, string $status, bool $waitAmount): void
    {
        $refunds = self::refunds($order);
        $refunds[] = ['amount' => $amount, 'at' => time(), 'status' => $status, 'wait_amount' => $waitAmount];
        $order->update_meta_data(self::REFUNDS, $refunds);
    }

    /**
     * Cases a shop manager has to look at: a second payment, a payment that
     * put the order on hold. They stay until someone marks them resolved.
     *
     * @return list<array{reason: string, payment_id: int, amount: string, at: int}>
     */
    public static function attention(\WC_Order $order): array
    {
        $stored = $order->get_meta(self::ATTENTION);
        $items = [];

        foreach (is_array($stored) ? $stored : [] as $item) {
            if (is_array($item) && isset($item['reason'])) {
                $items[] = [
                    'reason' => (string) $item['reason'],
                    'payment_id' => (int) ($item['payment_id'] ?? 0),
                    'amount' => (string) ($item['amount'] ?? ''),
                    'at' => (int) ($item['at'] ?? 0),
                ];
            }
        }

        return $items;
    }

    public static function addAttention(\WC_Order $order, string $reason, ?int $paymentId, string $amount): void
    {
        $items = self::attention($order);
        $items[] = ['reason' => $reason, 'payment_id' => (int) $paymentId, 'amount' => $amount, 'at' => time()];
        $order->update_meta_data(self::ATTENTION, array_slice($items, -10));
    }

    /**
     * A refund request that got no answer. Until the shop owner checks it in
     * the LiqPay account, new refunds are refused so money is not sent twice.
     *
     * @return array{amount: string, at: int}|null
     */
    public static function pendingRefund(\WC_Order $order): ?array
    {
        $pending = $order->get_meta(self::REFUND_PENDING);

        return is_array($pending) && isset($pending['amount'], $pending['at']) ? ['amount' => (string) $pending['amount'], 'at' => (int) $pending['at']] : null;
    }

    public static function state(\WC_Order $order, int $decimals): OrderState
    {
        $paymentId = self::paymentId($order);

        return new OrderState(
            OrderStatus::fromWooCommerce($order->get_status()),
            Money::fromDecimal((string) $order->get_total('edit'), $order->get_currency(), $decimals),
            self::currentRef($order),
            self::refs($order),
            self::mode($order) === Mode::Test,
            $paymentId,
            self::storeLive(),
        );
    }

    /**
     * The mode the gateway works in now, read from its settings like Gateway::mode().
     */
    public static function storeLive(): bool
    {
        $settings = get_option(Credentials::SETTINGS_OPTION, []);

        return ! is_array($settings) || ($settings['test_mode'] ?? 'no') !== 'yes';
    }
}
