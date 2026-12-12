<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * LiqPay API version a payment was created with. It decides the signature
 * algorithm of every later message about that payment, callbacks included.
 */
enum ApiVersion: int
{
    /** Used by plugin 1.0.1. Only verified for old payments, never created. */
    case V3 = 3;
    case V7 = 7;

    public function hashAlgorithm(): string
    {
        return match ($this) {
            self::V3 => 'sha1',
            self::V7 => 'sha3-256',
        };
    }
}
