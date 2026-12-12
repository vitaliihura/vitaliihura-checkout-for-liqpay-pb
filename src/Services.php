<?php

declare(strict_types=1);

namespace Fluko\LiqPay;

use Fluko\LiqPay\Kernel\Admin\AdminUi;
use Fluko\LiqPay\Kernel\Admin\Diagnostics;
use Fluko\LiqPay\Kernel\Container;
use Fluko\LiqPay\Kernel\Kernel;
use Fluko\LiqPay\Kernel\Log\DebugMode;
use Fluko\LiqPay\Kernel\Log\Logger;
use Fluko\LiqPay\Kernel\Module;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\Privacy;
use Fluko\LiqPay\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * Every service of the plugin and the order modules start in. Adding a
 * feature means one factory here and one line in modules().
 */
final class Services
{
    public static function container(string $file): Container
    {
        $info = new PluginInfo(
            file: $file,
            version: VERSION,
            slug: 'vitaliihura-checkout-for-liqpay',
            name: 'Fluko Payments with LiqPay for WooCommerce',
            capability: 'manage_woocommerce',
            woo: true,
            settingsPage: Admin\SettingsPage::SLUG,
        );

        $c = new Container();

        Kernel::register($c, $info, logKeys: []);
        // The policy text also names the payment event log kept by the plugin.
        $c->set(Privacy::class, static fn() => new Privacy($info, static fn(): array => [
            sprintf(
                /* translators: %d: number of days. */
                _n(
                    'Callbacks, status checks and refunds are kept in a separate payment event log with order and payment IDs and LiqPay statuses. Its entries are deleted after %d day.',
                    'Callbacks, status checks and refunds are kept in a separate payment event log with order and payment IDs and LiqPay statuses. Its entries are deleted after %d days.',
                    Infrastructure\Order\EventStore::KEEP_DAYS,
                    'vitaliihura-checkout-for-liqpay',
                ),
                Infrastructure\Order\EventStore::KEEP_DAYS,
            ),
            __('When a customer pays with LiqPay, the order number, amount, currency, payment purpose and the store addresses for the return and the payment notification are sent to LiqPay, a service of JSC CB PrivatBank. The billing name and address and the product names are sent only if the store turns this on in the plugin settings. Card details are entered on the LiqPay page; the store does not receive them.', 'vitaliihura-checkout-for-liqpay'),
            __('The order keeps the LiqPay payment ID, the payment status, the masked card number and the issuing bank. The masked card and the bank are included in the personal data export of the order and are removed when the order personal data is erased.', 'vitaliihura-checkout-for-liqpay'),
        ]));

        $c->set(Infrastructure\Schema\Migrator::class, static fn(Container $c) => new Infrastructure\Schema\Migrator(
            $c->get(Logger::class),
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\StatusPoller::class),
        ));
        $c->set(Frontend\TemplateLoader::class, static fn(Container $c) => new Frontend\TemplateLoader(
            $c->get(PluginInfo::class),
        ));
        $c->set(Api\StatusController::class, static fn(Container $c) => new Api\StatusController(
            $c->get(PluginInfo::class),
            $c->get(SafeMode::class),
            $c->get(DebugMode::class),
            $c->get(Logger::class),
        ));
        $c->set(Domain\StateMachine::class, static fn() => new Domain\StateMachine());
        $c->set(Infrastructure\LiqPay\Credentials::class, static fn() => new Infrastructure\LiqPay\Credentials());
        $c->set(Infrastructure\LiqPay\Breaker::class, static fn() => new Infrastructure\LiqPay\Breaker());
        $c->set(Infrastructure\LiqPay\Client::class, static fn(Container $c) => new Infrastructure\LiqPay\Client(
            $c->get(Logger::class),
            $c->get(Infrastructure\LiqPay\Breaker::class),
            new Infrastructure\LiqPay\Breaker(Infrastructure\LiqPay\Breaker::BACKGROUND),
        ));
        $c->set(Infrastructure\Order\EventStore::class, static fn() => new Infrastructure\Order\EventStore());
        $c->set(Infrastructure\Order\OrderLock::class, static fn() => new Infrastructure\Order\OrderLock());
        $c->set(Infrastructure\Order\PaymentApplier::class, static fn() => new Infrastructure\Order\PaymentApplier());
        $c->set(Infrastructure\Order\AdminNotifier::class, static fn() => new Infrastructure\Order\AdminNotifier());
        $c->set(Infrastructure\Order\NotificationHandler::class, static fn(Container $c) => new Infrastructure\Order\NotificationHandler(
            $c->get(Infrastructure\Order\OrderLock::class),
            $c->get(Infrastructure\Order\EventStore::class),
            $c->get(Domain\StateMachine::class),
            $c->get(Infrastructure\Order\PaymentApplier::class),
            $c->get(Logger::class),
        ));
        $c->set(Api\CallbackController::class, static fn(Container $c) => new Api\CallbackController(
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\Order\NotificationHandler::class),
            $c->get(Logger::class),
        ));
        $c->set(Infrastructure\LegacyHooks::class, static fn(Container $c) => new Infrastructure\LegacyHooks(
            $c->get(Logger::class),
        ));
        $c->set(Infrastructure\StatusPoller::class, static fn(Container $c) => new Infrastructure\StatusPoller(
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\LiqPay\Client::class),
            $c->get(Infrastructure\Order\NotificationHandler::class),
            $c->get(Logger::class),
        ));
        $c->set(Admin\OrderPaymentBox::class, static fn(Container $c) => new Admin\OrderPaymentBox(
            $c->get(PluginInfo::class),
            $c->get(AdminUi::class),
        ));
        $c->set(Infrastructure\Order\PaymentPrivacy::class, static fn() => new Infrastructure\Order\PaymentPrivacy());
        $c->set(Api\OrderStatusController::class, static fn(Container $c) => new Api\OrderStatusController(
            $c->get(Infrastructure\StatusPoller::class),
        ));
        $c->set(Infrastructure\Order\Refunder::class, static fn(Container $c) => new Infrastructure\Order\Refunder(
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\LiqPay\Client::class),
            $c->get(Infrastructure\Order\OrderLock::class),
            $c->get(Infrastructure\Order\EventStore::class),
            $c->get(Logger::class),
        ));
        $c->set(Infrastructure\WooCommerce\Gateway::class, static fn(Container $c) => new Infrastructure\WooCommerce\Gateway(
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\LiqPay\Client::class),
            $c->get(Domain\StateMachine::class),
            $c->get(Infrastructure\Order\NotificationHandler::class),
            $c->get(Infrastructure\Order\Refunder::class),
            $c->get(Logger::class),
            $c->get(Frontend\MethodView::class),
        ));
        $c->set(Frontend\MethodView::class, static fn(Container $c) => new Frontend\MethodView(
            $c->get(Frontend\TemplateLoader::class),
        ));
        $c->set(Frontend\StorefrontAssets::class, static fn(Container $c) => new Frontend\StorefrontAssets(
            $c->get(PluginInfo::class),
        ));
        $c->set(Frontend\CheckoutLanguage::class, static fn() => new Frontend\CheckoutLanguage());
        $c->set(Admin\CheckoutPreview::class, static fn(Container $c) => new Admin\CheckoutPreview(
            $c->get(PluginInfo::class),
            $c->get(Frontend\MethodView::class),
            static fn(): Infrastructure\WooCommerce\Gateway => $c->get(Infrastructure\WooCommerce\Gateway::class),
        ));
        $c->set(Infrastructure\WooCommerce\CheckoutBuilder::class, static fn(Container $c) => new Infrastructure\WooCommerce\CheckoutBuilder(
            $c->get(Infrastructure\Order\OrderLock::class),
        ));
        $c->set(Frontend\PaymentForm::class, static fn(Container $c) => new Frontend\PaymentForm(
            $c->get(Frontend\TemplateLoader::class),
            $c->get(Infrastructure\WooCommerce\CheckoutBuilder::class),
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Logger::class),
        ));
        $c->set(Frontend\ReturnPage::class, static fn(Container $c) => new Frontend\ReturnPage(
            $c->get(Frontend\TemplateLoader::class),
        ));
        // WooCommerce builds its gateway list late, so the gateway is handed over lazily.
        $gateway = static fn(): Infrastructure\WooCommerce\Gateway => $c->get(Infrastructure\WooCommerce\Gateway::class);
        $c->set(Infrastructure\WooCommerce\Payments::class, static fn(Container $c) => new Infrastructure\WooCommerce\Payments(
            $gateway,
            $c->get(Frontend\PaymentForm::class),
            $c->get(Frontend\ReturnPage::class),
            static fn() => new Infrastructure\WooCommerce\BlocksIntegration($c->get(PluginInfo::class), $gateway),
        ));
        $c->set(Infrastructure\WooCommerce\Compatibility::class, static fn(Container $c) => new Infrastructure\WooCommerce\Compatibility(
            $c->get(PluginInfo::class),
        ));
        $c->set(Admin\ConnectionCheck::class, static fn(Container $c) => new Admin\ConnectionCheck(
            $c->get(PluginInfo::class),
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Infrastructure\LiqPay\Client::class),
        ));
        $c->set(Admin\GatewaySettingsTab::class, static fn(Container $c) => new Admin\GatewaySettingsTab(
            $c->get(PluginInfo::class),
            $gateway,
            $c->get(Infrastructure\LiqPay\Credentials::class),
            $c->get(Admin\ConnectionCheck::class),
        ));
        $c->set(Admin\OrdersFilter::class, static fn() => new Admin\OrdersFilter());
        $c->set(Admin\SettingsPage::class, static fn(Container $c) => new Admin\SettingsPage(
            $c->get(PluginInfo::class),
            $c->get(AdminUi::class),
            $c->get(SafeMode::class),
            new Admin\NoticesPanel(),
            new Admin\OverviewTab($gateway, $c->get(Infrastructure\LiqPay\Credentials::class), $c->get(Admin\ConnectionCheck::class)),
            $c->get(Admin\GatewaySettingsTab::class),
            new Admin\DiagnosticsTab($c->get(Diagnostics::class), $c->get(Infrastructure\LiqPay\Credentials::class)),
            new Admin\LogTab($c->get(Infrastructure\Order\EventStore::class), $c->get(Diagnostics::class)),
        ));

        return $c;
    }

    /**
     * @return list<class-string<Module>>
     */
    public static function modules(PluginInfo $info): array
    {
        return [
            ...Kernel::modules($info),
            Infrastructure\Schema\Migrator::class,
            Infrastructure\WooCommerce\Compatibility::class,
            Infrastructure\WooCommerce\Payments::class,
            Frontend\StorefrontAssets::class,
            Frontend\CheckoutLanguage::class,
            Admin\CheckoutPreview::class,
            Infrastructure\Order\EventStore::class,
            Infrastructure\Order\AdminNotifier::class,
            Infrastructure\StatusPoller::class,
            Infrastructure\LegacyHooks::class,
            Api\CallbackController::class,
            Api\OrderStatusController::class,
            Infrastructure\Order\PaymentPrivacy::class,
            Admin\OrderPaymentBox::class,
            Admin\ConnectionCheck::class,
            Admin\GatewaySettingsTab::class,
            Admin\OrdersFilter::class,
            Admin\SettingsPage::class,
            Api\StatusController::class,
        ];
    }
}
