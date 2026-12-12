<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\LiqPay;

use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Infrastructure\Security\SecretBox;

defined('ABSPATH') || exit;

/**
 * LiqPay keys for both modes. Each key is read from the first source that has
 * it: a constant in wp-config.php, an environment variable with the same
 * name, then the store. Public keys live in the gateway settings, private keys
 * in their own encrypted options with autoload off.
 *
 * Plugin 1.0.1 kept the private key as plain text in the gateway settings.
 * Schema step 4 moves it into the encrypted option. Until that step has run
 * the plain value is still read, so payments keep working right after the
 * update.
 */
final class Credentials
{
    public const SETTINGS_OPTION = 'woocommerce_pglp_liqpay_settings';

    private const SOURCES = [
        'live' => [
            'public' => ['constant' => 'FLUKO_LIQPAY_PUBLIC_KEY', 'store' => 'public_key', 'legacy' => ''],
            'private' => ['constant' => 'FLUKO_LIQPAY_PRIVATE_KEY', 'store' => 'fluko_liqpay_private_key', 'legacy' => 'private_key'],
        ],
        'test' => [
            'public' => ['constant' => 'FLUKO_LIQPAY_SANDBOX_PUBLIC_KEY', 'store' => 'sandbox_public_key', 'legacy' => ''],
            'private' => ['constant' => 'FLUKO_LIQPAY_SANDBOX_PRIVATE_KEY', 'store' => 'fluko_liqpay_sandbox_private_key', 'legacy' => 'sandbox_private_key'],
        ],
    ];

    private ?SecretBox $box = null;

    public function pair(Mode $mode): ?KeyPair
    {
        $public = $this->read($mode, 'public');
        $private = $this->read($mode, 'private');

        if ($public === null || $private === null) {
            return null;
        }

        try {
            return KeyPair::of($mode, $public[0], $private[0]);
        } catch (DomainException) {
            return null;
        }
    }

    /**
     * Where a key comes from: constant, env, option, legacy_setting, broken or none.
     *
     * @param 'public'|'private' $kind
     */
    public function source(Mode $mode, string $kind): string
    {
        if ($kind === 'private' && $this->read($mode, 'private') === null && $this->storedCiphertext($mode) !== '') {
            return 'broken';
        }

        return $this->read($mode, $kind)[1] ?? 'none';
    }

    /**
     * @param 'public'|'private' $kind
     */
    public function isLocked(Mode $mode, string $kind): bool
    {
        return in_array($this->source($mode, $kind), ['constant', 'env'], true);
    }

    /**
     * The public key as stored, for the settings screen; '' when not set.
     */
    public function publicKey(Mode $mode): string
    {
        return $this->read($mode, 'public')[0] ?? '';
    }

    /**
     * Last four characters of the private key for the settings screen, or ''.
     */
    public function privateHint(Mode $mode): string
    {
        return KeyPair::hint($this->read($mode, 'private')[0] ?? '');
    }

    public function storePrivate(Mode $mode, string $key): void
    {
        $key = trim($key);

        if ($key === '') {
            return;
        }

        update_option(self::SOURCES[$mode->value]['private']['store'], $this->box()->encrypt($key), false);
    }

    /**
     * Moves private keys that plugin 1.0.1 kept as plain text in the gateway
     * settings into the encrypted options and blanks the plain copies. The
     * settings option is autoloaded, so the plain key was read on every
     * request, and the first save of the settings form wiped it.
     *
     * A key already stored encrypted or set in wp-config.php wins, the plain
     * copy is then only removed. A key pasted into the field of the other mode
     * goes to the mode its prefix names.
     *
     * @return array<string, 'moved'|'removed'> Per settings field, for the log.
     */
    public function moveLegacyPrivateKeys(): array
    {
        $settings = get_option(self::SETTINGS_OPTION, []);

        if (! is_array($settings)) {
            return [];
        }

        $done = [];

        foreach (self::SOURCES as $names) {
            $field = $names['private']['legacy'];
            $value = is_string($settings[$field] ?? null) ? trim($settings[$field]) : '';

            if ($value === '') {
                continue;
            }

            $target = KeyPair::matchesMode(Mode::Live, $value) ? Mode::Live : Mode::Test;

            if ($this->storedCiphertext($target) === '' && ! $this->isLocked($target, 'private')) {
                $this->storePrivate($target, $value);
                $done[$field] = 'moved';
            } else {
                $done[$field] = 'removed';
            }

            $settings[$field] = '';
        }

        if ($done !== []) {
            update_option(self::SETTINGS_OPTION, $settings);
        }

        return $done;
    }

    public function deletePrivate(Mode $mode): void
    {
        delete_option(self::SOURCES[$mode->value]['private']['store']);
    }

    /**
     * Whether stored secrets use a key derived from the salts instead of
     * FLUKO_LIQPAY_ENCRYPTION_KEY. Site Health reports it.
     */
    public function usesDerivedEncryptionKey(): bool
    {
        return self::constant('FLUKO_LIQPAY_ENCRYPTION_KEY') === null;
    }

    /**
     * @param 'public'|'private' $kind
     * @return array{0: string, 1: string}|null Value and its source.
     */
    private function read(Mode $mode, string $kind): ?array
    {
        $names = self::SOURCES[$mode->value][$kind];

        $constant = self::constant($names['constant']);
        if ($constant !== null) {
            return [$constant, 'constant'];
        }

        $env = getenv($names['constant']);
        if (is_string($env) && trim($env) !== '') {
            return [trim($env), 'env'];
        }

        if ($kind === 'public') {
            $value = $this->setting($names['store']);

            return $value === '' ? null : [$value, 'option'];
        }

        $stored = $this->storedCiphertext($mode);
        if ($stored !== '') {
            $plain = $this->box()->decrypt($stored);

            return $plain === null || trim($plain) === '' ? null : [trim($plain), 'option'];
        }

        $legacy = $this->setting($names['legacy']);

        return $legacy === '' ? null : [$legacy, 'legacy_setting'];
    }

    private function storedCiphertext(Mode $mode): string
    {
        $value = get_option(self::SOURCES[$mode->value]['private']['store'], '');

        return is_string($value) ? $value : '';
    }

    private function setting(string $key): string
    {
        $settings = get_option(self::SETTINGS_OPTION, []);
        $value = is_array($settings) ? ($settings[$key] ?? '') : '';

        return is_string($value) ? trim($value) : '';
    }

    private function box(): SecretBox
    {
        if ($this->box === null) {
            $salt = (defined('LOGGED_IN_KEY') ? (string) LOGGED_IN_KEY : '') . (defined('LOGGED_IN_SALT') ? (string) LOGGED_IN_SALT : '');
            $this->box = SecretBox::fromEnvironment(self::constant('FLUKO_LIQPAY_ENCRYPTION_KEY'), $salt);
        }

        return $this->box;
    }

    private static function constant(string $name): ?string
    {
        if (! defined($name)) {
            return null;
        }

        $value = constant($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
