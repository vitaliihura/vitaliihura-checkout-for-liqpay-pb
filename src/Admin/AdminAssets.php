<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Kernel\Admin\AdminUi;
use Fluko\LiqPay\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Styles and the small script of the plugin screens: the plugin page and the
 * LiqPay box on the order screen.
 */
final class AdminAssets
{
    public const HANDLE = 'fluko-liqpay-admin';

    public static function enqueue(PluginInfo $info, AdminUi $adminUi): void
    {
        $adminUi->enqueue();
        $asset = self::asset($info, 'admin');

        // The build writes admin.css only when the plugin has styles of its own.
        if (is_readable($info->dir() . 'assets/dist/admin.css')) {
            wp_enqueue_style(self::HANDLE, $info->url() . 'assets/dist/admin.css', [AdminUi::HANDLE], $asset['version']);
        }

        wp_enqueue_script(self::HANDLE, $info->url() . 'assets/dist/admin.js', $asset['dependencies'], $asset['version'], ['in_footer' => true]);
        wp_localize_script(self::HANDLE, 'flukoLiqpayAdmin', [
            'copied' => __('Copied', 'vitaliihura-checkout-for-liqpay'),
            'checkUrl' => rest_url('fluko-liqpay/v1/orders/%d/check-status'),
            'nonce' => wp_create_nonce('wp_rest'),
            'checking' => __('Checking...', 'vitaliihura-checkout-for-liqpay'),
            'checkFailed' => __('The check failed. Try again later.', 'vitaliihura-checkout-for-liqpay'),
        ]);
    }

    /**
     * Version and dependencies written by the build next to each bundle.
     *
     * @return array{dependencies: list<non-empty-string>, version: string}
     */
    private static function asset(PluginInfo $info, string $name): array
    {
        $file = $info->dir() . 'assets/dist/' . $name . '.asset.php';
        $asset = is_readable($file) ? require $file : [];

        return [
            'dependencies' => is_array($asset) && isset($asset['dependencies']) ? array_values(array_filter(array_map('strval', (array) $asset['dependencies']), static fn(string $d): bool => $d !== '')) : [],
            'version' => is_array($asset) && isset($asset['version']) ? (string) $asset['version'] : $info->version,
        ];
    }
}
