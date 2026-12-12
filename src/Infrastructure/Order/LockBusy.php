<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

defined('ABSPATH') || exit;

/**
 * Another process is changing the order. The callback answers 503 so LiqPay
 * delivers the event again.
 */
final class LockBusy extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Order is locked by another process.');
    }
}
