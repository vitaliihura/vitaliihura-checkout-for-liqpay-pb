<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Infrastructure\LiqPay\Client;
use Fluko\LiqPay\Infrastructure\LiqPay\ClientException;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Checks the keys of each mode with a Status API request for a reference
 * that cannot exist. LiqPay answers payment_not_found only when it accepted
 * the public key and the signature, so no payment is needed for the check.
 */
final class ConnectionCheck implements RunsInSafeMode
{
    public const ACTION = 'fluko_liqpay_check_connection';
    public const OPTION = 'fluko_liqpay_connection';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly Credentials $credentials,
        private readonly Client $client,
    ) {}

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
    }

    public function handle(): void
    {
        check_admin_referer(self::ACTION);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to do this.', 'vitaliihura-checkout-for-liqpay'), '', ['response' => 403]);
        }

        $results = $this->run();

        if ($results === []) {
            Flash::add('warning', __('There are no keys to check yet. Add them on the Settings tab.', 'vitaliihura-checkout-for-liqpay'));
        }

        foreach ($results as $mode => $result) {
            Flash::add($result['state'] === 'ok' ? 'success' : 'error', self::describe(Mode::from($mode), $result));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above.
        $tab = isset($_POST['tab']) ? sanitize_key(wp_unslash($_POST['tab'])) : '';
        wp_safe_redirect($this->info->settingsUrl($tab === 'overview' ? '' : $tab));
        exit;
    }

    /**
     * @return array<string, array{state: string, code: string, at: int}>
     */
    public function run(): array
    {
        $results = [];

        foreach (Mode::cases() as $mode) {
            $keys = $this->credentials->pair($mode);

            if ($keys === null) {
                continue;
            }

            try {
                $answer = $this->client->status($keys, 'fluko-check-' . strtolower(wp_generate_password(10, false)));
                $code = (string) ($answer['err_code'] ?? $answer['code'] ?? '');
                $state = $code === 'payment_not_found' ? 'ok' : 'error';
            } catch (ClientException $error) {
                $code = 'unreachable';
                $state = 'error';
            }

            $results[$mode->value] = ['state' => $state, 'code' => $state === 'ok' ? '' : substr($code, 0, 60), 'at' => time()];
        }

        update_option(self::OPTION, $results, false);

        return $results;
    }

    /**
     * Last results; a mode is missing when its keys were never checked.
     *
     * @return array<string, array{state: string, code: string, at: int}>
     */
    public function results(): array
    {
        $stored = get_option(self::OPTION, []);
        $results = [];

        foreach (is_array($stored) ? $stored : [] as $mode => $result) {
            if (is_array($result) && isset($result['state'])) {
                $results[(string) $mode] = ['state' => (string) $result['state'], 'code' => (string) ($result['code'] ?? ''), 'at' => (int) ($result['at'] ?? 0)];
            }
        }

        return $results;
    }

    /**
     * @param array{state: string, code: string, at: int} $result
     */
    public static function describe(Mode $mode, array $result): string
    {
        $live = $mode === Mode::Live;

        if ($result['state'] === 'ok') {
            return $live
                ? __('LiqPay accepted the live keys.', 'vitaliihura-checkout-for-liqpay')
                : __('LiqPay accepted the sandbox keys.', 'vitaliihura-checkout-for-liqpay');
        }

        return match ($result['code']) {
            'invalid_signature' => $live
                ? __('LiqPay rejected the live private key: the signature does not match. Copy the private key again from the LiqPay account.', 'vitaliihura-checkout-for-liqpay')
                : __('LiqPay rejected the sandbox private key: the signature does not match. Copy the private key again from the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'public_key_not_found' => $live
                ? __('LiqPay does not know the live public key. Copy it again from the LiqPay account.', 'vitaliihura-checkout-for-liqpay')
                : __('LiqPay does not know the sandbox public key. Copy it again from the LiqPay account.', 'vitaliihura-checkout-for-liqpay'),
            'unreachable' => __('LiqPay did not answer. Check that the server can reach www.liqpay.ua and try again.', 'vitaliihura-checkout-for-liqpay'),
            /* translators: %s: LiqPay error code. */
            default => sprintf(__('LiqPay refused the keys with the error %s.', 'vitaliihura-checkout-for-liqpay'), $result['code']),
        };
    }
}
