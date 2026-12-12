<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * What the order screen shows about a payment: method, masked card, card
 * type, issuing bank and the shop's commission. The mask is what LiqPay
 * itself sends (first six and last two digits); names, email and IP are not
 * taken from the event at all.
 */
final class PaymentDetails
{
    private function __construct(
        public readonly string $paytype,
        public readonly string $cardMask,
        public readonly string $cardType,
        public readonly string $cardBank,
        public readonly ?string $commission,
    ) {}

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): self
    {
        $commission = $payload['receiver_commission'] ?? null;

        return new self(
            self::pick($payload, 'paytype', '/^[a-z0-9_]{1,30}$/'),
            self::pick($payload, 'sender_card_mask2', '/^[0-9*]{4,20}$/'),
            self::pick($payload, 'sender_card_type', '/^[a-z0-9_]{1,20}$/'),
            self::text($payload['sender_card_bank'] ?? null),
            (is_int($commission) || is_float($commission) || (is_string($commission) && is_numeric($commission)))
                ? rtrim(rtrim(sprintf('%.2F', (float) $commission), '0'), '.')
                : null,
        );
    }

    /**
     * @param array<string, mixed> $stored
     */
    public static function fromArray(array $stored): self
    {
        return self::fromPayload([
            'paytype' => $stored['paytype'] ?? null,
            'sender_card_mask2' => $stored['card_mask'] ?? null,
            'sender_card_type' => $stored['card_type'] ?? null,
            'sender_card_bank' => $stored['card_bank'] ?? null,
            'receiver_commission' => $stored['commission'] ?? null,
        ]);
    }

    /**
     * @return array{paytype: string, card_mask: string, card_type: string, card_bank: string, commission: ?string}
     */
    public function toArray(): array
    {
        return [
            'paytype' => $this->paytype,
            'card_mask' => $this->cardMask,
            'card_type' => $this->cardType,
            'card_bank' => $this->cardBank,
            'commission' => $this->commission,
        ];
    }

    public function isEmpty(): bool
    {
        return $this->paytype === '' && $this->cardMask === '' && $this->cardBank === '' && $this->commission === null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function pick(array $payload, string $key, string $pattern): string
    {
        $value = $payload[$key] ?? null;

        return is_string($value) && preg_match($pattern, $value) === 1 ? $value : '';
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = trim((string) preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $value));

        return function_exists('mb_substr') ? mb_substr($value, 0, 100) : substr($value, 0, 100);
    }
}
