<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Where a payment state came from. Both paths go through the same rules.
 */
enum NotificationSource: string
{
    case Callback = 'callback';
    case StatusApi = 'status_api';
}
