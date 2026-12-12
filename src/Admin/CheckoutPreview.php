<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Frontend\MethodView;
use Fluko\LiqPay\Frontend\StorefrontAssets;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * A storefront page with nothing but the LiqPay method, shown in a frame on
 * the Settings tab. It loads the stylesheets of the active theme and of
 * WooCommerce and prints the method in the markup of the store checkout,
 * block or classic, so the preview looks the way customers see it. The
 * settings screen sends unsaved values in with postMessage.
 */
final class CheckoutPreview implements RunsInSafeMode
{
    public const QUERY = 'fluko-liqpay-preview';
    private const NONCE = 'fluko_liqpay_preview';

    /**
     * @param \Closure(): Gateway $gateway
     */
    public function __construct(
        private readonly PluginInfo $info,
        private readonly MethodView $view,
        private readonly \Closure $gateway,
    ) {}

    public function register(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only switches the toolbar off; the page itself checks the nonce.
        if (! isset($_GET[self::QUERY])) {
            return;
        }

        add_filter('show_admin_bar', '__return_false');
        add_action('template_redirect', [$this, 'render'], 0);
    }

    public static function url(): string
    {
        return add_query_arg([self::QUERY => '1', '_wpnonce' => wp_create_nonce(self::NONCE)], home_url('/'));
    }

    public function render(): void
    {
        $nonce = isset($_GET['_wpnonce']) ? sanitize_text_field(wp_unslash($_GET['_wpnonce'])) : '';

        if (! current_user_can($this->info->capability) || wp_verify_nonce($nonce, self::NONCE) === false) {
            wp_die(esc_html__('This preview is only for shop managers.', 'vitaliihura-checkout-for-liqpay'), '', ['response' => 403]);
        }

        nocache_headers();
        $gateway = ($this->gateway)();
        $block = $this->blockCheckout();

        add_action('wp_enqueue_scripts', function () use ($block): void {
            (new StorefrontAssets($this->info))->enqueue();

            // The stylesheets the real checkout loads; handles that do not exist are skipped.
            $styles = $block ? ['wc-blocks-style', 'wc-blocks-packages-style', 'wc-blocks-style-checkout'] : ['woocommerce-layout', 'woocommerce-general', 'woocommerce-smallscreen'];
            foreach ($styles as $handle) {
                if (wp_style_is($handle, 'registered')) {
                    wp_enqueue_style($handle);
                }
            }

            $file = $this->info->dir() . 'assets/dist/checkout-preview.asset.php';
            $asset = is_readable($file) ? require $file : [];
            $asset = is_array($asset) ? $asset : [];
            wp_enqueue_script('fluko-liqpay-checkout-preview', $this->info->url() . 'assets/dist/checkout-preview.js', [StorefrontAssets::HANDLE], is_string($asset['version'] ?? null) ? $asset['version'] : $this->info->version, ['in_footer' => true]);
            wp_localize_script('fluko-liqpay-checkout-preview', 'flukoLiqpayPreview', ['admin' => self::origin(admin_url())]);
        }, 20);

        // The frame document gets its own title; a theme with title-tag support
        // would add a second one through wp_head().
        remove_action('wp_head', '_wp_render_title_tag', 1);

        $args = MethodView::args($gateway);
        $title = $gateway->get_title();
        // The saved icon: built by the gateway from its own markup or an escaped image URL.
        $icon = $gateway->get_icon();
        $content = $this->view->render($args, true);

        // phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- $content comes from the escaped template.
        ?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title><?php esc_html_e('Preview of the LiqPay method at checkout', 'vitaliihura-checkout-for-liqpay'); ?></title>
    <?php wp_head(); ?>
    <style>html { overflow: hidden; } html, body { margin: 0 !important; min-height: 0 !important; } .fluko-liqpay-preview { padding: 16px; } .fluko-liqpay-preview fieldset { margin: 0; padding: 0; border: 0; }</style>
</head>
<body <?php body_class('woocommerce-checkout woocommerce-page'); ?>>
<div class="fluko-liqpay-preview" data-fluko-preview-root>
        <?php if ($block) : ?>
    <div class="wp-block-woocommerce-checkout wc-block-checkout">
        <div class="wc-block-components-main wc-block-checkout__main">
            <fieldset class="wc-block-checkout__payment-method wc-block-components-checkout-step">
                <div class="wc-block-components-checkout-step__content">
                    <div class="wc-block-components-radio-control wc-block-components-radio-control--highlight-checked wc-block-components-radio-control--highlight-checked--first-selected wc-block-components-radio-control--highlight-checked--last-selected">
                        <div class="wc-block-components-radio-control-accordion-option wc-block-components-radio-control-accordion-option--checked-option-highlighted">
                            <label class="wc-block-components-radio-control__option wc-block-components-radio-control__option-checked" for="fluko-liqpay-preview-radio">
                                <input id="fluko-liqpay-preview-radio" class="wc-block-components-radio-control__input" type="radio" checked tabindex="-1">
                                <div class="wc-block-components-radio-control__option-layout">
                                    <div class="wc-block-components-radio-control__label-group">
                                        <span class="wc-block-components-radio-control__label"><span class="fluko-liqpay-label"><span data-fluko-preview-title><?php echo esc_html($title); ?></span><?php echo $icon; ?></span></span>
                                    </div>
                                </div>
                            </label>
                            <div class="wc-block-components-radio-control-accordion-content" data-fluko-preview-content><?php echo $content; ?></div>
                        </div>
                    </div>
                </div>
            </fieldset>
        </div>
    </div>
        <?php else : ?>
    <div class="woocommerce">
        <form class="checkout woocommerce-checkout" onsubmit="return false">
            <div id="payment" class="woocommerce-checkout-payment">
                <ul class="wc_payment_methods payment_methods methods">
                    <li class="wc_payment_method payment_method_<?php echo esc_attr(Gateway::ID); ?>">
                        <?php if ($this->enabledGateways() > 1) : ?>
                        <input id="fluko-liqpay-preview-radio" type="radio" class="input-radio" checked tabindex="-1">
                        <?php endif; ?>
                        <label for="fluko-liqpay-preview-radio"><span data-fluko-preview-title><?php echo esc_html($title); ?></span> <?php echo $icon; ?></label>
                        <div class="payment_box payment_method_<?php echo esc_attr(Gateway::ID); ?>" data-fluko-preview-content><?php echo $content; ?></div>
                    </li>
                </ul>
            </div>
        </form>
    </div>
        <?php endif; ?>
</div>
        <?php wp_footer(); ?>
</body>
</html>
        <?php
        // phpcs:enable
        exit;
    }

    /**
     * The classic checkout hides the radio button when the store has one
     * payment method, and so does the preview.
     */
    private function enabledGateways(): int
    {
        if (! function_exists('WC')) {
            return 1;
        }

        $enabled = array_filter(WC()->payment_gateways()->payment_gateways(), static fn($gateway): bool => $gateway instanceof \WC_Payment_Gateway && $gateway->enabled === 'yes');

        return count($enabled);
    }

    /**
     * The block preview when the checkout page holds the Checkout block,
     * the classic one for the shortcode.
     */
    private function blockCheckout(): bool
    {
        $page = function_exists('wc_get_page_id') ? wc_get_page_id('checkout') : 0;

        return $page > 0 && has_block('woocommerce/checkout', (string) get_post_field('post_content', $page));
    }

    public static function origin(string $url): string
    {
        $parts = wp_parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
