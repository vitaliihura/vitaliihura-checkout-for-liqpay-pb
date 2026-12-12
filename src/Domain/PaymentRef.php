<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * External payment reference sent to LiqPay as `order_id`:
 * `<prefix><order id>-<attempt>`. LiqPay refuses a second payment under a
 * reference that already had a payment attempt, so every attempt gets its own.
 *
 * Plugin 1.0.1 sent `<prefix><order id>` on the first attempt and
 * `<prefix><order id>-<attempt>` later. Parsing only proposes order IDs: the
 * caller must confirm the reference is in the order's own list, because a
 * prefix ending in digits makes both forms look alike.
 */
final class PaymentRef
{
    public const MAX_LENGTH = 255;
    public const MAX_PREFIX_LENGTH = 32;

    private function __construct(
        public readonly string $value,
        public readonly int $orderId,
        public readonly int $attempt,
    ) {}

    public static function create(int $orderId, int $attempt, string $prefix = ''): self
    {
        if ($orderId < 1 || $attempt < 1) {
            throw new DomainException('Order ID and attempt must be positive.');
        }

        if (! self::isValidPrefix($prefix)) {
            throw new DomainException('Reference prefix may hold only Latin letters, digits, dash and underscore, up to 32 characters.');
        }

        return new self($prefix . $orderId . '-' . $attempt, $orderId, $attempt);
    }

    /**
     * Rebuilds a reference stored on the order, checking it still has the
     * `<prefix><order id>-<attempt>` shape.
     */
    public static function restore(string $value, int $orderId, int $attempt): self
    {
        $tail = $orderId . '-' . $attempt;

        if (! str_ends_with($value, $tail)) {
            throw new DomainException('Stored reference does not match the order.');
        }

        return self::create($orderId, $attempt, substr($value, 0, -strlen($tail)));
    }

    public function next(string $prefix = ''): self
    {
        return self::create($this->orderId, $this->attempt + 1, $prefix);
    }

    public static function isValidPrefix(string $prefix): bool
    {
        return $prefix === '' || preg_match('/^[A-Za-z0-9_-]{1,' . self::MAX_PREFIX_LENGTH . '}$/', $prefix) === 1;
    }

    /**
     * Order IDs a received reference may belong to, most likely first.
     *
     * @return list<int>
     */
    public static function candidateOrderIds(string $reference, string $prefix = ''): array
    {
        $reference = trim($reference);

        if ($reference === '' || strlen($reference) > self::MAX_LENGTH) {
            return [];
        }

        $ids = [];

        // The prefix in force today, which most references carry.
        if ($prefix !== '' && str_starts_with($reference, $prefix)) {
            $rest = substr($reference, strlen($prefix));

            if (preg_match('/^(\d+)(?:-\d+)?$/', $rest, $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }

        // `<anything><id>-<attempt>`: 2.0.0 references and later 1.0.1 attempts.
        if (preg_match('/(\d+)-\d+$/', $reference, $m) === 1) {
            $ids[] = (int) $m[1];
        }

        // `<anything><id>`: first attempts of 1.0.1, possibly under an old prefix.
        if (preg_match('/(\d+)$/', $reference, $m) === 1) {
            $ids[] = (int) $m[1];
        }

        return array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0)));
    }
}
