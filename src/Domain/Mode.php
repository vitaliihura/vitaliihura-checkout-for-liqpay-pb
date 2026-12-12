<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Which LiqPay key pair a payment uses.
 */
enum Mode: string
{
    case Live = 'live';
    case Test = 'test';
}
