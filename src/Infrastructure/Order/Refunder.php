<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Order;

use Fluko\LiqPay\Domain\ApiVersion;
use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\Money;
use Fluko\LiqPay\Domain\RefundResult;
use Fluko\LiqPay\Infrastructure\LiqPay\Client;
use Fluko\LiqPay\Infrastructure\LiqPay\ClientException;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * Sends a refund for the paid attempt of an order (liqpay-api.md, section
 * 10.1). WooCommerce has already created the refund record when this runs and
 * deletes it again if an error comes back.
 */
final class Refunder
{
    public function __construct(
        private readonly Credentials $credentials,
        private readonly Client $client,
        private readonly OrderLock $lock,
        private readonly EventStore $events,
        private readonly Logger $logger,
    ) {}

    public function canRefund(\WC_Order $order): bool
    {
        return PaymentStore::paymentId($order) !== null && PaymentStore::paidRef($order) !== '';
    }

    public function refund(\WC_Order $order, string $amount): bool|\WP_Error
    {
        $reference = PaymentStore::paidRef($order);
        $keys = $this->credentials->pair(PaymentStore::mode($order));

        if (! $this->canRefund($order) || $keys === null) {
            return new \WP_Error('fluko_liqpay_refund_unavailable', __('This order has no LiqPay payment that can be refunded, or the LiqPay keys for its mode are missing.', 'vitaliihura-checkout-for-liqpay'));
        }

        try {
            $money = Money::fromDecimal($amount, $order->get_currency(), wc_get_price_decimals());
        } catch (DomainException) {
            $money = null;
        }

        if ($money === null || $money->isZero()) {
            return new \WP_Error('fluko_liqpay_refund_amount', __('Enter a refund amount above zero.', 'vitaliihura-checkout-for-liqpay'));
        }

        $version = PaymentStore::isLegacy($order) ? ApiVersion::V3 : ApiVersion::V7;

        try {
            return $this->lock->run($order->get_id(), function () use ($order, $keys, $reference, $money, $version): bool|\WP_Error {
                // Another refund may have finished or lost its answer while
                // this request waited: the checks and the refund log go by
                // the order as it is now.
                $order = OrderLock::fresh($order->get_id()) ?? $order;

                return $this->unanswered($order) ?? $this->send($order, $keys, $reference, $money, $version);
            });
        } catch (LockBusy) {
            return new \WP_Error('fluko_liqpay_refund_busy', __('The order is being updated by a LiqPay notification. Try the refund again in a few seconds.', 'vitaliihura-checkout-for-liqpay'));
        }
    }

    private function send(\WC_Order $order, \Fluko\LiqPay\Domain\KeyPair $keys, string $reference, Money $money, ApiVersion $version): bool|\WP_Error
    {
        $display = $money->toDecimal() . ' ' . $money->currency;

        // Written first: if the answer is lost, the order still shows a refund was sent.
        $order->update_meta_data(PaymentStore::REFUND_PENDING, ['amount' => $money->toDecimal(), 'at' => time()]);
        $order->save();

        try {
            $result = RefundResult::fromResponse($this->client->refund($keys, $reference, $money, $version));
        } catch (ClientException $error) {
            $order->add_order_note(sprintf(
                /* translators: %s: refund amount with currency. */
                __('LiqPay: no answer to the refund request for %s. The refund may have gone through. Check it in the LiqPay account, then confirm it in the LiqPay payment box of this order.', 'vitaliihura-checkout-for-liqpay'),
                $display,
            ));
            $this->logger->warning('LiqPay refund got no answer.', ['event' => 'refund', 'order_id' => $order->get_id(), 'reason' => $error->reason]);
            $this->record($order, 'no_answer');

            return new \WP_Error('fluko_liqpay_refund_no_answer', __('LiqPay did not answer the refund request. The refund may have gone through: check the LiqPay account before trying again.', 'vitaliihura-checkout-for-liqpay'));
        }

        $order->delete_meta_data(PaymentStore::REFUND_PENDING);

        if (! $result->ok) {
            $order->save();
            $this->logger->info('LiqPay refused a refund.', ['event' => 'refund', 'order_id' => $order->get_id(), 'error_code' => (string) $result->errorCode]);
            $this->record($order, (string) ($result->errorCode ?? 'error'));

            return new \WP_Error('fluko_liqpay_refund_refused', $this->refusal($result));
        }

        PaymentStore::addRefund($order, $money->toDecimal(), $result->status, $result->waitAmount);
        $order->add_order_note(
            sprintf(
                /* translators: 1: refund amount with currency, 2: LiqPay status. */
                __('LiqPay: refund of %1$s accepted, status %2$s.', 'vitaliihura-checkout-for-liqpay'),
                $display,
                $result->status,
            ) . ($result->waitAmount
                ? ' ' . __('LiqPay pays it out from the next incoming payments of the shop, or from the company account if that is set up in the contract.', 'vitaliihura-checkout-for-liqpay')
                : ''),
        );
        $order->save();

        $this->logger->info('LiqPay refund accepted.', ['event' => 'refund', 'order_id' => $order->get_id(), 'status' => $result->status]);
        $this->record($order, $result->status !== '' ? $result->status : 'ok');

        return true;
    }

    /**
     * A refund request that got no answer may have gone through. Until the
     * shop owner confirms it, a new refund could return the money twice.
     */
    private function unanswered(\WC_Order $order): ?\WP_Error
    {
        $pending = PaymentStore::pendingRefund($order);

        if ($pending === null) {
            return null;
        }

        return new \WP_Error('fluko_liqpay_refund_unconfirmed', sprintf(
            /* translators: %s: refund amount with currency. */
            __('An earlier refund request for %s got no answer from LiqPay. Check it in the LiqPay account and confirm it on this order screen before sending a new refund.', 'vitaliihura-checkout-for-liqpay'),
            $pending['amount'] . ' ' . $order->get_currency(),
        ));
    }

    /**
     * Refund requests go to the payment log next to callbacks and checks.
     */
    private function record(\WC_Order $order, string $status): void
    {
        $this->events->claim('refund:' . $order->get_id() . ':' . wp_generate_uuid4(), $order->get_id(), $status, 'refund');
    }

    private function refusal(RefundResult $result): string
    {
        if ($result->notSettledYet()) {
            return __('LiqPay has not settled this payment yet. A refund becomes possible a few minutes after the payment, try again later.', 'vitaliihura-checkout-for-liqpay');
        }

        if ($result->overLimit()) {
            return __('LiqPay refused the refund: the amount is more than what is left of the payment.', 'vitaliihura-checkout-for-liqpay');
        }

        return sprintf(
            /* translators: 1: LiqPay error text, 2: LiqPay error code. */
            __('LiqPay refused the refund: %1$s (%2$s).', 'vitaliihura-checkout-for-liqpay'),
            $result->errorDescription !== '' ? $result->errorDescription : __('no reason given', 'vitaliihura-checkout-for-liqpay'),
            (string) $result->errorCode,
        );
    }
}
