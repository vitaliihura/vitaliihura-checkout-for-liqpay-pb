<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Api;

use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Infrastructure\LiqPay\ClientException;
use Fluko\LiqPay\Infrastructure\Order\LockBusy;
use Fluko\LiqPay\Infrastructure\Order\PaymentNotApplied;
use Fluko\LiqPay\Infrastructure\StatusPoller;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * POST fluko-liqpay/v1/orders/<id>/check-status: the button in the order
 * box. Runs the same path as a callback with the Status API answer.
 */
final class OrderStatusController implements RunsInSafeMode
{
    public function __construct(private readonly StatusPoller $poller) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(StatusController::NAMESPACE, '/orders/(?P<id>\d+)/check-status', [
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => [$this, 'check'],
            'permission_callback' => static fn(): bool => current_user_can('edit_shop_orders'),
            'args' => ['id' => ['type' => 'integer', 'required' => true, 'minimum' => 1]],
        ]);
    }

    public function check(\WP_REST_Request $request): \WP_REST_Response|\WP_Error
    {
        $order = wc_get_order((int) $request['id']);

        if (! $order instanceof \WC_Order || $order->get_payment_method() !== Gateway::ID) {
            return new \WP_Error('fluko_liqpay_not_found', __('No LiqPay order with this ID.', 'vitaliihura-checkout-for-liqpay'), ['status' => 404]);
        }

        $before = $order->get_status();

        try {
            $status = $this->poller->checkNow($order);
        } catch (ClientException | DomainException) {
            return new \WP_Error('fluko_liqpay_unreachable', __('Could not get the status from LiqPay. Try again later.', 'vitaliihura-checkout-for-liqpay'), ['status' => 502]);
        } catch (PaymentNotApplied) {
            return new \WP_Error('fluko_liqpay_not_applied', __('LiqPay answered, but the order could not be updated. Details are in the plugin log.', 'vitaliihura-checkout-for-liqpay'), ['status' => 500]);
        } catch (LockBusy) {
            return new \WP_Error('fluko_liqpay_busy', __('The order is being updated right now. Try again in a few seconds.', 'vitaliihura-checkout-for-liqpay'), ['status' => 409]);
        }

        $after = wc_get_order($order->get_id());
        $changed = $after instanceof \WC_Order && $after->get_status() !== $before;

        return new \WP_REST_Response([
            'status' => $status,
            'changed' => $changed,
            'message' => $status === ''
                ? __('LiqPay has no payment for the current attempt yet.', 'vitaliihura-checkout-for-liqpay')
                /* translators: %s: LiqPay status. */
                : sprintf(__('LiqPay status: %s.', 'vitaliihura-checkout-for-liqpay'), $status),
        ]);
    }
}
