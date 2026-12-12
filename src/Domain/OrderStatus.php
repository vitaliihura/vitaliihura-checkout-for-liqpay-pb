<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * The part of a WooCommerce order status the payment rules care about.
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Failed = 'failed';
    case OnHold = 'on_hold';
    /** Processing or Completed. */
    case Paid = 'paid';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';
    /** Any custom status. Treated like Paid: the plugin never moves it back. */
    case Other = 'other';

    public static function fromWooCommerce(string $status): self
    {
        return match (str_starts_with($status, 'wc-') ? substr($status, 3) : $status) {
            'pending', 'checkout-draft' => self::Pending,
            'failed' => self::Failed,
            'on-hold' => self::OnHold,
            'processing', 'completed' => self::Paid,
            'refunded' => self::Refunded,
            'cancelled' => self::Cancelled,
            default => self::Other,
        };
    }

    public function isPaidOrLater(): bool
    {
        return in_array($this, [self::Paid, self::Refunded, self::Other], true);
    }
}
