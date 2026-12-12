<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure;

use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Domain\NotificationSource;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\OrderStatus;
use Fluko\LiqPay\Domain\StatusGroup;
use Fluko\LiqPay\Infrastructure\LiqPay\Client;
use Fluko\LiqPay\Infrastructure\LiqPay\ClientException;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\Order\LockBusy;
use Fluko\LiqPay\Infrastructure\Order\NotificationHandler;
use Fluko\LiqPay\Infrastructure\Order\OrderLock;
use Fluko\LiqPay\Infrastructure\Order\PaymentNotApplied;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\Log\Logger;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Asks the Status API about orders the callback has not settled yet, in case
 * the callback never arrived or was answered with an error too many times.
 * Every attempt of the order is asked about, not only the current one: the
 * buyer may have paid an older one in another tab.
 */
final class StatusPoller implements RunsInSafeMode
{
    public const HOOK = 'fluko_liqpay_check_status';
    /** One check right away when the buyer is back and the order still waits. */
    public const HOOK_SOON = 'fluko_liqpay_check_status_soon';
    /**
     * Action Scheduler runs lower numbers first, the default is 10. A buyer
     * waits on the page, so this check goes ahead of queued order emails.
     */
    public const PRIORITY_SOON = 5;
    public const GROUP = 'fluko-liqpay';
    /** Minutes after the redirect to LiqPay (liqpay-api.md, section 9.4). */
    public const SCHEDULE = [10, 30, 120, 720, 1440];
    /**
     * When the checks started, as a Unix time. Only one check waits in the
     * queue at a time, the next one is scheduled from this point when it runs.
     */
    public const STARTED_META = PaymentStore::CHECKS_FROM;
    /** Attempts asked about in one check: the current one and the latest before it. */
    public const MAX_ATTEMPTS_ASKED = 5;
    /**
     * Statuses in which a lost callback can still hide a payment. LiqPay may
     * take a payment under a declined reference later, and WooCommerce may
     * cancel an unpaid order while the buyer is still in 3-D Secure. The
     * schedule ends a day after the redirect, so no order is watched forever.
     */
    private const WATCHED = ['pending', 'on-hold', 'failed', 'cancelled'];
    /**
     * Orders of version 1.0.1 taken over at most, the newest first: a lost
     * callback hides a payment in a fresh order, and the whole batch is
     * loaded in the one request that migrates. 1.0.1 checked 30 per run.
     */
    private const LEGACY_BATCH = 50;

    public function __construct(
        private readonly Credentials $credentials,
        private readonly Client $client,
        private readonly NotificationHandler $handler,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'scheduledCheck']);
        add_action(self::HOOK_SOON, [$this, 'check']);
        add_action('fluko_liqpay_payment_started', [$this, 'scheduleAfterRedirect']);
        add_action('fluko_liqpay_return_pending', [$this, 'checkSoon']);
    }

    /**
     * Queues the first check only. Five actions per payment grew the Action
     * Scheduler tables faster than its cleaner removes rows, and four of them
     * were cancelled for every paid order.
     */
    public function scheduleAfterRedirect(\WC_Order $order): void
    {
        $id = $order->get_id();
        $now = time();
        // Also removes all checks queued for an earlier attempt.
        as_unschedule_all_actions(self::HOOK, [$id], self::GROUP);

        $order->update_meta_data(self::STARTED_META, (string) $now);
        $order->save_meta_data();

        as_schedule_single_action($now + self::SCHEDULE[0] * MINUTE_IN_SECONDS, self::HOOK, [$id], self::GROUP);
    }

    /**
     * Orders that version 1.0.1 sent to LiqPay and that still wait for the
     * payment. Its reconcile cron watched them and is gone after the update,
     * so they get the checks of this version, within the window 1.0.1 used.
     *
     * @return int Orders put under the checks.
     */
    public function watchLegacyOrders(int $hours): int
    {
        // Filtered here rather than with a meta query: the posts storage of
        // WooCommerce drops meta_query from wc_get_orders().
        $orders = wc_get_orders([
            'payment_method' => Gateway::ID,
            'status' => ['pending', 'on-hold', 'failed'],
            'type' => 'shop_order',
            'date_created' => '>' . (time() - $hours * HOUR_IN_SECONDS),
            'orderby' => 'date',
            'order' => 'DESC',
            'limit' => self::LEGACY_BATCH,
        ]);
        $watched = 0;

        if (! is_array($orders)) {
            return 0;
        }

        foreach ($orders as $order) {
            if (! $order instanceof \WC_Order || $order->get_meta(PaymentStore::LEGACY_REF) === '' || $order->get_meta(self::STARTED_META) !== '') {
                continue;
            }

            $this->scheduleAfterRedirect($order);
            ++$watched;
        }

        return $watched;
    }

    /**
     * A check from the schedule: when the order still waits afterwards, the
     * next point of the schedule is queued.
     *
     * @param int|string $orderId
     */
    public function scheduledCheck($orderId): void
    {
        $this->check($orderId);

        $order = wc_get_order((int) $orderId);

        if ($order instanceof \WC_Order && $this->watched($order)) {
            $this->scheduleNext($order);
        }
    }

    /**
     * Uses its own hook: the unique flag of Action Scheduler would see the
     * five scheduled checks of the same order and never queue this one. A
     * buyer who reloads the page gets one queued check at a time.
     */
    public function checkSoon(\WC_Order $order): void
    {
        $id = $order->get_id();

        if (as_has_scheduled_action(self::HOOK_SOON, [$id], self::GROUP)) {
            return;
        }

        as_enqueue_async_action(self::HOOK_SOON, [$id], self::GROUP, false, self::PRIORITY_SOON);
    }

    /**
     * @param int|string $orderId
     */
    public function check($orderId): void
    {
        $order = wc_get_order((int) $orderId);

        if (! $order instanceof \WC_Order || $order->get_payment_method() !== Gateway::ID) {
            return;
        }

        // Paid, refunded or completed: nothing left to wait for.
        if (! $this->watched($order)) {
            as_unschedule_all_actions(self::HOOK, [$order->get_id()], self::GROUP);

            return;
        }

        try {
            $this->checkNow($order);
        } catch (ClientException | DomainException | LockBusy | PaymentNotApplied $error) {
            // The next scheduled check tries again.
            $this->logger->warning('LiqPay status check did not finish.', [
                'event' => 'status_check', 'order_id' => $order->get_id(), 'reason' => $error instanceof ClientException ? $error->reason : $error::class,
            ]);
        }
    }

    /**
     * The first point of the schedule still ahead. A queue that runs late
     * skips the points it has missed instead of checking twice in a row.
     */
    private function scheduleNext(\WC_Order $order): void
    {
        $id = $order->get_id();
        $from = (int) $order->get_meta(self::STARTED_META);

        // No start time: the order was sent before the checks were chained
        // and has the whole schedule queued already.
        if ($from <= 0 || $this->hasPending($id)) {
            return;
        }

        foreach (self::SCHEDULE as $minutes) {
            $at = $from + $minutes * MINUTE_IN_SECONDS;

            if ($at > time()) {
                as_schedule_single_action($at, self::HOOK, [$id], self::GROUP);

                return;
            }
        }
    }

    private function watched(\WC_Order $order): bool
    {
        return $order->get_payment_method() === Gateway::ID && $order->has_status(self::WATCHED);
    }

    /**
     * Pending only: the check that is running right now must not count.
     */
    private function hasPending(int $id): bool
    {
        return as_get_scheduled_actions([
            'hook' => self::HOOK,
            'args' => [$id],
            'group' => self::GROUP,
            'status' => \ActionScheduler_Store::STATUS_PENDING,
            'per_page' => 1,
        ], 'ids') !== [];
    }

    /**
     * Asks LiqPay about the attempts of the order, the current one first, and
     * applies each answer. Stops once the order is paid: a payment of another
     * attempt after that is a second payment, which its own callback reports.
     *
     * @return string The LiqPay status of the current attempt, or '' when LiqPay has no payment under it.
     * @throws ClientException|DomainException|LockBusy|PaymentNotApplied
     */
    public function checkNow(\WC_Order $order): string
    {
        $current = PaymentStore::currentRef($order);
        $keys = $this->credentials->pair(PaymentStore::mode($order));

        if ($current === '' || $keys === null) {
            return '';
        }

        $status = $this->ask($keys, $current, true);

        foreach ($this->olderAttempts($order, $current) as $reference) {
            if ($this->paid($order->get_id())) {
                break;
            }

            try {
                $this->ask($keys, $reference, false);
            } catch (ClientException $error) {
                // The current attempt is already applied; the next check asks again.
                $this->logger->warning('LiqPay status of an older attempt is unknown.', [
                    'event' => 'status_check', 'order_id' => $order->get_id(), 'reason' => $error->reason,
                ]);

                break;
            }
        }

        return $status;
    }

    /**
     * Applies the Status API answer about one reference. An older attempt
     * only matters when it holds money: its declines and waits cannot change
     * the order and would only add notes on every check.
     *
     * @return string The LiqPay status, or '' when LiqPay has no payment under the reference.
     * @throws ClientException|DomainException|LockBusy|PaymentNotApplied
     */
    private function ask(KeyPair $keys, string $reference, bool $current): string
    {
        $answer = $this->client->backgroundStatus($keys, $reference);

        if (Notification::isPaymentNotFound($answer)) {
            return '';
        }

        $event = Notification::fromPayload($answer, NotificationSource::StatusApi);

        if ($current || in_array($event->group(), [StatusGroup::Paid, StatusGroup::OnHold], true)) {
            $this->handler->handle($event);
        }

        return $event->rawStatus;
    }

    private function paid(int $orderId): bool
    {
        $fresh = OrderLock::fresh($orderId);

        return $fresh === null || OrderStatus::fromWooCommerce($fresh->get_status())->isPaidOrLater();
    }

    /**
     * @return list<string> References before the current one, the latest first.
     */
    private function olderAttempts(\WC_Order $order, string $current): array
    {
        $older = array_reverse(array_values(array_diff(PaymentStore::refs($order), [$current])));

        return array_slice($older, 0, self::MAX_ATTEMPTS_ASKED - 1);
    }
}
