<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * A LiqPay key pair. Test keys start with `sandbox_`, live keys never do, so
 * a sandbox key pasted into the live fields is caught before the first payment.
 */
final class KeyPair
{
    private function __construct(
        public readonly Mode $mode,
        public readonly string $publicKey,
        public readonly string $privateKey,
    ) {}

    public static function of(Mode $mode, string $publicKey, string $privateKey): self
    {
        $publicKey = trim($publicKey);
        $privateKey = trim($privateKey);

        if ($publicKey === '' || $privateKey === '') {
            throw new DomainException('Both LiqPay keys are required.');
        }

        if (! self::matchesMode($mode, $publicKey) || ! self::matchesMode($mode, $privateKey)) {
            throw new DomainException('LiqPay key does not match the mode: test keys start with sandbox_, live keys do not.');
        }

        return new self($mode, $publicKey, $privateKey);
    }

    public static function matchesMode(Mode $mode, string $key): bool
    {
        return str_starts_with(trim($key), 'sandbox_') === ($mode === Mode::Test);
    }

    /**
     * Last four characters, the only part of a secret the admin screen shows.
     */
    public static function hint(string $key): string
    {
        return strlen($key) > 8 ? substr($key, -4) : '';
    }
}
