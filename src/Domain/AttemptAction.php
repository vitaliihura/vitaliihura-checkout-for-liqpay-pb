<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * What process_payment() does with the current reference before sending the
 * buyer to LiqPay again (liqpay-api.md, section 9.3).
 */
enum AttemptAction: string
{
    /** No payment attempt under the reference yet: send it again. */
    case Reuse = 'reuse';
    /** The reference is spent: issue `<order_id>-<n+1>`. */
    case NewAttempt = 'new_attempt';
    /** LiqPay already took the money: complete the order, no new payment. */
    case CompleteOrder = 'complete_order';
    /** A payment is in progress or under review: tell the buyer, no new payment. */
    case InProgress = 'in_progress';
}
