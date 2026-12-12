<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

defined('ABSPATH') || exit;

enum HandleResult
{
    case Processed;
    case Duplicate;
    case OrderNotFound;
    case Rejected;
}
