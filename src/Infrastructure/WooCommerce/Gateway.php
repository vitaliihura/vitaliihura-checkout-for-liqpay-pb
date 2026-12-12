<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

use Fluko\LiqPay\Infrastructure\Languages;
use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Admin\SettingsPage;
use Fluko\LiqPay\Domain\AttemptAction;
use Fluko\LiqPay\Domain\DomainException;
use Fluko\LiqPay\Domain\KeyPair;
use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Domain\Money;
use Fluko\LiqPay\Domain\Notification;
use Fluko\LiqPay\Domain\NotificationSource;
use Fluko\LiqPay\Domain\PaymentRef;
use Fluko\LiqPay\Domain\StateMachine;
use Fluko\LiqPay\Infrastructure\LiqPay\Client;
use Fluko\LiqPay\Infrastructure\LiqPay\ClientException;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\LiqPay\ReferencePrefix;
use Fluko\LiqPay\Infrastructure\Order\LockBusy;
use Fluko\LiqPay\Infrastructure\Order\NotificationHandler;
use Fluko\LiqPay\Infrastructure\Order\PaymentNotApplied;
use Fluko\LiqPay\Infrastructure\Order\Refunder;
use Fluko\LiqPay\Frontend\MethodView;
use Fluko\LiqPay\Kernel\Log\Logger;

defined('ABSPATH') || exit;

/**
 * The LiqPay payment method. The ID stays `pglp_liqpay` from 1.0.1, so stores
 * keep their settings and the method stays enabled after the update.
 *
 * The order stays in Pending payment until LiqPay confirms the payment: from
 * WooCommerce 11.4 an order taken out of Pending before the redirect would
 * block a second try at the same cart.
 */
final class Gateway extends \WC_Payment_Gateway
{
    public const ID = 'pglp_liqpay';
    public const CURRENCIES = ['UAH', 'USD', 'EUR'];

    public function __construct(
        private readonly Credentials $credentials,
        private readonly Client $client,
        private readonly StateMachine $rules,
        private readonly NotificationHandler $handler,
        private readonly Refunder $refunder,
        private readonly Logger $logger,
        private readonly ?MethodView $view = null,
    ) {
        $this->id = self::ID;
        $this->method_title = 'LiqPay';
        $this->method_description = sprintf(
            /* translators: %s: link to the plugin page with the settings, diagnostics and the log. */
            __('Customers pay on the LiqPay page with a card, Apple Pay, Google Pay or Privat24. Settings, diagnostics and the log are on the %s page.', 'vitaliihura-checkout-for-liqpay'),
            '<a href="' . esc_url(admin_url('admin.php?page=' . SettingsPage::SLUG)) . '">' . esc_html__('WooCommerce > Fluko LiqPay', 'vitaliihura-checkout-for-liqpay') . '</a>',
        );
        $this->has_fields = false;
        $this->supports = ['products', 'refunds'];

        /**
         * Filters the features the gateway declares to WooCommerce.
         *
         * @since 2.0.0
         *
         * @param list<string> $supports Feature names.
         * @param Gateway      $gateway  Gateway instance.
         */
        $supports = apply_filters('fluko_liqpay_gateway_supports', $this->supports, $this);
        $supports = apply_filters_deprecated('pglp_gateway_supports', [$supports, $this], '2.0.0', 'fluko_liqpay_gateway_supports');

        if (is_array($supports)) {
            $this->supports = array_values(array_filter($supports, 'is_string'));
        }

        $this->init_form_fields();
        $this->init_settings();

        $this->title = self::text($this->get_option('title'));
        $this->description = self::text($this->get_option('description'));
        $this->icon = $this->iconUrl();
        $this->enabled = $this->get_option('enabled', 'no') === 'yes' ? 'yes' : 'no';

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, function (): void {
            $this->process_admin_options();
        });
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Take payments with LiqPay', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'text',
                'default' => __('Card, Apple Pay, Google Pay', 'vitaliihura-checkout-for-liqpay'),
                'desc_tip' => true,
                'description' => __('The payment method name customers see at checkout.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'description' => [
                'title' => __('Description', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'textarea',
                'default' => __('You will pay on the secure LiqPay page and come back to the store.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'title_i18n' => [
                'type' => 'i18n',
                'default' => [],
            ],
            'description_i18n' => [
                'type' => 'i18n',
                'default' => [],
            ],
            'style_mode' => [
                'title' => __('Appearance', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'select',
                'default' => 'theme',
                'options' => [
                    'theme' => __('Store theme', 'vitaliihura-checkout-for-liqpay'),
                    'brand' => __('Fluko style', 'vitaliihura-checkout-for-liqpay'),
                ],
            ],
            'icon_style' => [
                'title' => __('Icon', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'select',
                'default' => 'card',
                'options' => [
                    'card' => __('Card', 'vitaliihura-checkout-for-liqpay'),
                    'custom' => __('My own image', 'vitaliihura-checkout-for-liqpay'),
                    'none' => __('No icon', 'vitaliihura-checkout-for-liqpay'),
                ],
            ],
            'icon_url' => [
                'title' => __('Image address', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'text',
                'default' => '',
            ],
            'icon_height' => [
                'title' => __('Icon height', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'number',
                'default' => '24',
                'custom_attributes' => ['min' => '10', 'max' => '80', 'step' => '1'],
            ],
            'show_credit' => [
                'title' => __('Fluko credit', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Show a small Fluko payments by Vitalii Hura line with a link to the author\'s site', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'keys' => [
                'title' => __('Live keys', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'title',
                'description' => __('Both keys are in the LiqPay account, store settings, API section.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'public_key' => $this->keyField(Mode::Live, 'public'),
            'private_key' => $this->keyField(Mode::Live, 'private'),
            'test' => [
                'title' => __('Test mode', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'title',
                'description' => __('Test payments use the sandbox keys and take no money. Test cards are listed in the LiqPay documentation.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'test_mode' => [
                'title' => __('Test mode', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Use the sandbox keys', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'test_mode_for_admins' => [
                'title' => __('Who sees it', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Show the method only to shop managers while test mode is on', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'yes',
            ],
            'sandbox_public_key' => $this->keyField(Mode::Test, 'public'),
            'sandbox_private_key' => $this->keyField(Mode::Test, 'private'),
            'payment' => [
                'title' => __('Payment', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'title',
            ],
            'language' => [
                'title' => __('Payment page language', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'select',
                'default' => 'auto',
                'options' => [
                    'auto' => __('Follow the language of the order', 'vitaliihura-checkout-for-liqpay'),
                    'uk' => __('Ukrainian', 'vitaliihura-checkout-for-liqpay'),
                    'en' => __('English', 'vitaliihura-checkout-for-liqpay'),
                ],
                'description' => __('LiqPay shows its page in Ukrainian or English only.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'description_template' => [
                'title' => __('Payment purpose', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'text',
                'default' => '',
                'placeholder' => __('Payment for order {order_number}', 'vitaliihura-checkout-for-liqpay'),
                'description' => __('Shown on the LiqPay page and on the card statement, up to 255 characters. Placeholders: {order_number}, {order_id}, {site_title}, {total}, {currency}.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'description_template_i18n' => [
                'type' => 'i18n',
                'default' => [],
            ],
            'expiry_minutes' => [
                'title' => __('Payment link lifetime', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'number',
                'default' => '0',
                'custom_attributes' => ['min' => '0', 'step' => '1'],
                'description' => __('Minutes before an unpaid link stops working. Zero follows the WooCommerce hold stock setting, or leaves the link open if that is off too.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'send_customer_details' => [
                'title' => __('Billing details', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Send the billing name and address with the payment', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'no',
                'description' => __('LiqPay uses them for fraud checks.', 'vitaliihura-checkout-for-liqpay'),
            ],
            'send_product_details' => [
                'title' => __('Order contents', 'vitaliihura-checkout-for-liqpay'),
                'label' => __('Send the product names and the order link with the payment', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'checkbox',
                'default' => 'no',
            ],
            'reference_prefix' => [
                'title' => __('Payment reference prefix', 'vitaliihura-checkout-for-liqpay'),
                'type' => 'text',
                'default' => '',
                'description' => __('Latin letters, digits, dash and underscore. When empty, a short code made from the site address is used, so a copy of the shop on another address does not clash with it at LiqPay. Changing it does not affect existing orders.', 'vitaliihura-checkout-for-liqpay'),
            ],
        ];
    }

    public function is_available(): bool
    {
        if (! parent::is_available()) {
            return false;
        }

        if (! in_array(get_woocommerce_currency(), $this->currencies(), true)) {
            return false;
        }

        if ($this->mode() === Mode::Test && $this->get_option('test_mode_for_admins', 'yes') === 'yes' && ! current_user_can('manage_woocommerce')) {
            return false;
        }

        return $this->credentials->pair($this->mode()) !== null;
    }

    /**
     * @param int|string $order_id
     * @return array{result: string, redirect?: string}
     */
    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        $keys = $this->credentials->pair($this->mode());

        if (! $order instanceof \WC_Order || $keys === null) {
            return $this->fail(__('LiqPay is not available right now. Please choose another payment method.', 'vitaliihura-checkout-for-liqpay'));
        }

        try {
            $amount = Money::fromDecimal((string) $order->get_total('edit'), $order->get_currency(), wc_get_price_decimals());
            [$action, $current] = $this->nextAttempt($order, $keys, $amount);

            if ($action === AttemptAction::CompleteOrder && $current !== null) {
                // The earlier attempt is paid: settle the order the same way a callback would.
                $this->handler->handle($current);
            }
        } catch (ClientException | DomainException | LockBusy | PaymentNotApplied) {
            return $this->fail(__('Could not reach LiqPay. Please try again in a minute.', 'vitaliihura-checkout-for-liqpay'));
        }

        if ($action === AttemptAction::CompleteOrder) {
            return ['result' => 'success', 'redirect' => $this->get_return_url($order)];
        }

        if ($action === AttemptAction::InProgress) {
            return $this->fail(__('The payment for this order is still being processed by LiqPay. Please wait a few minutes before paying again.', 'vitaliihura-checkout-for-liqpay'));
        }

        if ($action === AttemptAction::NewAttempt) {
            try {
                $ref = PaymentRef::create($order->get_id(), PaymentStore::attempt($order) + 1, $this->prefix());
            } catch (DomainException) {
                return $this->fail(__('LiqPay is not available right now. Please choose another payment method.', 'vitaliihura-checkout-for-liqpay'));
            }

            PaymentStore::addRef($order, $ref->value, $ref->attempt, $amount, $keys->mode);
            Languages::remember($order);
            $order->save();
        }

        /**
         * Fires when the buyer is sent to the LiqPay payment page. The status
         * poller schedules its checks here.
         *
         * @since 2.0.0
         *
         * @param \WC_Order $order The order being paid.
         */
        do_action('fluko_liqpay_payment_started', $order);

        return ['result' => 'success', 'redirect' => $order->get_checkout_payment_url(true)];
    }

    /**
     * @param \WC_Order $order
     */
    public function can_refund_order($order): bool
    {
        return $order instanceof \WC_Order && $this->refunder->canRefund($order);
    }

    /**
     * Rights are checked by WooCommerce, which may call this from the order
     * screen or, from version 11.4, through the Abilities API.
     *
     * @param int|string $order_id
     * @param float|string|null $amount
     * @param string $reason
     */
    public function process_refund($order_id, $amount = null, $reason = ''): bool|\WP_Error
    {
        $order = wc_get_order($order_id);

        if (! $order instanceof \WC_Order) {
            return new \WP_Error('fluko_liqpay_refund_order', __('Order not found.', 'vitaliihura-checkout-for-liqpay'));
        }

        return $this->refunder->refund($order, $amount === null ? (string) $order->get_remaining_refund_amount() : (string) $amount);
    }

    /**
     * WooCommerce links "Manage" in Settings > Payments here. The settings
     * live on the plugin page next to the overview and diagnostics.
     */
    public function get_settings_url(): string
    {
        return admin_url('admin.php?page=' . SettingsPage::SLUG . '&tab=settings');
    }

    /**
     * The method content in the classic checkout, same markup as the Checkout block.
     */
    public function payment_fields(): void
    {
        if ($this->view === null) {
            parent::payment_fields();

            return;
        }

        // The classic checkout redraws this in an AJAX request that may run in
        // the default language; the page sent its own, so the plugin's
        // strings follow it like the title and description do.
        $locale = Languages::requested();
        $switched = $locale !== '' && $locale !== determine_locale() && switch_to_locale($locale);

        try {
            echo $this->view->render(MethodView::args($this)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the template escapes every value.
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * The title in the visitor's language, or the order's when WooCommerce
     * asks about an order.
     */
    public function get_title(): string
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as the parent method does.
        $title = apply_filters('woocommerce_gateway_title', $this->localized('title'), $this->id);

        return is_string($title) ? $title : '';
    }

    public function get_description(): string
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as the parent method does.
        $description = apply_filters('woocommerce_gateway_description', $this->localized('description'), $this->id);

        return is_string($description) ? $description : '';
    }

    /**
     * A setting that has a text per language: title, description or payment purpose.
     */
    public function localized(string $key, ?\WC_Order $order = null): string
    {
        return Languages::pick(self::text($this->get_option($key)), $this->get_option($key . '_i18n', []), Languages::current($order));
    }

    /**
     * The icon next to the method title in the classic checkout: the plugin's
     * own card outline, the store's image or nothing. No LiqPay or card
     * scheme logos ship with the plugin.
     */
    public function get_icon(): string
    {
        $style = $this->iconStyle();
        $height = $this->iconHeight();

        if ($style === 'card') {
            $html = self::cardIcon($height);
        } elseif ($style === 'custom' && $this->icon !== '') {
            $html = sprintf('<img src="%1$s" alt="" class="fluko-liqpay-icon" height="%2$d" style="max-height:%2$dpx;width:auto">', esc_url($this->icon), $height);
        } else {
            $html = '';
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as the parent method does.
        $html = apply_filters('woocommerce_gateway_icon', $html, $this->id);

        return is_string($html) ? $html : '';
    }

    /**
     * @return 'card'|'custom'|'none'
     */
    public function iconStyle(): string
    {
        $style = (string) $this->get_option('icon_style', 'card');

        return match ($style) {
            'custom' => $this->iconUrl() !== '' ? 'custom' : 'none',
            'none' => 'none',
            default => 'card',
        };
    }

    public function iconUrl(): string
    {
        return $this->get_option('icon_style', 'card') === 'custom' ? esc_url_raw(trim((string) $this->get_option('icon_url', ''))) : '';
    }

    public function iconHeight(): int
    {
        return max(10, min(80, absint($this->get_option('icon_height', 24)) ?: 24));
    }

    /**
     * Outline card in the line icon style of Fluko: 24px grid, 1.8 stroke,
     * current text colour.
     */
    public static function cardIcon(int $height = 24): string
    {
        return sprintf(
            '<svg class="fluko-liqpay-icon" width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><rect x="2.5" y="5" width="19" height="14" rx="2.5"/><path d="M2.5 10h19M6.5 15h4"/></svg>',
            $height,
        );
    }

    /**
     * Translations of one setting, merged over the stored ones: a language
     * that was not on the screen this time keeps its text. An emptied field
     * drops the translation, and the default text shows instead.
     *
     * @param string $key
     * @param mixed  $value locale => text.
     *
     * @return array<string, string>
     */
    public function validate_i18n_field($key, $value): array
    {
        $stored = $this->get_option($key, []);
        $stored = is_array($stored) ? array_filter($stored, 'is_string') : [];

        if (! is_array($value)) {
            return $stored;
        }

        foreach (wp_unslash($value) as $locale => $text) {
            $locale = Languages::sanitizeLocale((string) $locale);

            if ($locale === '' || ! is_string($text)) {
                continue;
            }

            $text = $key === 'description_i18n' ? sanitize_textarea_field($text) : sanitize_text_field($text);

            if ($key === 'description_template_i18n') {
                $text = mb_substr($text, 0, 255);
            }

            if (trim($text) === '') {
                unset($stored[$locale]);
            } else {
                $stored[$locale] = $text;
            }
        }

        return $stored;
    }

    /**
     * Translations are edited on the plugin's Settings tab, next to their
     * field; the WooCommerce form has no place for them.
     *
     * @param string       $key
     * @param array<mixed> $data
     */
    public function generate_i18n_html($key, $data): string
    {
        return '';
    }

    public function mode(): Mode
    {
        return $this->get_option('test_mode', 'no') === 'yes' ? Mode::Test : Mode::Live;
    }

    public function is_test_mode(): bool
    {
        return $this->mode() === Mode::Test;
    }

    public function prefix(): string
    {
        return ReferencePrefix::resolve((string) $this->get_option('reference_prefix', ''));
    }

    /**
     * @return list<string>
     */
    public function currencies(): array
    {
        /**
         * Filters the store currencies LiqPay is offered for.
         *
         * @since 2.0.0
         *
         * @param list<string> $currencies ISO 4217 codes.
         */
        $currencies = apply_filters('fluko_liqpay_currencies', self::CURRENCIES);

        return is_array($currencies) ? array_values(array_filter($currencies, 'is_string')) : self::CURRENCIES;
    }

    /**
     * Stores a private key in its encrypted option; the settings array keeps ''.
     *
     * @param string $key
     * @param mixed $value
     */
    public function validate_private_key_field($key, $value): string
    {
        return $this->storePrivate(Mode::Live, $value);
    }

    /**
     * @param string $key
     * @param mixed $value
     */
    public function validate_sandbox_private_key_field($key, $value): string
    {
        return $this->storePrivate(Mode::Test, $value);
    }

    /**
     * @param string $key
     * @param mixed $value
     */
    public function validate_reference_prefix_field($key, $value): string
    {
        $value = trim(is_string($value) ? wp_unslash($value) : '');

        if (! PaymentRef::isValidPrefix($value)) {
            $this->add_error(__('The payment reference prefix may hold only Latin letters, digits, dash and underscore, up to 32 characters.', 'vitaliihura-checkout-for-liqpay'));

            return (string) $this->get_option('reference_prefix', '');
        }

        return $value;
    }

    /**
     * @return array{0: AttemptAction, 1: ?Notification} The action and the Status API answer it is based on.
     */
    private function nextAttempt(\WC_Order $order, KeyPair $keys, Money $amount): array
    {
        $current = PaymentStore::ownRef($order);

        // Orders started on 1.0.1 or never sent get a fresh reference; the
        // attempt counter already covers the old ones.
        if ($current === '') {
            return [AttemptAction::NewAttempt, null];
        }

        // The store switched modes since the last attempt. LiqPay knows that
        // attempt only under the keys of its own mode.
        $orderMode = PaymentStore::mode($order);
        $switched = $orderMode !== $keys->mode;
        $askWith = $switched ? $this->credentials->pair($orderMode) : $keys;

        if ($askWith === null) {
            return [AttemptAction::NewAttempt, null];
        }

        // The buyer waits on the checkout: a short timeout and the breaker.
        $answer = $this->client->quickStatus($askWith, $current);
        $event = Notification::isPaymentNotFound($answer) ? null : Notification::fromPayload($answer, NotificationSource::StatusApi);

        // A sandbox attempt never holds a live store back: it took no money,
        // and reusing it would send the buyer to the sandbox page again.
        if ($switched && ($event === null || $event->isTest())) {
            return [AttemptAction::NewAttempt, $event];
        }

        return [$this->rules->nextAttempt($event, PaymentStore::refAmountChanged($order, $amount)), $event];
    }

    /**
     * @param mixed $value
     */
    private function storePrivate(Mode $mode, $value): string
    {
        $value = trim(is_string($value) ? wp_unslash($value) : '');

        if ($value === '' || $this->credentials->isLocked($mode, 'private')) {
            return '';
        }

        if (! KeyPair::matchesMode($mode, $value)) {
            $this->add_error($mode === Mode::Test
                ? __('The sandbox private key must start with sandbox_. The key was not saved.', 'vitaliihura-checkout-for-liqpay')
                : __('A sandbox key cannot be used as a live key. The key was not saved.', 'vitaliihura-checkout-for-liqpay'));

            return '';
        }

        $this->credentials->storePrivate($mode, $value);
        $this->logger->info('LiqPay private key saved.', ['event' => 'key_saved', 'step' => $mode->value]);

        return '';
    }

    /**
     * @param 'public'|'private' $kind
     * @return array<string, mixed>
     */
    private function keyField(Mode $mode, string $kind): array
    {
        $test = $mode === Mode::Test;

        $field = [
            'title' => $kind === 'public'
                ? ($test ? __('Sandbox public key', 'vitaliihura-checkout-for-liqpay') : __('Public key', 'vitaliihura-checkout-for-liqpay'))
                : ($test ? __('Sandbox private key', 'vitaliihura-checkout-for-liqpay') : __('Private key', 'vitaliihura-checkout-for-liqpay')),
            'type' => $kind === 'public' ? 'text' : 'password',
            'default' => '',
            'custom_attributes' => ['autocomplete' => 'off'],
        ];

        // Key sources and hints matter only on the settings screen; the
        // storefront builds this list on every request.
        if (! is_admin()) {
            return $field;
        }

        $locked = $this->credentials->isLocked($mode, $kind);
        $source = $this->credentials->source($mode, $kind);

        if ($locked) {
            $field['custom_attributes'] = ['disabled' => 'disabled'];
            $field['description'] = __('Set in wp-config.php or the server environment.', 'vitaliihura-checkout-for-liqpay');
        } elseif ($kind === 'private' && $source === 'broken') {
            $field['description'] = __('The saved key cannot be read, probably because the WordPress salts changed. Enter the key again.', 'vitaliihura-checkout-for-liqpay');
        } elseif ($kind === 'private' && $source !== 'none') {
            $field['description'] = sprintf(
                /* translators: %s: last four characters of the saved key. */
                __('Saved, ends with %s. Leave empty to keep it.', 'vitaliihura-checkout-for-liqpay'),
                $this->credentials->privateHint($mode),
            );
        }

        return $field;
    }

    /**
     * @return array{result: string}
     */
    private function fail(string $message): array
    {
        wc_add_notice($message, 'error');

        return ['result' => 'failure'];
    }

    /**
     * Plugin 1.0.1 kept title and description per language as arrays.
     *
     * @param mixed $value
     */
    private static function text($value): string
    {
        if (is_array($value)) {
            $value = array_values(array_filter($value, static fn($v): bool => is_string($v) && $v !== ''))[0] ?? '';
        }

        return is_string($value) ? $value : '';
    }
}
