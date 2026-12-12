<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Domain\DecisionType;
use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Domain\PaymentDecision;

defined('ABSPATH') || exit;

/**
 * Applies a decision of the state machine to the order: status, meta and a
 * note, saved once. Notes carry the reference, payment ID, status, amount and
 * LiqPay error code, never buyer data from the event.
 */
final class PaymentApplier
{
    public const NOTIFY_HOOK = 'fluko_liqpay_notify_double_payment';

    public function apply(\WC_Order $order, Notification $event, PaymentDecision $decision): void
    {
        PaymentStore::recordStatus($order, $event->reference, $event->rawStatus);
        $note = $this->note($event, $decision);

        switch ($decision->type) {
            case DecisionType::MarkPaid:
                PaymentStore::recordPayment($order, $event->reference, (int) $decision->paymentId, $event->details);
                $order->add_order_note($note);
                // Saves the order, reduces stock and sends the emails once.
                $order->payment_complete((string) $decision->paymentId);
                break;

            case DecisionType::PutOnHold:
                if ($decision->paymentId !== null && $event->group() === \Fluko\LiqPay\Domain\StatusGroup::Paid) {
                    // Money is taken: keep the payment so a refund can find it.
                    PaymentStore::recordPayment($order, $event->reference, $decision->paymentId, $event->details);
                    $order->set_transaction_id((string) $decision->paymentId);
                }
                PaymentStore::addAttention($order, $decision->reason, $decision->paymentId, $this->amount($event));
                $order->update_status('on-hold', $note);
                break;

            case DecisionType::MarkFailed:
                $order->update_status('failed', $note);
                break;

            case DecisionType::DoublePayment:
                PaymentStore::addAttention($order, $decision->reason, $decision->paymentId, $this->amount($event));
                $order->add_order_note($note);
                $order->save();
                as_enqueue_async_action(self::NOTIFY_HOOK, [$order->get_id(), (int) $decision->paymentId], 'fluko-liqpay');
                break;

            case DecisionType::KeepPending:
                if ($event->errorCode !== null) {
                    $order->add_order_note($note);
                }
                $order->save();
                break;

            case DecisionType::Reversed:
            case DecisionType::NoteOnly:
                $order->add_order_note($note);
                $order->save();
                break;
        }
    }

    private function amount(Notification $event): string
    {
        return $event->amount !== null && $event->currency !== null ? $event->amount . ' ' . $event->currency : '';
    }

    private function note(Notification $event, PaymentDecision $decision): string
    {
        $parts = [
            sprintf(
                /* translators: 1: LiqPay status, 2: payment reference sent to LiqPay. */
                __('LiqPay: status %1$s for payment %2$s.', 'vitaliihura-checkout-for-liqpay'),
                $event->rawStatus,
                $event->reference,
            ),
        ];

        if ($event->paymentId !== null) {
            /* translators: %d: LiqPay payment ID. */
            $parts[] = sprintf(__('Payment ID %d.', 'vitaliihura-checkout-for-liqpay'), $event->paymentId);
        }

        if ($event->amount !== null && $event->currency !== null) {
            /* translators: 1: amount, 2: currency code. */
            $parts[] = sprintf(__('Amount %1$s %2$s.', 'vitaliihura-checkout-for-liqpay'), $event->amount, $event->currency);
        }

        if ($event->errorCode !== null) {
            /* translators: 1: LiqPay error code, 2: LiqPay error text. */
            $parts[] = sprintf(__('Error %1$s: %2$s', 'vitaliihura-checkout-for-liqpay'), $event->errorCode, $event->errorDescription ?? '');
        }

        if ($event->isTest()) {
            $parts[] = __('Test payment, no money was taken.', 'vitaliihura-checkout-for-liqpay');
        }

        $reason = $this->reason($decision);

        if ($reason !== '') {
            $parts[] = $reason;
        }

        return implode(' ', $parts);
    }

    private function reason(PaymentDecision $decision): string
    {
        return match ($decision->reason) {
            'paid_by_older_attempt' => __('Paid through an earlier payment attempt of this order.', 'vitaliihura-checkout-for-liqpay'),
            'amount_mismatch' => __('The paid amount or currency does not match the order. Check the payment before shipping.', 'vitaliihura-checkout-for-liqpay'),
            'paid_after_cancel' => __('The payment came after the order was cancelled. Fulfil the order or refund the payment.', 'vitaliihura-checkout-for-liqpay'),
            'paid_without_payment_id' => __('LiqPay reported a payment without a payment ID. Check it in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'double_payment' => __('The order is already paid by another payment. One of the two payments has to be refunded.', 'vitaliihura-checkout-for-liqpay'),
            'paid_outside_liqpay' => __('The order was marked paid without LiqPay, and LiqPay took this payment as well. If the order was paid another way, refund this payment.', 'vitaliihura-checkout-for-liqpay'),
            'live_payment_on_test_order' => __('A live payment arrived for an order created in test mode. Check it in the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'test_payment_on_live_order' => __('A test payment cannot pay an order created in live mode. The order is unchanged.', 'vitaliihura-checkout-for-liqpay'),
            'test_payment_in_live_mode' => __('The store works in live mode now, so a test payment does not pay the order. The order is unchanged.', 'vitaliihura-checkout-for-liqpay'),
            'failure_of_older_attempt', 'failure_after_payment', 'failure_after_hold', 'status_after_payment' => __('The order status is unchanged.', 'vitaliihura-checkout-for-liqpay'),
            'reversed' => __('LiqPay reports the payment as reversed. Check the refund in the order.', 'vitaliihura-checkout-for-liqpay'),
            'unknown_status' => __('This status is unknown to the plugin, the order is unchanged.', 'vitaliihura-checkout-for-liqpay'),
            default => str_starts_with($decision->reason, 'status_wait') || $decision->reason === 'status_hold_wait'
                ? __('LiqPay holds the payment. The order waits until LiqPay confirms it.', 'vitaliihura-checkout-for-liqpay')
                : '',
        };
    }
}
