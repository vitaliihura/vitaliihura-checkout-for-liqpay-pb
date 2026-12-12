<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\Module;
use Fluko\LiqPay\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Storefront CSS and JS, loaded only on the checkout, order-pay and
 * order-received pages where the plugin prints anything.
 */
final class StorefrontAssets implements Module
{
    public const HANDLE = 'fluko-liqpay-storefront';

    public function __construct(private readonly PluginInfo $info) {}

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'maybeEnqueue']);
        // The block editor draws the Checkout block with the same markup, in
        // an iframe for block themes; enqueue_block_assets reaches it there.
        add_action('enqueue_block_assets', [$this, 'editorStyle']);
    }

    public function editorStyle(): void
    {
        if (is_admin()) {
            wp_enqueue_style(self::HANDLE, $this->info->url() . 'assets/dist/storefront.css', [], $this->version());
            wp_style_add_data(self::HANDLE, 'rtl', 'replace');
        }
    }

    public function maybeEnqueue(): void
    {
        if ((function_exists('is_checkout') && is_checkout()) || self::hasCheckoutBlock()) {
            $this->enqueue();
        }
    }

    /**
     * A page with the Checkout block that is not the store's checkout page,
     * for example its translation made by Polylang without its WooCommerce
     * add-on: is_checkout() does not know it, the method still shows there.
     */
    private static function hasCheckoutBlock(): bool
    {
        return is_singular() && has_block('woocommerce/checkout', (int) get_queried_object_id());
    }

    public function enqueue(): void
    {
        $file = $this->info->dir() . 'assets/dist/storefront.asset.php';
        $asset = is_readable($file) ? require $file : [];
        $asset = is_array($asset) ? $asset : [];
        $deps = array_values(array_filter(array_map('strval', (array) ($asset['dependencies'] ?? [])), static fn(string $d): bool => $d !== ''));
        $version = $this->version();

        $style = $this->styleMode();

        /**
         * Filters whether the plugin loads its storefront CSS. The none look
         * loads none; markup, classes and icon sizes stay for the theme.
         *
         * @since 2.0.0
         *
         * @param bool   $enqueue Whether to load the CSS.
         * @param string $style   theme, brand or none.
         */
        if ((bool) apply_filters('fluko_liqpay_enqueue_styles', $style !== 'none', $style)) {
            wp_enqueue_style(self::HANDLE, $this->info->url() . 'assets/dist/storefront.css', [], $version);
            wp_style_add_data(self::HANDLE, 'rtl', 'replace');
            $this->themeValues();
            $this->themeAdapter($style, $version);
        }

        wp_enqueue_script(self::HANDLE, $this->info->url() . 'assets/dist/storefront.js', $deps, $version, ['in_footer' => true, 'strategy' => 'defer']);
        wp_set_script_translations(self::HANDLE, 'vitaliihura-checkout-for-liqpay', $this->info->dir() . 'languages');
    }

    /**
     * Block themes: the theme's own button colour and corner, read from
     * theme.json, instead of guessing preset slugs that mean something else
     * in every theme. Classic themes rely on inherited colour and size.
     */
    private function themeValues(): void
    {
        if (! wp_theme_has_theme_json()) {
            return;
        }

        $accent = self::cssValue(wp_get_global_styles(['elements', 'button', 'color', 'background']));
        $radius = self::cssValue(wp_get_global_styles(['elements', 'button', 'border', 'radius']));
        $css = '';

        if ($accent !== '') {
            $css .= '--fluko-liqpay-accent: var(--fluko-accent, ' . $accent . ');';
        }

        if ($radius !== '') {
            $css .= '--fluko-liqpay-radius: var(--fluko-radius, ' . $radius . ');';
        }

        if ($css !== '') {
            wp_add_inline_style(self::HANDLE, ':where([data-fluko-style="theme"]) { ' . $css . ' }');
        }
    }

    /**
     * Optional fine-tuning for a theme, chosen by the parent theme folder.
     * No adapter ships: the theme look passed visual checks in nine themes
     * without one. A store or a theme adds its own through the filter.
     */
    private function themeAdapter(string $style, string $version): void
    {
        /**
         * Filters the theme adapters: parent theme folder => stylesheet URL,
         * loaded after the plugin CSS in the theme look.
         *
         * @since 2.0.0
         *
         * @param array<string, string> $adapters
         */
        $adapters = apply_filters('fluko_liqpay_theme_adapters', []);
        $template = get_template();

        if ($style !== 'theme' || ! is_array($adapters) || ! is_string($adapters[$template] ?? null) || $adapters[$template] === '') {
            return;
        }

        wp_enqueue_style(self::HANDLE . '-theme-' . sanitize_key($template), esc_url_raw($adapters[$template]), [self::HANDLE], $version);
    }

    /**
     * A theme.json value as CSS: "var:preset|color|contrast" becomes
     * var(--wp--preset--color--contrast), plain values are limited to colour
     * and length syntax.
     *
     * @param mixed $value
     */
    public static function cssValue($value): string
    {
        if (! is_string($value) || $value === '') {
            return '';
        }

        if (str_starts_with($value, 'var:')) {
            $parts = array_filter(array_map('sanitize_key', explode('|', substr($value, 4))));

            return $parts === [] ? '' : 'var(--wp--' . implode('--', $parts) . ')';
        }

        return preg_match('/^[#a-zA-Z0-9(),.%\s-]+$/', $value) === 1 ? $value : '';
    }

    private function styleMode(): string
    {
        $settings = get_option('woocommerce_' . Gateway::ID . '_settings', []);

        return MethodView::style(is_array($settings) && is_string($settings['style_mode'] ?? null) ? $settings['style_mode'] : 'theme');
    }

    private function version(): string
    {
        $file = $this->info->dir() . 'assets/dist/storefront.asset.php';
        $asset = is_readable($file) ? require $file : [];

        return is_array($asset) && is_string($asset['version'] ?? null) ? $asset['version'] : $this->info->version;
    }
}
