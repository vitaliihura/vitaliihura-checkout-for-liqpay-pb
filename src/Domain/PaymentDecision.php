<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * What to do with an order after a LiqPay event. The reason is a fixed code
 * for notes, logs and tests, never text from the request.
 */
final class PaymentDecision
{
    private function __construct(
        public readonly DecisionType $type,
        public readonly string $reason,
        public readonly ?int $paymentId,
    ) {}

    public static function of(DecisionType $type, string $reason, ?int $paymentId = null): self
    {
        return new self($type, $reason, $paymentId);
    }

    public function changesOrder(): bool
    {
        return in_array($this->type, [DecisionType::MarkPaid, DecisionType::MarkFailed, DecisionType::PutOnHold, DecisionType::Reversed], true);
    }
}
