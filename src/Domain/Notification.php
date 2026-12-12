<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * A payment state reported by LiqPay: a callback after its signature was
 * checked, or a Status API answer. Status API answers are plain JSON without
 * a signature and are trusted only through the HTTPS connection.
 *
 * Buyer data from the payload (name, card mask, IP, email) is not kept here,
 * so it cannot leak into notes or logs by accident.
 */
final class Notification
{
    /**
     * @param ?LiqPayStatus $status Null when LiqPay sent a status this version does not know.
     */
    private function __construct(
        public readonly NotificationSource $source,
        public readonly string $reference,
        public readonly string $rawStatus,
        public readonly ?LiqPayStatus $status,
        public readonly ?int $paymentId,
        public readonly ?string $amount,
        public readonly ?string $currency,
        public readonly ?string $refundAmount,
        public readonly string $publicKey,
        public readonly ?ApiVersion $version,
        public readonly ?string $errorCode,
        public readonly ?string $errorDescription,
        public readonly bool $waitsForSettlement,
        public readonly PaymentDetails $details,
    ) {}

    /**
     * @param array<string, mixed> $payload Decoded callback data or Status API answer.
     */
    public static function fromPayload(array $payload, NotificationSource $source): self
    {
        $reference = self::string($payload, 'order_id');
        $rawStatus = self::string($payload, 'status');

        if ($reference === null || $reference === '' || strlen($reference) > PaymentRef::MAX_LENGTH) {
            throw new DomainException('Notification has no valid order_id.');
        }

        if ($rawStatus === null || preg_match('/^[a-z0-9_]{1,40}$/', $rawStatus) !== 1) {
            throw new DomainException('Notification has no valid status.');
        }

        $amount = self::decimal($payload, 'amount');
        $currency = self::string($payload, 'currency');

        if ($currency !== null && preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new DomainException('Notification has an invalid currency.');
        }

        $version = $payload['version'] ?? null;

        return new self(
            $source,
            $reference,
            $rawStatus,
            LiqPayStatus::tryFrom($rawStatus),
            self::positiveInt($payload, 'payment_id'),
            $amount,
            $currency,
            self::decimal($payload, 'refund_amount'),
            self::string($payload, 'public_key') ?? '',
            is_int($version) || (is_string($version) && ctype_digit($version)) ? ApiVersion::tryFrom((int) $version) : null,
            self::string($payload, 'err_code'),
            self::string($payload, 'err_description'),
            ($payload['wait_reserve_status'] ?? false) === true,
            PaymentDetails::fromPayload($payload),
        );
    }

    /**
     * Status API answer for a reference without a payment attempt, which is
     * the same answer as for a reference LiqPay never saw.
     *
     * @param array<string, mixed> $response
     */
    public static function isPaymentNotFound(array $response): bool
    {
        return ($response['result'] ?? null) === 'error'
            && ($response['err_code'] ?? $response['code'] ?? null) === 'payment_not_found';
    }

    public function group(): StatusGroup
    {
        return $this->status?->group() ?? StatusGroup::Unknown;
    }

    /**
     * Sandbox payments carry no flag of their own; the key prefix is the only sign.
     */
    public function isTest(): bool
    {
        return str_starts_with($this->publicKey, 'sandbox_');
    }

    public function money(int $decimals = 2): ?Money
    {
        if ($this->amount === null || $this->currency === null) {
            return null;
        }

        return Money::fromDecimal($this->amount, $this->currency, $decimals);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function string(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (is_string($value)) {
            return trim($value);
        }

        if (is_int($value)) {
            return (string) $value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function positiveInt(array $payload, string $key): ?int
    {
        $value = $payload[$key] ?? null;

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && preg_match('/^[1-9]\d{0,18}$/', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * Keeps the amount as a decimal string; Money does the rounding.
     *
     * @param array<string, mixed> $payload
     */
    private static function decimal(array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        if (is_int($value) || is_float($value)) {
            if (! is_finite((float) $value) || $value < 0) {
                throw new DomainException('Notification has an invalid amount.');
            }

            return rtrim(rtrim(sprintf('%.8F', $value), '0'), '.');
        }

        if (is_string($value) && $value !== '') {
            if (preg_match('/^\d{1,15}(\.\d{1,12})?$/', $value) !== 1) {
                throw new DomainException('Notification has an invalid amount.');
            }

            return $value;
        }

        return null;
    }
}
