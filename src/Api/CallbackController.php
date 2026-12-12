<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Api;

use Fluko\LiqPay\Domain\ApiVersion;
use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Domain\NotificationSource;
use Fluko\LiqPay\Domain\Signature;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\Order\HandleResult;
use Fluko\LiqPay\Infrastructure\Order\LockBusy;
use Fluko\LiqPay\Infrastructure\Order\NotificationHandler;
use Fluko\LiqPay\Kernel\Log\Logger;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Server-to-server result from LiqPay. The signature is checked in the
 * permission callback over the raw `data` string, before anything is decoded
 * or any order is loaded. The route keeps working in safe mode: a paid order
 * must not stay unpaid because a storefront feature failed.
 *
 * Plugin 1.0.1 sent its payments to `pglp-liqpay/v1/callback`; that route
 * stays and runs the same code.
 */
final class CallbackController implements RunsInSafeMode
{
    public const ROUTE = '/callback';
    public const LEGACY_NAMESPACE = 'pglp-liqpay/v1';
    public const MAX_BODY = 65536;
    public const LAST_CALLBACK_OPTION = 'fluko_liqpay_last_callback';

    /** @var array{pair: KeyPair, version: ApiVersion, data: string}|null */
    private ?array $verified = null;

    /**
     * The request checked last and its answer. WordPress calls the permission
     * callback again for the same request when it builds the Allow header
     * (rest_send_allow_header); that call gets the stored answer, so a
     * rejected callback is logged once and a valid one is not verified twice.
     */
    private ?\WP_REST_Request $checked = null;

    private bool|\WP_Error $answer = false;

    public function __construct(
        private readonly Credentials $credentials,
        private readonly NotificationHandler $handler,
        private readonly Logger $logger,
    ) {}

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);

        // Order emails go to the background so LiqPay gets its answer fast:
        // WooCommerce reads this filter on init, before the REST route runs.
        if (self::isCallbackRequest()) {
            add_filter('woocommerce_defer_transactional_emails', '__return_true');
        }
    }

    /**
     * Whether this request targets one of the callback routes, by pretty or plain REST URL.
     */
    public static function isCallbackRequest(): bool
    {
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with fixed strings only.
        $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
        $uri = rawurldecode($uri);

        foreach ([StatusController::NAMESPACE, self::LEGACY_NAMESPACE] as $namespace) {
            if (str_contains($uri, '/' . $namespace . self::ROUTE)) {
                return true;
            }
        }

        return false;
    }

    public function registerRoutes(): void
    {
        foreach ([StatusController::NAMESPACE, self::LEGACY_NAMESPACE] as $namespace) {
            register_rest_route($namespace, self::ROUTE, [
                'methods' => \WP_REST_Server::CREATABLE,
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'verify'],
            ]);
        }
    }

    /**
     * Steps 1 to 4 of the callback order: size, raw body, configured keys,
     * signature. Any failure answers 400 without a reason.
     */
    public function verify(\WP_REST_Request $request): bool|\WP_Error
    {
        if ($this->checked === $request) {
            return $this->answer;
        }

        $this->checked = $request;
        $this->answer = $this->check($request);

        return $this->answer;
    }

    private function check(\WP_REST_Request $request): bool|\WP_Error
    {
        $this->verified = null;
        $body = $request->get_body();

        if (strlen($body) > self::MAX_BODY) {
            return new \WP_Error('fluko_liqpay_too_large', '', ['status' => 413]);
        }

        parse_str($body, $fields);
        $data = $fields['data'] ?? null;
        $signature = $fields['signature'] ?? null;

        if (! is_string($data) || ! is_string($signature) || preg_match('#^[A-Za-z0-9+/]+={0,2}$#', $data) !== 1 || preg_match('#^[A-Za-z0-9+/]{20,100}={0,2}$#', $signature) !== 1) {
            return $this->reject('malformed');
        }

        foreach ([Mode::Live, Mode::Test] as $mode) {
            $pair = $this->credentials->pair($mode);

            if ($pair === null) {
                continue;
            }

            foreach ([ApiVersion::V7, ApiVersion::V3] as $version) {
                if (Signature::verify($data, $signature, $pair->privateKey, $version)) {
                    $this->verified = ['pair' => $pair, 'version' => $version, 'data' => $data];

                    return true;
                }
            }
        }

        return $this->reject('bad_signature');
    }

    public function handle(\WP_REST_Request $request): \WP_REST_Response
    {
        $verified = $this->verified;
        $this->verified = null;

        if ($verified === null) {
            return new \WP_REST_Response(null, 400);
        }

        try {
            $payload = Signature::decode($verified['data']);
            $event = Notification::fromPayload($payload, NotificationSource::Callback);
        } catch (DomainException) {
            $this->logger->warning('LiqPay callback with a valid signature but unreadable data.', ['event' => 'liqpay_callback', 'reason' => 'bad_data']);

            return new \WP_REST_Response(null, 400);
        }

        // The key in the data must belong to the pair whose secret signed it.
        if (! hash_equals($verified['pair']->publicKey, $event->publicKey)) {
            $this->logger->warning('LiqPay callback for another public key.', ['event' => 'liqpay_callback', 'reason' => 'foreign_public_key']);

            return new \WP_REST_Response(null, 400);
        }

        $this->touch();

        try {
            $result = $this->handler->handle($event, $verified['version'] === ApiVersion::V3);
        } catch (LockBusy) {
            return new \WP_REST_Response(null, 503);
        } catch (\Throwable $error) {
            $this->logger->error('LiqPay callback failed.', ['event' => 'liqpay_callback', 'exception' => $error]);

            return new \WP_REST_Response(null, 500);
        }

        return new \WP_REST_Response(null, $result === HandleResult::Rejected ? 400 : 200);
    }

    private function reject(string $reason): \WP_Error
    {
        $this->logger->warning('LiqPay callback rejected.', ['event' => 'liqpay_callback', 'reason' => $reason, 'signature_valid' => false]);

        return new \WP_Error('fluko_liqpay_rejected', '', ['status' => 400]);
    }

    /**
     * Time of the last valid callback for diagnostics, written at most once a minute.
     */
    private function touch(): void
    {
        $last = (int) get_option(self::LAST_CALLBACK_OPTION, 0);

        if (time() - $last >= MINUTE_IN_SECONDS) {
            update_option(self::LAST_CALLBACK_OPTION, time(), false);
        }
    }
}
