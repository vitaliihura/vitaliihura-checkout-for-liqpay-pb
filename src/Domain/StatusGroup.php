<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * What a LiqPay status means for a WooCommerce order.
 */
enum StatusGroup: string
{
    /** Money taken, the order may be paid. */
    case Paid = 'paid';
    /** The attempt failed. */
    case Failed = 'failed';
    /** Money taken or under review, the order waits for LiqPay or the admin. */
    case OnHold = 'on_hold';
    /** Still in progress, the order stays in Pending payment. */
    case Pending = 'pending';
    /** The payment was refunded. */
    case Reversed = 'reversed';
    /** Worth a note, no change to the order. */
    case NoteOnly = 'note_only';
    /** A status this version does not know. */
    case Unknown = 'unknown';
}
