<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Idempotency key `liqpay:<payment_id>:<status>:<refund_amount>`.
 *
 * LiqPay sends several `success` callbacks for one payment, before and after
 * settlement, with different fields. They share this key, so only the first
 * one changes the order.
 */
final class EventKey
{
    public const MAX_LENGTH = 191;

    public static function forNotification(Notification $notification, int $decimals = 2): ?string
    {
        if ($notification->paymentId === null) {
            return null;
        }

        $refund = '0';

        if ($notification->refundAmount !== null && $notification->currency !== null) {
            $refund = (string) Money::fromDecimal($notification->refundAmount, $notification->currency, $decimals)->minor;
        }

        return substr('liqpay:' . $notification->paymentId . ':' . $notification->rawStatus . ':' . $refund, 0, self::MAX_LENGTH);
    }
}
