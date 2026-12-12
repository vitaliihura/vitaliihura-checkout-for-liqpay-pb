<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

enum DecisionType: string
{
    /** payment_complete() with the payment ID. */
    case MarkPaid = 'mark_paid';
    /** Failed status with the LiqPay error in a note. */
    case MarkFailed = 'mark_failed';
    /** On-Hold with a note for the admin. */
    case PutOnHold = 'put_on_hold';
    /** Stays as is, the last LiqPay status is stored. */
    case KeepPending = 'keep_pending';
    /** Second successful payment of a paid order: note with both IDs, admin alert. */
    case DoublePayment = 'double_payment';
    /** LiqPay reports a refund of a paid order. */
    case Reversed = 'reversed';
    /** Note only, the order does not change. */
    case NoteOnly = 'note_only';
}
