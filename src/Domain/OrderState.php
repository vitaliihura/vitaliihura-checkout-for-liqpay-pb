<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * What StateMachine needs to know about an order, read fresh under the order lock.
 */
final class OrderState
{
    /**
     * @param list<string> $references Every reference issued to this order, 1.0.1 ones included.
     * @param bool $storeLive The store takes live payments now, whatever mode the order was created in.
     */
    public function __construct(
        public readonly OrderStatus $status,
        public readonly Money $total,
        public readonly string $currentReference,
        public readonly array $references,
        public readonly bool $testMode,
        public readonly ?int $paidPaymentId = null,
        public readonly bool $storeLive = false,
    ) {}

    public function owns(string $reference): bool
    {
        return in_array($reference, $this->references, true);
    }

    public function isPaid(): bool
    {
        return $this->paidPaymentId !== null || $this->status->isPaidOrLater();
    }
}
