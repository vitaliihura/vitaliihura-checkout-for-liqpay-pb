<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Fluko\LiqPay\Frontend\MethodView;
use Fluko\LiqPay\Infrastructure\Languages;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * The LiqPay method in the Cart and Checkout blocks. The block shows the
 * title, the description and the test mode note; the order goes through process_payment() the
 * same way as in the classic checkout.
 */
final class BlocksIntegration extends AbstractPaymentMethodType
{
    public const SCRIPT = 'fluko-liqpay-checkout-block';

    /** @var string */
    protected $name = Gateway::ID;

    public function __construct(
        private readonly PluginInfo $info,
        private readonly \Closure $gateway,
    ) {}

    public function initialize(): void
    {
        $settings = get_option(Credentials::SETTINGS_OPTION, []);
        $this->settings = is_array($settings) ? $settings : [];
    }

    public function is_active(): bool
    {
        return ($this->settings['enabled'] ?? 'no') === 'yes';
    }

    /**
     * @return list<string>
     */
    public function get_payment_method_script_handles(): array
    {
        $file = $this->info->dir() . 'assets/dist/checkout-block.asset.php';
        $asset = is_readable($file) ? require $file : [];
        $asset = is_array($asset) ? $asset : [];

        wp_register_script(
            self::SCRIPT,
            $this->info->url() . 'assets/dist/checkout-block.js',
            is_array($asset['dependencies'] ?? null) ? $asset['dependencies'] : [],
            is_string($asset['version'] ?? null) ? $asset['version'] : $this->info->version,
            ['in_footer' => true],
        );
        wp_set_script_translations(self::SCRIPT, 'vitaliihura-checkout-for-liqpay', $this->info->dir() . 'languages');

        return [self::SCRIPT];
    }

    /**
     * @return array<string, mixed>
     */
    public function get_payment_method_data(): array
    {
        $gateway = ($this->gateway)();

        if (! $gateway instanceof Gateway) {
            return [];
        }

        $view = MethodView::args($gateway);

        return [
            'title' => html_entity_decode(wp_strip_all_tags($gateway->get_title()), ENT_QUOTES, 'UTF-8'),
            'description' => html_entity_decode(wp_strip_all_tags($gateway->get_description()), ENT_QUOTES, 'UTF-8'),
            'supports' => array_values(array_filter($gateway->supports, [$gateway, 'supports'])),
            'style' => $view['style'],
            'test' => $view['test'],
            'credit' => $view['credit'],
            'creditUrl' => $view['creditUrl'],
            'icon' => $gateway->iconStyle(),
            'iconUrl' => $gateway->iconUrl(),
            'iconHeight' => $gateway->iconHeight(),
            // The page language, sent back with the payment: the Store API
            // request itself may not carry it, see Languages::FIELD.
            'locale' => count(Languages::all()) > 1 ? determine_locale() : '',
        ];
    }
}
