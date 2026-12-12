<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\LiqPay;

use Fluko\LiqPay\Domain\ApiVersion;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Money;
use Fluko\LiqPay\Domain\Signature;
use Fluko\LiqPay\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * Server-to-server requests to LiqPay. Answers are plain JSON without a
 * signature, so they are trusted only through a verified HTTPS connection.
 */
final class Client
{
    public const ENDPOINT = 'https://www.liqpay.ua/api/request';
    public const CHECKOUT = 'https://www.liqpay.ua/api/3/checkout';
    private const TIMEOUT = 15;
    /**
     * For requests a buyer waits for. WordPress has no separate connect
     * timeout, so this one also bounds the connection.
     */
    private const QUICK_TIMEOUT = 5;
    /** The lower end of the 10-15 seconds the Fluko rules give status requests. */
    private const BACKGROUND_TIMEOUT = 10;

    public function __construct(
        private readonly Logger $logger,
        private readonly Breaker $breaker,
        private readonly Breaker $backgroundBreaker,
    ) {}

    /**
     * @return array<string, mixed> The decoded answer, `payment_not_found` included.
     */
    public function status(KeyPair $keys, string $reference, ApiVersion $version = ApiVersion::V7): array
    {
        return $this->request($keys, ['action' => 'status', 'version' => $version->value, 'order_id' => $reference], $version);
    }

    /**
     * The status check on the checkout: a short timeout, and no request at all
     * while the breaker is open after repeated failures.
     *
     * @return array<string, mixed> The decoded answer, `payment_not_found` included.
     * @throws ClientException
     */
    public function quickStatus(KeyPair $keys, string $reference): array
    {
        return $this->guardedStatus($this->breaker, $keys, $reference, self::QUICK_TIMEOUT);
    }

    /**
     * The status checks of the queue, also run by the button on the order
     * screen. The queue shares the Action Scheduler runner
     * with the jobs of other plugins, so a slow LiqPay must not hold it: a
     * shorter timeout and a breaker of their own.
     *
     * @return array<string, mixed> The decoded answer, `payment_not_found` included.
     * @throws ClientException
     */
    public function backgroundStatus(KeyPair $keys, string $reference): array
    {
        return $this->guardedStatus($this->backgroundBreaker, $keys, $reference, self::BACKGROUND_TIMEOUT);
    }

    /**
     * @return array<string, mixed>
     * @throws ClientException
     */
    private function guardedStatus(Breaker $breaker, KeyPair $keys, string $reference, int $timeout): array
    {
        if ($breaker->isOpen()) {
            $this->logger->warning('LiqPay request skipped: the Status API failed several times in a row.', [
                'event' => 'liqpay_request', 'method' => 'status', 'reason' => 'paused',
            ]);

            throw new ClientException('paused');
        }

        try {
            $answer = $this->request($keys, ['action' => 'status', 'version' => ApiVersion::V7->value, 'order_id' => $reference], ApiVersion::V7, $timeout);
        } catch (ClientException $error) {
            $breaker->failed();

            throw $error;
        }

        $breaker->succeeded();

        return $answer;
    }

    /**
     * Never retried: LiqPay has no idempotency key for refunds and the
     * Status API does not show them, so a repeat could refund twice.
     *
     * @return array<string, mixed>
     */
    public function refund(KeyPair $keys, string $reference, Money $amount, ApiVersion $version = ApiVersion::V7): array
    {
        return $this->request($keys, [
            'action' => 'refund',
            'version' => $version->value,
            'order_id' => $reference,
            'amount' => $amount->toDecimal(),
        ], $version);
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>
     */
    private function request(KeyPair $keys, array $params, ApiVersion $version, int $timeout = self::TIMEOUT): array
    {
        $data = Signature::encode(['public_key' => $keys->publicKey] + $params);
        $started = microtime(true);

        $response = wp_remote_post(self::ENDPOINT, [
            'timeout' => $timeout,
            'redirection' => 0,
            'sslverify' => true,
            'body' => [
                'data' => $data,
                'signature' => Signature::sign($data, $keys->privateKey, $version),
            ],
        ]);

        $context = [
            'event' => 'liqpay_request',
            'method' => (string) $params['action'],
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
        ];

        if (is_wp_error($response)) {
            $this->logger->warning('LiqPay request failed.', $context + ['reason' => $response->get_error_code()]);
            throw new ClientException('transport');
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 200 || ! is_array($body) || array_is_list($body)) {
            $this->logger->warning('LiqPay answered with an unexpected response.', $context + ['http_status' => $code]);
            throw new ClientException('bad_response');
        }

        $this->logger->debug('LiqPay request done.', $context + [
            'http_status' => $code,
            'status' => is_string($body['status'] ?? null) ? $body['status'] : '',
            'error_code' => is_string($body['err_code'] ?? null) ? $body['err_code'] : '',
        ]);

        /** @var array<string, mixed> $body */
        return $body;
    }
}
