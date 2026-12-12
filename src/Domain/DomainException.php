<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Raised when data entering the Domain layer breaks its rules. Messages are
 * fixed strings, so nothing from a request ever reaches a log or a screen
 * through them.
 */
final class DomainException extends \InvalidArgumentException {}
