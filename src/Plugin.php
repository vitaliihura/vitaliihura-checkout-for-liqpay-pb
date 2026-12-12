<?php

declare(strict_types=1);

namespace Fluko\LiqPay;

use Fluko\LiqPay\Kernel\Container;
use Fluko\LiqPay\Kernel\ErrorGuard;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;
use Fluko\LiqPay\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Entry point. The only static instance in the plugin: everything else gets
 * its dependencies through the constructor.
 */
final class Plugin
{
    private static ?self $instance = null;

    private bool $booted = false;

    private function __construct(private readonly Container $container) {}

    public static function instance(?string $file = null): self
    {
        if (self::$instance === null) {
            if ($file === null) {
                throw new \LogicException('The plugin file is required on first call.');
            }

            self::$instance = new self(Services::container($file));
        }

        return self::$instance;
    }

    public function container(): Container
    {
        return $this->container;
    }

    public function info(): PluginInfo
    {
        return $this->container->get(PluginInfo::class);
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        $guard = $this->container->get(ErrorGuard::class);
        $safeMode = $this->container->get(SafeMode::class)->active();

        foreach (Services::modules($this->info()) as $id) {
            if ($safeMode && ! is_subclass_of($id, RunsInSafeMode::class)) {
                continue;
            }

            // One failing module is switched off, the others keep working.
            $guard->boot($id, fn() => $this->container->get($id)->register());
        }

        // Only an administrator looks at a failed start, so the storefront
        // does not pay a query to clear its record.
        if (is_admin() && get_option('fluko_liqpay_boot_failure') !== false) {
            delete_option('fluko_liqpay_boot_failure');
        }

        /**
         * Fires once the plugin has wired itself up.
         *
         * Add-ons hook here instead of reaching into the plugin internals.
         *
         * @since 0.1.0
         *
         * @param Plugin $plugin The booted plugin instance.
         */
        do_action('fluko_liqpay_loaded', $this);
    }
}
