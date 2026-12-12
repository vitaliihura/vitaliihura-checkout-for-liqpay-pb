<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Domain\DecisionType;
use Fluko\LiqPay\Domain\EventKey;
use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Domain\PaymentRef;
use Fluko\LiqPay\Domain\StateMachine;
use Fluko\LiqPay\Infrastructure\LegacyHooks;
use Fluko\LiqPay\Infrastructure\LiqPay\ReferencePrefix;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * The one path for a LiqPay event, whether it came from the callback, the
 * status poller or the buyer's retry: find the order by its own reference,
 * lock it, read it fresh, claim the event key, decide and apply.
 */
final class NotificationHandler
{
    public function __construct(
        private readonly OrderLock $lock,
        private readonly EventStore $events,
        private readonly StateMachine $rules,
        private readonly PaymentApplier $applier,
        private readonly Logger $logger,
    ) {}

    /**
     * @param bool $signedWithV3 The callback matched a SHA1 signature, allowed only for 1.0.1 orders.
     */
    public function handle(Notification $event, bool $signedWithV3 = false): HandleResult
    {
        $order = $this->find($event->reference);

        if ($order === null) {
            $this->logger->warning('LiqPay event for an unknown payment reference.', [
                'event' => 'liqpay_event', 'status' => $event->rawStatus, 'reason' => 'order_not_found',
            ]);

            return HandleResult::OrderNotFound;
        }

        if ($signedWithV3 && ! PaymentStore::isLegacy($order)) {
            $this->logger->warning('SHA1 signed callback for an order created by 2.0.0.', [
                'event' => 'liqpay_event', 'order_id' => $order->get_id(), 'reason' => 'v3_on_v7_order',
            ]);

            return HandleResult::Rejected;
        }

        // A repeat of an applied event is answered before the order lock: a
        // refund holding the lock during its request to LiqPay would otherwise
        // turn the repeat into a 503 and one more retry. A paid event is never
        // answered here, the check under the lock applies it again when the
        // order did not take it.
        $key = EventKey::forNotification($event, wc_get_price_decimals());

        if ($key !== null && $this->events->has($key)) {
            $decision = $this->rules->decide(PaymentStore::state($order, wc_get_price_decimals()), $event);

            if ($decision->type !== DecisionType::MarkPaid) {
                return HandleResult::Duplicate;
            }
        }

        return $this->lock->run($order->get_id(), function () use ($order, $event): HandleResult {
            $order = OrderLock::fresh($order->get_id());

            if ($order === null) {
                return HandleResult::OrderNotFound;
            }

            $decimals = wc_get_price_decimals();
            $key = EventKey::forNotification($event, $decimals);
            $decision = $this->rules->decide(PaymentStore::state($order, $decimals), $event);

            if ($key !== null && ! $this->events->claim($key, $order->get_id(), $event->rawStatus, $event->source->value)) {
                // A process killed between the claim and the save leaves the key
                // behind with the order unpaid. The decision is made on the fresh
                // order, so a paid event that would still mark it paid is applied
                // again; any other repeat changes nothing.
                if ($decision->type !== DecisionType::MarkPaid) {
                    return HandleResult::Duplicate;
                }

                $this->logger->warning('LiqPay payment was recorded earlier but the order is not paid. Applying it again.', [
                    'event' => 'liqpay_event', 'order_id' => $order->get_id(), 'status' => $event->rawStatus, 'reason' => 'claimed_not_applied',
                ]);
            }

            /**
             * Fires before a LiqPay event changes the order.
             *
             * @since 2.0.0
             *
             * @param \WC_Order                 $order   Order, read fresh under the order lock.
             * @param array<string, int|string> $payload Payment fields of the event, without buyer data.
             * @param string                    $group   Status group: paid, failed, on_hold, pending, reversed, note_only or unknown.
             */
            $this->fire('fluko_liqpay_before_apply_status', 'pglp_before_apply_status', $order, $event);

            try {
                $this->applier->apply($order, $event, $decision);
                $this->confirm($order->get_id(), $decision->type);
            } catch (\Throwable $error) {
                if ($key !== null) {
                    $this->events->forget($key);
                }

                throw $error;
            }

            $this->logger->info('LiqPay event applied.', [
                'event' => 'liqpay_event',
                'order_id' => $order->get_id(),
                'status' => $event->rawStatus,
                'step' => $decision->type->name,
                'reason' => $decision->reason,
                'payment_id' => $event->paymentId,
                'provider_status' => $event->source->name,
            ]);

            /**
             * Fires after a LiqPay event changed the order. Arguments as in
             * fluko_liqpay_before_apply_status.
             *
             * @since 2.0.0
             */
            $this->fire('fluko_liqpay_payment_processed', 'pglp_payment_processed', $order, $event);

            return HandleResult::Processed;
        });
    }

    /**
     * Runs the status action and its 1.0.1 name. Code of the store must not
     * keep a payment from being applied, so a handler that throws is logged
     * and skipped.
     *
     * @param non-empty-string $hook
     * @param non-empty-string $legacyHook
     */
    private function fire(string $hook, string $legacyHook, \WC_Order $order, Notification $event): void
    {
        $payload = LegacyHooks::payload($event);
        $calls = [
            $hook => static fn() => do_action($hook, $order, $payload, $event->group()->value),
            $legacyHook => static fn() => do_action_deprecated($legacyHook, [$order, $payload, LegacyHooks::group($event->rawStatus)], LegacyHooks::SINCE, $hook),
        ];

        foreach ($calls as $name => $call) {
            try {
                $call();
            } catch (\Throwable $error) {
                $this->logger->error('A handler of a LiqPay status action failed.', [
                    'event' => 'liqpay_event', 'hook' => $name, 'order_id' => $order->get_id(), 'exception' => $error,
                ]);
            }
        }
    }

    /**
     * Candidate IDs come from the reference shape; the order counts only if it
     * uses this gateway and issued exactly this reference.
     */
    public function find(string $reference): ?\WC_Order
    {
        foreach (PaymentRef::candidateOrderIds($reference, ReferencePrefix::current()) as $id) {
            $order = wc_get_order($id);

            if (! $order instanceof \WC_Order || $order->get_payment_method() !== Gateway::ID) {
                continue;
            }

            foreach (PaymentStore::refs($order) as $issued) {
                if (hash_equals($issued, $reference)) {
                    return $order;
                }
            }
        }

        return null;
    }

    /**
     * WooCommerce catches exceptions inside payment_complete() and returns
     * false, and a failed save may not throw at all. The order is read back so
     * an event is only kept as processed when the order really took it.
     *
     * @throws PaymentNotApplied
     */
    private function confirm(int $id, DecisionType $type): void
    {
        $order = OrderLock::fresh($id);

        $taken = match ($type) {
            DecisionType::MarkPaid => $order !== null && ($order->get_date_paid('edit') !== null || $order->is_paid()),
            DecisionType::PutOnHold => $order !== null && $order->has_status('on-hold'),
            DecisionType::MarkFailed => $order !== null && $order->has_status('failed'),
            default => true,
        };

        if (! $taken) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- goes to the plugin log, never to a page.
            throw new PaymentNotApplied(sprintf('Order %d did not take the LiqPay decision %s.', $id, $type->name));
        }
    }
}
