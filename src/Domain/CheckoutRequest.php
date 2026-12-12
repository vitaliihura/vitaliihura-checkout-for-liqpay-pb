<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Domain;

defined('ABSPATH') || exit;

/**
 * Builds the `data` parameters of a LiqPay checkout (API v7, action pay).
 * Buyer details and receipt data are not sent in 2.0.0.
 */
final class CheckoutRequest
{
    public const LANGUAGES = ['uk', 'en'];
    public const MAX_DESCRIPTION = 255;
    public const MAX_URL = 510;

    /**
     * @param list<string> $paytypes Empty list leaves the choice to the LiqPay account settings.
     * @param array<string, string> $extras Optional buyer and product fields the shop owner chose to send.
     */
    public function __construct(
        private readonly string $publicKey,
        private readonly PaymentRef $reference,
        private readonly Money $amount,
        private readonly string $description,
        private readonly string $language,
        private readonly string $resultUrl,
        private readonly string $serverUrl,
        private readonly ?\DateTimeImmutable $expiresAt = null,
        private readonly array $paytypes = [],
        private readonly array $extras = [],
    ) {}

    /**
     * Optional fields LiqPay accepts and their length limits. Anything else is dropped.
     */
    public const EXTRAS = [
        'sender_first_name' => 50,
        'sender_last_name' => 50,
        'sender_address' => 255,
        'sender_city' => 100,
        'sender_postal_code' => 20,
        'sender_country_code' => 3,
        'product_name' => 100,
        'product_description' => 500,
        'product_url' => self::MAX_URL,
    ];

    /**
     * @return array<string, int|string>
     */
    public function toParams(): array
    {
        if ($this->publicKey === '') {
            throw new DomainException('Public key is empty.');
        }

        if ($this->amount->isZero()) {
            throw new DomainException('Amount must be above zero.');
        }

        if (! in_array($this->language, self::LANGUAGES, true)) {
            throw new DomainException('Language must be uk or en.');
        }

        $description = self::shorten(trim($this->description), self::MAX_DESCRIPTION);

        if ($description === '') {
            throw new DomainException('Description is empty.');
        }

        $params = [
            'version' => ApiVersion::V7->value,
            'public_key' => $this->publicKey,
            'action' => 'pay',
            'amount' => $this->amount->toDecimal(),
            'currency' => $this->amount->currency,
            'description' => $description,
            'order_id' => $this->reference->value,
            'language' => $this->language,
            'result_url' => self::url($this->resultUrl),
            'server_url' => self::url($this->serverUrl),
        ];

        if ($this->expiresAt !== null) {
            // LiqPay reads expired_date as UTC.
            $params['expired_date'] = $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        }

        $paytypes = array_values(array_filter($this->paytypes, static fn(string $type): bool => preg_match('/^[a-z0-9_]{1,30}$/', $type) === 1));

        if ($paytypes !== []) {
            $params['paytypes'] = implode(',', array_unique($paytypes));
        }

        foreach ($this->extras as $key => $value) {
            $limit = self::EXTRAS[$key] ?? null;
            $value = $limit === null ? '' : self::shorten(trim($value), $limit);

            if ($value === '' || ($key === 'sender_country_code' && preg_match('/^\d{3}$/', $value) !== 1)) {
                continue;
            }

            // An optional link that is not a plain http(s) URL is dropped, not fatal.
            if ($key === 'product_url' && preg_match('#^https?://[^\s]+$#', $value) !== 1) {
                continue;
            }

            $params[$key] = $value;
        }

        return $params;
    }

    /**
     * Cuts on a character boundary, never inside a UTF-8 sequence.
     */
    public static function shorten(string $text, int $limit): string
    {
        if (preg_match('//u', $text) !== 1) {
            throw new DomainException('Text is not valid UTF-8.');
        }

        if (preg_match_all('/./us', $text) <= $limit) {
            return $text;
        }

        preg_match('/^.{' . $limit . '}/us', $text, $m);

        return rtrim($m[0]);
    }

    private static function url(string $url): string
    {
        if (strlen($url) > self::MAX_URL || preg_match('#^https?://[^\s]+$#', $url) !== 1) {
            throw new DomainException('URL is missing, too long or not http(s).');
        }

        return $url;
    }
}
