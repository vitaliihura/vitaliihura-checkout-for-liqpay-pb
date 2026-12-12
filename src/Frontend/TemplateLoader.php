<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Storefront markup lives in templates/ and a theme can replace any file by
 * copying it to <theme>/vitaliihura-checkout-for-liqpay/<name>.php, the same way WooCommerce
 * templates are overridden.
 */
final class TemplateLoader
{
    public function __construct(private readonly PluginInfo $info) {}

    /**
     * @param array<string, mixed> $args Variables the template receives.
     */
    public function render(string $name, array $args = []): string
    {
        $file = $this->locate($name);

        if ($file === '') {
            return '';
        }

        ob_start();
        (static function (string $__file, array $__args): void {
            // phpcs:ignore WordPress.PHP.DontExtract.extract_extract -- templates read their arguments as variables, as in WooCommerce.
            extract($__args, EXTR_SKIP);
            include $__file;
        })($file, $args);

        return (string) ob_get_clean();
    }

    public function locate(string $name): string
    {
        // Names may hold one folder level, as WooCommerce templates do: order-pay/redirect.
        $parts = array_filter(array_map('sanitize_file_name', explode('/', $name)), static fn(string $part): bool => $part !== '' && $part !== '.' && $part !== '..');
        $name = implode('/', $parts) . '.php';
        $theme = locate_template(['vitaliihura-checkout-for-liqpay/' . $name]);
        $file = $theme !== '' ? $theme : $this->info->dir() . 'templates/' . $name;

        /**
         * Filters the template file used for a storefront part.
         *
         * @since 0.1.0
         *
         * @param string $file Absolute path to the template.
         * @param string $name Template name with the .php extension.
         */
        $file = (string) apply_filters('fluko_liqpay_template', $file, $name);

        return is_readable($file) ? $file : '';
    }
}
