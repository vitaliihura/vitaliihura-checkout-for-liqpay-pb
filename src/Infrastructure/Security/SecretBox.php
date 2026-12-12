<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\Security;

defined('ABSPATH') || exit;

/**
 * Encrypts secrets stored in options with libsodium secretbox and a random
 * nonce per write. WordPress ships sodium_compat, so it works without the
 * PHP extension too. The `fk1:` prefix names the scheme, so a later move to
 * a core secrets API can tell old values apart.
 *
 * This protects a leaked database dump. Anyone who can read wp-config.php can
 * read the key as well.
 */
final class SecretBox
{
    public const PREFIX = 'fk1:';

    /**
     * @param string $key 32 raw bytes.
     */
    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('Encryption key must be 32 bytes.');
        }
    }

    /**
     * FLUKO_LIQPAY_ENCRYPTION_KEY (base64 of 32 bytes) when set, otherwise a
     * key derived from the WordPress logged-in salts, which rotating salts
     * breaks. Site Health reports the weaker mode.
     */
    public static function fromEnvironment(?string $configuredKey, string $saltMaterial): self
    {
        if ($configuredKey !== null && $configuredKey !== '') {
            $raw = base64_decode($configuredKey, true);

            if ($raw !== false && strlen($raw) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                return new self($raw);
            }
        }

        if ($saltMaterial === '') {
            throw new \InvalidArgumentException('No key material for secret encryption.');
        }

        return new self(hash_hkdf('sha256', $saltMaterial, SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'fluko-liqpay-secrets'));
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    /**
     * Null when the value is not ours or the key changed. Never throws, so a
     * broken secret hides the payment method instead of breaking the site.
     */
    public function decrypt(string $stored): ?string
    {
        if (! str_starts_with($stored, self::PREFIX)) {
            return null;
        }

        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);

        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }

        try {
            $plain = sodium_crypto_secretbox_open(
                substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
                $this->key,
            );
        } catch (\SodiumException) {
            return null;
        }

        return $plain === false ? null : $plain;
    }
}
