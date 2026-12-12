<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * An amount in minor units with its currency. Amounts are never compared as
 * floats: LiqPay sends 25.5 as a JSON number and the store keeps "25.50".
 */
final class Money
{
    private function __construct(
        public readonly int $minor,
        public readonly string $currency,
        public readonly int $decimals,
    ) {}

    public static function ofMinor(int $minor, string $currency, int $decimals = 2): self
    {
        if ($minor < 0) {
            throw new DomainException('Amount must not be negative.');
        }

        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new DomainException('Currency must be a three letter ISO 4217 code.');
        }

        if ($decimals < 0 || $decimals > 4) {
            throw new DomainException('Decimals must be between 0 and 4.');
        }

        return new self($minor, $currency, $decimals);
    }

    /**
     * Accepts "25.50", "25.5", 25.5 or 25. Extra digits are rounded half up
     * to the given number of decimals.
     */
    public static function fromDecimal(string|int|float $amount, string $currency, int $decimals = 2): self
    {
        return self::ofMinor(self::toMinor($amount, $decimals), $currency, $decimals);
    }

    public function toDecimal(): string
    {
        if ($this->decimals === 0) {
            return (string) $this->minor;
        }

        $digits = str_pad((string) $this->minor, $this->decimals + 1, '0', STR_PAD_LEFT);

        return substr($digits, 0, -$this->decimals) . '.' . substr($digits, -$this->decimals);
    }

    public function equals(self $other): bool
    {
        return $this->minor === $other->minor && $this->currency === $other->currency;
    }

    public function isZero(): bool
    {
        return $this->minor === 0;
    }

    public function plus(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency, $this->decimals);
    }

    /**
     * Never goes below zero: a refund larger than the rest is a caller error.
     */
    public function minus(self $other): self
    {
        $this->assertSameCurrency($other);

        if ($other->minor > $this->minor) {
            throw new DomainException('Result would be negative.');
        }

        return new self($this->minor - $other->minor, $this->currency, $this->decimals);
    }

    public function isGreaterThan(self $other): bool
    {
        $this->assertSameCurrency($other);

        return $this->minor > $other->minor;
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new DomainException('Currencies differ.');
        }
    }

    private static function toMinor(string|int|float $amount, int $decimals): int
    {
        if (is_float($amount)) {
            if (! is_finite($amount)) {
                throw new DomainException('Amount is not a finite number.');
            }
            // Enough digits to keep what JSON carried, then the string path rounds.
            $amount = rtrim(rtrim(sprintf('%.8F', $amount), '0'), '.');
        }

        $amount = trim((string) $amount);

        if (preg_match('/^(\d{1,15})(?:\.(\d{1,12}))?$/', $amount, $parts) !== 1) {
            throw new DomainException('Amount is not a plain decimal number.');
        }

        $fraction = str_pad($parts[2] ?? '', $decimals + 1, '0');
        $minor = (int) ($parts[1] . substr($fraction, 0, $decimals));

        if ((int) $fraction[$decimals] >= 5) {
            ++$minor;
        }

        return $minor;
    }
}
