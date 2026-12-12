<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Fluko\LiqPay\Kernel\RunsInSafeMode;
use Fluko\LiqPay\Kernel\PluginInfo;

defined('ABSPATH') || exit;

/**
 * Declares what the plugin supports.
 *
 * Without these declarations WooCommerce warns the shop owner that the plugin
 * is incompatible, which reads as abandoned even when everything works.
 * Kept in safe mode for the same reason.
 */
final class Compatibility implements RunsInSafeMode
{
    public function __construct(private readonly PluginInfo $info) {}

    public function register(): void
    {
        add_action('before_woocommerce_init', [$this, 'declareSupport']);
    }

    public function declareSupport(): void
    {
        if (! class_exists(FeaturesUtil::class)) {
            return;
        }

        $file = $this->info->file;

        FeaturesUtil::declare_compatibility('custom_order_tables', $file);
        FeaturesUtil::declare_compatibility('cart_checkout_blocks', $file);
    }
}
