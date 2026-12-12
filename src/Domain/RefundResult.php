<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * LiqPay's answer to a refund request. `ok` means LiqPay accepted the
 * refund; with `waitAmount` it is paid out from the shop's next payments.
 */
final class RefundResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly string $status,
        public readonly bool $waitAmount,
        public readonly ?string $errorCode,
        public readonly string $errorDescription,
    ) {}

    /**
     * @param array<string, mixed> $response
     */
    public static function fromResponse(array $response): self
    {
        $code = $response['err_code'] ?? $response['code'] ?? null;
        $status = $response['status'] ?? '';
        $description = $response['err_description'] ?? '';

        return new self(
            ($response['result'] ?? null) === 'ok',
            is_string($status) && preg_match('/^[a-z0-9_]{1,40}$/', $status) === 1 ? $status : '',
            ($response['wait_amount'] ?? false) === true,
            is_string($code) && preg_match('/^[a-z0-9_]{1,60}$/', $code) === 1 ? $code : null,
            is_string($description) ? trim((string) preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $description)) : '',
        );
    }

    /**
     * LiqPay has not settled the payment yet; a refund works a few minutes later.
     */
    public function notSettledYet(): bool
    {
        return $this->errorCode === 'payment_err_status';
    }

    public function overLimit(): bool
    {
        return $this->errorCode === 'amount_limit';
    }
}
