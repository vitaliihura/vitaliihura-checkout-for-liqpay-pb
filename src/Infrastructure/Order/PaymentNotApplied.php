<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

defined('ABSPATH') || exit;

/**
 * The event could not be recorded, or the order did not take it. Nothing is
 * marked as done: the callback answers 500 so LiqPay delivers the event again,
 * and the status poller retries on its next run.
 */
final class PaymentNotApplied extends \RuntimeException {}
