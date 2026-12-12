<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Chooses what a LiqPay event does to an order. Order statuses only move
 * forward: Pending payment or Failed, then On-Hold, then paid, then Refunded
 * (liqpay-api.md, sections 8 and 9.1). Duplicate events are filtered out
 * before this point by EventKey.
 */
final class StateMachine
{
    public function decide(OrderState $order, Notification $event): PaymentDecision
    {
        $id = $event->paymentId;

        if (! $order->owns($event->reference)) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'unknown_reference', $id);
        }

        // A sandbox payment never settles an order created in live mode.
        if ($event->isTest() && ! $order->testMode) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'test_payment_on_live_order', $id);
        }

        // The store went live after this test order was created. A sandbox
        // payment takes no money, so it must not ship the order: the order
        // stays open for a live payment.
        if ($event->isTest() && $order->storeLive && in_array($event->group(), [StatusGroup::Paid, StatusGroup::OnHold], true)) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'test_payment_in_live_mode', $id);
        }

        // A live payment on a test order took real money: hold it for the shop owner.
        if (! $event->isTest() && $order->testMode) {
            return $event->group() === StatusGroup::Paid
                ? PaymentDecision::of(DecisionType::PutOnHold, 'live_payment_on_test_order', $id)
                : PaymentDecision::of(DecisionType::NoteOnly, 'live_payment_on_test_order', $id);
        }

        return match ($event->group()) {
            StatusGroup::Paid => $this->paid($order, $event),
            StatusGroup::Failed => $this->failed($order, $event),
            StatusGroup::OnHold => $this->onHold($order, $event),
            StatusGroup::Pending => $this->pending($order, $event),
            StatusGroup::Reversed => $order->isPaid()
                ? PaymentDecision::of(DecisionType::Reversed, 'reversed', $id)
                : PaymentDecision::of(DecisionType::NoteOnly, 'reversed_before_payment', $id),
            StatusGroup::NoteOnly => PaymentDecision::of(DecisionType::NoteOnly, 'status_' . $event->rawStatus, $id),
            StatusGroup::Unknown => PaymentDecision::of(DecisionType::NoteOnly, 'unknown_status', $id),
        };
    }

    /**
     * @param ?Notification $current Status API answer for the current reference, null when LiqPay has no payment under it.
     */
    public function nextAttempt(?Notification $current, bool $amountChanged): AttemptAction
    {
        if ($current === null) {
            return $amountChanged ? AttemptAction::NewAttempt : AttemptAction::Reuse;
        }

        if ($current->status?->allowsNewAttempt() === true) {
            return AttemptAction::NewAttempt;
        }

        return match ($current->group()) {
            StatusGroup::Paid => AttemptAction::CompleteOrder,
            StatusGroup::OnHold, StatusGroup::Pending => AttemptAction::InProgress,
            // Refunded, note-only or unknown: the reference is used, start clean.
            default => AttemptAction::NewAttempt,
        };
    }

    private function paid(OrderState $order, Notification $event): PaymentDecision
    {
        $id = $event->paymentId;

        if ($order->isPaid()) {
            // Same payment reported again, e.g. by the status poller after the callback.
            if ($id === null || $id === $order->paidPaymentId) {
                return PaymentDecision::of(DecisionType::NoteOnly, 'already_paid', $id);
            }

            // Marked paid by hand, for example after a bank transfer, and the
            // buyer paid through LiqPay as well: the money may be taken twice.
            if ($order->paidPaymentId === null) {
                return PaymentDecision::of(DecisionType::DoublePayment, 'paid_outside_liqpay', $id);
            }

            return PaymentDecision::of(DecisionType::DoublePayment, 'double_payment', $id);
        }

        if ($id === null) {
            return PaymentDecision::of(DecisionType::PutOnHold, 'paid_without_payment_id', null);
        }

        $paid = $event->money($order->total->decimals);

        if ($paid === null || ! $paid->equals($order->total)) {
            return PaymentDecision::of(DecisionType::PutOnHold, 'amount_mismatch', $id);
        }

        if ($order->status === OrderStatus::Cancelled) {
            return PaymentDecision::of(DecisionType::PutOnHold, 'paid_after_cancel', $id);
        }

        // An older attempt that succeeded still took the money, so it counts.
        return PaymentDecision::of(DecisionType::MarkPaid, $event->reference === $order->currentReference ? 'paid' : 'paid_by_older_attempt', $id);
    }

    private function failed(OrderState $order, Notification $event): PaymentDecision
    {
        $id = $event->paymentId;

        if ($order->isPaid()) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'failure_after_payment', $id);
        }

        if ($event->reference !== $order->currentReference) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'failure_of_older_attempt', $id);
        }

        if ($order->status === OrderStatus::Pending || $order->status === OrderStatus::Failed) {
            return PaymentDecision::of(DecisionType::MarkFailed, 'failed', $id);
        }

        // On-Hold or Cancelled: going back to Failed would move the order backwards.
        return PaymentDecision::of(DecisionType::NoteOnly, 'failure_after_hold', $id);
    }

    private function onHold(OrderState $order, Notification $event): PaymentDecision
    {
        $id = $event->paymentId;

        if ($order->isPaid()) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'status_after_payment', $id);
        }

        // Money is taken or under review, so a new attempt would charge twice.
        return PaymentDecision::of(DecisionType::PutOnHold, 'status_' . $event->rawStatus, $id);
    }

    private function pending(OrderState $order, Notification $event): PaymentDecision
    {
        $id = $event->paymentId;

        if ($order->isPaid()) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'status_after_payment', $id);
        }

        if ($event->reference !== $order->currentReference) {
            return PaymentDecision::of(DecisionType::NoteOnly, 'status_of_older_attempt', $id);
        }

        return PaymentDecision::of(DecisionType::KeepPending, 'status_' . $event->rawStatus, $id);
    }
}
