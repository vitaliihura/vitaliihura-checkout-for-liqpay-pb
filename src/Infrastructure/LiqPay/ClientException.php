<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\LiqPay;

defined('ABSPATH') || exit;

/**
 * A LiqPay request that did not produce a usable answer. The message is a
 * fixed text; the reason code goes to the log.
 */
final class ClientException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message = 'LiqPay request failed.')
    {
        parent::__construct($message);
    }
}
