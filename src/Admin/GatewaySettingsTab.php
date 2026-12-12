<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Frontend\MethodView;
use Fluko\LiqPay\Infrastructure\Languages;
use Fluko\LiqPay\Infrastructure\LiqPay\Credentials;
use Fluko\LiqPay\Infrastructure\LiqPay\ReferencePrefix;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * Settings tab: the gateway settings in the Fluko look. Values are stored by
 * the gateway itself through process_admin_options(), so the option, the
 * validators and the encrypted private keys stay exactly as in WooCommerce.
 * The WooCommerce section of the gateway redirects here.
 */
final class GatewaySettingsTab implements RunsInSafeMode
{
    public const ACTION = 'fluko_liqpay_save_settings';
    private const MODE_FIELD = 'fluko_liqpay_mode';

    /** @var \Closure(): Gateway */
    private \Closure $gateway;

    /**
     * @param callable(): Gateway $gateway
     */
    public function __construct(
        private readonly PluginInfo $info,
        callable $gateway,
        private readonly Credentials $credentials,
        private readonly ConnectionCheck $check,
    ) {
        $this->gateway = \Closure::fromCallable($gateway);
    }

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'save']);
        add_action('load-woocommerce_page_wc-settings', [$this, 'redirectFromWooCommerce']);
    }

    /**
     * WooCommerce > Settings > Payments > LiqPay opens the plugin page.
     */
    public function redirectFromWooCommerce(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only routing.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:enable

        $method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD'])) : 'get';

        if ($tab === 'checkout' && $section === Gateway::ID && $method === 'get') {
            wp_safe_redirect(($this->gateway)()->get_settings_url());
            exit;
        }
    }

    public function save(): void
    {
        check_admin_referer(self::ACTION);

        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to do this.', 'vitaliihura-checkout-for-liqpay'), '', ['response' => 403]);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked above; apply() reads only the gateway fields.
        $errors = $this->apply($_POST);

        foreach ($errors as $error) {
            Flash::add('error', $error);
        }

        if ($errors === []) {
            Flash::add('success', __('Settings saved.', 'vitaliihura-checkout-for-liqpay'));
        }

        foreach ($this->check->run() as $mode => $result) {
            if ($result['state'] !== 'ok') {
                Flash::add('error', ConnectionCheck::describe(Mode::from($mode), $result));
            }
        }

        wp_safe_redirect($this->info->settingsUrl('settings'));
        exit;
    }

    /**
     * Saves the submitted form through the gateway. Fields that fail their
     * validator keep the old value.
     *
     * @param array<mixed> $post Submitted form, slashed as WordPress keeps $_POST.
     *
     * @return list<string> Validation errors.
     */
    public function apply(array $post): array
    {
        $gateway = ($this->gateway)();
        $data = [];

        foreach ($gateway->get_form_fields() as $key => $field) {
            $type = (string) ($field['type'] ?? 'text');
            $name = $gateway->get_field_key($key);

            if ($type === 'title') {
                continue;
            }

            if ($key === 'test_mode') {
                if (($post[self::MODE_FIELD] ?? '') === 'test') {
                    $data[$name] = '1';
                }
                continue;
            }

            if ($type === 'i18n') {
                // Merged over the stored translations by Gateway::validate_i18n_field().
                $data[$name] = is_array($post[$name] ?? null) ? $post[$name] : [];
                continue;
            }

            if ($type === 'checkbox') {
                if (isset($post[$name])) {
                    $data[$name] = '1';
                }
                continue;
            }

            // Passed on as WooCommerce passes it: the gateway validators unslash and sanitize each field.
            // A field the form did not show, a key locked in wp-config.php, keeps its value.
            $data[$name] = isset($post[$name]) && is_string($post[$name]) ? $post[$name] : wp_slash((string) $gateway->get_option($key));
        }

        $plugin = $post[Settings::OPTION] ?? [];

        $gateway->set_post_data($data);
        $gateway->process_admin_options();
        // Read on the dashboard and at uninstall only, so it is not autoloaded.
        update_option(Settings::OPTION, Settings::sanitize(['delete_data' => is_array($plugin) && isset($plugin['delete_data'])]), false);

        return array_values(array_map(static fn($error): string => wp_strip_all_tags((string) $error), $gateway->get_errors()));
    }

    public function render(): void
    {
        $gateway = ($this->gateway)();
        $fields = $gateway->get_form_fields();
        $sections = [
            'method' => __('Payment method', 'vitaliihura-checkout-for-liqpay'),
            'keys' => __('Keys and mode', 'vitaliihura-checkout-for-liqpay'),
            'page' => __('Payment page', 'vitaliihura-checkout-for-liqpay'),
            'data' => __('Data sent to LiqPay', 'vitaliihura-checkout-for-liqpay'),
            'plugin' => __('Plugin', 'vitaliihura-checkout-for-liqpay'),
        ];
        ?>
        <form class="fluko-admin__with-toc" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" data-fluko-settings>
            <input type="hidden" name="action" value="<?php echo esc_attr(self::ACTION); ?>">
            <?php wp_nonce_field(self::ACTION); ?>
            <ul class="fluko-admin__toc" aria-label="<?php esc_attr_e('Settings sections', 'vitaliihura-checkout-for-liqpay'); ?>">
                <?php foreach ($sections as $id => $label) : ?>
                    <li><a href="#<?php echo esc_attr($id); ?>" <?php echo $id === 'method' ? 'aria-current="true"' : ''; ?>><?php echo esc_html($label); ?></a></li>
                <?php endforeach; ?>
            </ul>

            <div class="fluko-admin__stack">
                <section class="fluko-admin__card fluko-admin__section" id="method">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($sections['method']); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('What customers see in the list of payment methods at checkout.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <?php
                    $this->switch(
                        $gateway,
                        'enabled',
                        __('Take payments with LiqPay', 'vitaliihura-checkout-for-liqpay'),
                        /* translators: %s: list of currencies. */
                        sprintf(__('The method appears at checkout for %s orders.', 'vitaliihura-checkout-for-liqpay'), implode(', ', $gateway->currencies())),
                    );
        ?>
                    <hr class="fluko-admin__divider">
                    <div class="fluko-admin__split fluko-admin__split--even">
                        <div class="fluko-admin__fields">
                            <?php $this->text($gateway, 'title', (string) ($fields['title']['description'] ?? '')); ?>
                            <?php $this->translations($gateway, 'title'); ?>
                            <?php $this->textarea($gateway, 'description', __('Shown under the title when the customer picks the method.', 'vitaliihura-checkout-for-liqpay')); ?>
                            <?php $this->translations($gateway, 'description', true); ?>
                            <?php $this->icon($gateway); ?>
                            <?php $this->check($gateway, 'show_credit', (string) ($fields['show_credit']['label'] ?? '')); ?>
                        </div>
                        <div class="fluko-preview">
                            <div class="fluko-preview__head">
                                <p class="fluko-preview__label"><?php esc_html_e('At checkout', 'vitaliihura-checkout-for-liqpay'); ?></p>
                                <?php $this->appearance($gateway); ?>
                            </div>
                            <iframe class="fluko-preview__frame" src="<?php echo esc_url(CheckoutPreview::url()); ?>" title="<?php esc_attr_e('Preview of the LiqPay method at checkout', 'vitaliihura-checkout-for-liqpay'); ?>"
                                tabindex="-1" data-fluko-checkout-preview="<?php echo esc_attr(CheckoutPreview::origin(home_url('/'))); ?>"
                                data-title="<?php echo esc_attr($gateway->get_field_key('title')); ?>" data-description="<?php echo esc_attr($gateway->get_field_key('description')); ?>"
                                data-style="<?php echo esc_attr($gateway->get_field_key('style_mode')); ?>" data-mode="<?php echo esc_attr(self::MODE_FIELD); ?>"
                                data-credit="<?php echo esc_attr($gateway->get_field_key('show_credit')); ?>"></iframe>
                            <p class="fluko-admin__field-hint">
                                <?php esc_html_e('Store theme: the method looks like the rest of the checkout. Fluko style: a soft card with a lock icon, light or dark to match the store background.', 'vitaliihura-checkout-for-liqpay'); ?>
                                <?php esc_html_e('Drawn with the styles of the store theme and updated as you type.', 'vitaliihura-checkout-for-liqpay'); ?>
                            </p>
                        </div>
                    </div>
                </section>

                <section class="fluko-admin__card fluko-admin__section" id="keys">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($sections['keys']); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('Both pairs of keys are in the LiqPay account, store settings, API section. Private keys are stored encrypted and never shown again.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <div class="fluko-admin__fields">
                        <div class="fluko-admin__field">
                            <span class="fluko-label" id="fluko-liqpay-mode-label"><?php esc_html_e('Mode', 'vitaliihura-checkout-for-liqpay'); ?></span>
                            <div class="fluko-segment" role="radiogroup" aria-labelledby="fluko-liqpay-mode-label" data-fluko-mode-switch>
                                <label><input type="radio" name="<?php echo esc_attr(self::MODE_FIELD); ?>" value="live" <?php checked($gateway->mode() === Mode::Live); ?>><span><?php esc_html_e('Live', 'vitaliihura-checkout-for-liqpay'); ?></span></label>
                                <label><input type="radio" name="<?php echo esc_attr(self::MODE_FIELD); ?>" value="test" <?php checked($gateway->mode() === Mode::Test); ?>><span><?php esc_html_e('Test', 'vitaliihura-checkout-for-liqpay'); ?></span></label>
                            </div>
                            <p class="fluko-admin__field-hint">
                                <span <?php $this->forMode($gateway, Mode::Live); ?>><?php esc_html_e('Payments take real money.', 'vitaliihura-checkout-for-liqpay'); ?></span>
                                <span <?php $this->forMode($gateway, Mode::Test); ?>><?php esc_html_e('Test payments use the sandbox keys and take no money.', 'vitaliihura-checkout-for-liqpay'); ?></span>
                                <?php esc_html_e('Keys of the other mode stay saved for refunds and status checks of its orders.', 'vitaliihura-checkout-for-liqpay'); ?>
                            </p>
                        </div>
                        <?php $this->keys($gateway, Mode::Live); ?>
                        <?php $this->keys($gateway, Mode::Test); ?>
                        <div <?php $this->forMode($gateway, Mode::Test); ?>>
                            <?php $this->check($gateway, 'test_mode_for_admins', __('In test mode show the method only to shop managers', 'vitaliihura-checkout-for-liqpay')); ?>
                        </div>
                    </div>
                </section>

                <section class="fluko-admin__card fluko-admin__section" id="page">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($sections['page']); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('How the LiqPay page looks for the customer and how long the payment link works.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <div class="fluko-admin__fields">
                        <?php $this->select($gateway, 'language'); ?>
                        <?php $this->purpose($gateway); ?>
                        <?php $this->minutes($gateway); ?>
                    </div>
                </section>

                <section class="fluko-admin__card fluko-admin__section" id="data">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($sections['data']); ?></h2>
                    <p class="fluko-admin__hint"><?php esc_html_e('Only what the payment needs is sent by default.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                    <div class="fluko-admin__fields">
                        <?php $this->switch($gateway, 'send_customer_details', __('Billing name and address', 'vitaliihura-checkout-for-liqpay'), __('LiqPay uses them for fraud checks.', 'vitaliihura-checkout-for-liqpay')); ?>
                        <?php $this->switch($gateway, 'send_product_details', __('Product names and the order link', 'vitaliihura-checkout-for-liqpay'), __('Shown in the payment details in the LiqPay account.', 'vitaliihura-checkout-for-liqpay')); ?>
                        <?php $this->text($gateway, 'reference_prefix', (string) ($fields['reference_prefix']['description'] ?? ''), ReferencePrefix::siteDefault()); ?>
                    </div>
                </section>

                <section class="fluko-admin__card fluko-admin__section" id="plugin">
                    <h2 class="fluko-admin__card-title"><?php echo esc_html($sections['plugin']); ?></h2>
                    <div class="fluko-admin__fields">
                        <label class="fluko-check">
                            <input type="checkbox" class="fluko-check__input" name="<?php echo esc_attr(Settings::OPTION . '[delete_data]'); ?>" value="1" <?php checked(! empty(Settings::all()['delete_data'])); ?>>
                            <span><?php esc_html_e('Delete all plugin data and logs when the plugin is deleted', 'vitaliihura-checkout-for-liqpay'); ?></span>
                        </label>
                    </div>
                </section>

                <div class="fluko-admin__savebar" data-fluko-state="clean">
                    <span class="fluko-status fluko-status--ok" data-fluko-dirty role="status"
                        data-clean="<?php esc_attr_e('All changes saved', 'vitaliihura-checkout-for-liqpay'); ?>"
                        data-many="<?php /* translators: %d: number of changed fields. */ esc_attr_e('Unsaved changes: %d', 'vitaliihura-checkout-for-liqpay'); ?>"><?php esc_html_e('All changes saved', 'vitaliihura-checkout-for-liqpay'); ?></span>
                    <button type="submit" class="fluko-btn fluko-btn--accent"><?php esc_html_e('Save changes', 'vitaliihura-checkout-for-liqpay'); ?></button>
                </div>
            </div>
        </form>
        <?php
    }

    private function keys(Gateway $gateway, Mode $mode): void
    {
        $live = $mode === Mode::Live;
        $active = $gateway->mode() === $mode;
        $result = $this->check->results()[$mode->value] ?? null;
        $set = $this->credentials->pair($mode) !== null;

        if (! $set) {
            [$tone, $badge] = ['', __('Not set', 'vitaliihura-checkout-for-liqpay')];
        } elseif ($result === null) {
            [$tone, $badge] = ['warning', __('Not checked', 'vitaliihura-checkout-for-liqpay')];
        } elseif ($result['state'] === 'ok') {
            [$tone, $badge] = ['ok', $active ? __('In use, checked', 'vitaliihura-checkout-for-liqpay') : __('Checked', 'vitaliihura-checkout-for-liqpay')];
        } else {
            [$tone, $badge] = ['error', __('Rejected by LiqPay', 'vitaliihura-checkout-for-liqpay')];
        }

        $locked = $this->credentials->isLocked($mode, 'public') && $this->credentials->isLocked($mode, 'private');
        ?>
        <div class="fluko-keys<?php echo $active ? ' fluko-keys--active' : ''; ?>" <?php $this->forMode($gateway, $mode); ?>>
            <div class="fluko-keys__head">
                <strong><?php echo esc_html($live ? __('Live keys', 'vitaliihura-checkout-for-liqpay') : __('Sandbox keys', 'vitaliihura-checkout-for-liqpay')); ?></strong>
                <span class="fluko-badge<?php echo $tone !== '' ? ' fluko-badge--' . esc_attr($tone) : ''; ?>"><?php echo esc_html($badge); ?></span>
            </div>
            <div class="fluko-admin__row">
                <?php $this->publicKey($gateway, $mode); ?>
                <?php $this->privateKey($gateway, $mode); ?>
            </div>
            <?php if ($locked) : ?>
                <p class="fluko-admin__field-hint"><?php echo esc_html($this->lockedHint($mode)); ?></p>
            <?php elseif ($result !== null && $result['state'] !== 'ok') : ?>
                <p class="fluko-admin__field-hint"><?php echo esc_html(ConnectionCheck::describe($mode, $result)); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Marks a part of the form that belongs to one mode. The script shows only
     * the parts of the mode chosen in the switch; without scripts all stay.
     */
    private function forMode(Gateway $gateway, Mode $mode): void
    {
        printf('data-fluko-mode="%s"', esc_attr($mode->value));

        if ($gateway->mode() === $mode) {
            echo ' data-fluko-current';
        }
    }

    /**
     * Where the locked pair comes from, named exactly when both keys share the source.
     */
    private function lockedHint(Mode $mode): string
    {
        $public = $this->credentials->source($mode, 'public');
        $private = $this->credentials->source($mode, 'private');

        if ($public === 'constant' && $private === 'constant') {
            return __('Set in wp-config.php. Change them there.', 'vitaliihura-checkout-for-liqpay');
        }

        if ($public === 'env' && $private === 'env') {
            return __('Set in the server environment. Change them there.', 'vitaliihura-checkout-for-liqpay');
        }

        return __('Set in wp-config.php or the server environment. Change them there.', 'vitaliihura-checkout-for-liqpay');
    }

    private function publicKey(Gateway $gateway, Mode $mode): void
    {
        $key = $mode === Mode::Live ? 'public_key' : 'sandbox_public_key';
        $id = 'fluko-liqpay-' . str_replace('_', '-', $key);
        ?>
        <div class="fluko-admin__field">
            <?php if ($this->credentials->isLocked($mode, 'public')) : ?>
                <span class="fluko-label"><?php esc_html_e('Public key', 'vitaliihura-checkout-for-liqpay'); ?></span>
                <div class="fluko-secret fluko-secret--locked"><span class="fluko-secret__value fluko-mono"><?php echo esc_html(self::short($this->credentials->publicKey($mode))); ?></span></div>
            <?php else : ?>
                <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Public key', 'vitaliihura-checkout-for-liqpay'); ?></label>
                <input class="fluko-field" type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>"
                    value="<?php echo esc_attr((string) $gateway->get_option($key)); ?>" autocomplete="off" spellcheck="false"
                    placeholder="<?php echo esc_attr($mode === Mode::Test ? 'sandbox_i00000000000' : 'i00000000000'); ?>">
            <?php endif; ?>
        </div>
        <?php
    }

    private function privateKey(Gateway $gateway, Mode $mode): void
    {
        $key = $mode === Mode::Live ? 'private_key' : 'sandbox_private_key';
        $id = 'fluko-liqpay-' . str_replace('_', '-', $key);
        $source = $this->credentials->source($mode, 'private');
        $input = sprintf(
            '<input class="fluko-field" type="password" id="%s" name="%s" value="" autocomplete="new-password" spellcheck="false">',
            esc_attr($id),
            esc_attr($gateway->get_field_key($key)),
        );
        ?>
        <div class="fluko-admin__field">
            <?php if ($this->credentials->isLocked($mode, 'private')) : ?>
                <span class="fluko-label"><?php esc_html_e('Private key', 'vitaliihura-checkout-for-liqpay'); ?></span>
                <div class="fluko-secret fluko-secret--locked">
                    <span class="fluko-secret__value">
                        <?php
                        /* translators: %s: last four characters of the key. */
                        echo esc_html(sprintf(__('Ends with %s', 'vitaliihura-checkout-for-liqpay'), $this->credentials->privateHint($mode)));
                ?>
                    </span>
                </div>
            <?php elseif ($source !== 'none' && $source !== 'broken') : ?>
                <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Private key', 'vitaliihura-checkout-for-liqpay'); ?></label>
                <div class="fluko-secret" data-fluko-secret>
                    <span class="fluko-secret__value">
                        <?php
                /* translators: %s: last four characters of the key. */
                echo esc_html(sprintf(__('Saved, ends with %s', 'vitaliihura-checkout-for-liqpay'), $this->credentials->privateHint($mode)));
                ?>
                    </span>
                    <button type="button" class="fluko-btn fluko-btn--line fluko-btn--sm" data-fluko-replace><?php esc_html_e('Replace', 'vitaliihura-checkout-for-liqpay'); ?></button>
                </div>
                <div hidden data-fluko-replace-field><?php echo $input; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr above.?></div>
            <?php else : ?>
                <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Private key', 'vitaliihura-checkout-for-liqpay'); ?></label>
                <?php echo $input; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_attr above.?>
                <?php if ($source === 'broken') : ?>
                    <p class="fluko-admin__field-hint"><?php esc_html_e('The saved key cannot be read, probably because the WordPress salts changed. Enter the key again.', 'vitaliihura-checkout-for-liqpay'); ?></p>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private function switch(Gateway $gateway, string $key, string $title, string $hint): void
    {
        ?>
        <label class="fluko-switch">
            <input type="checkbox" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>" value="1" <?php checked($gateway->get_option($key), 'yes'); ?>>
            <span class="fluko-switch__text">
                <strong><?php echo esc_html($title); ?></strong>
                <small><?php echo esc_html($hint); ?></small>
            </span>
        </label>
        <?php
    }

    private function check(Gateway $gateway, string $key, string $label): void
    {
        ?>
        <label class="fluko-check">
            <input type="checkbox" class="fluko-check__input" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>" value="1" <?php checked($gateway->get_option($key), 'yes'); ?>>
            <span><?php echo esc_html($label); ?></span>
        </label>
        <?php
    }

    private function text(Gateway $gateway, string $key, string $hint = '', string $placeholder = ''): void
    {
        $field = $gateway->get_form_fields()[$key] ?? [];
        $id = 'fluko-liqpay-' . str_replace('_', '-', $key);
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) ($field['title'] ?? $key)); ?></label>
            <input class="fluko-field" type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>"
                value="<?php echo esc_attr((string) $gateway->get_option($key)); ?>" placeholder="<?php echo esc_attr($placeholder !== '' ? $placeholder : (string) ($field['placeholder'] ?? '')); ?>">
            <?php if ($hint !== '') : ?>
                <p class="fluko-admin__field-hint"><?php echo esc_html($hint); ?></p>
            <?php endif; ?>
        </div>
        <?php
    }

    private function textarea(Gateway $gateway, string $key, string $hint): void
    {
        $field = $gateway->get_form_fields()[$key] ?? [];
        $id = 'fluko-liqpay-' . str_replace('_', '-', $key);
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) ($field['title'] ?? $key)); ?></label>
            <textarea class="fluko-field" id="<?php echo esc_attr($id); ?>" rows="3" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>"><?php echo esc_textarea((string) $gateway->get_option($key)); ?></textarea>
            <p class="fluko-admin__field-hint"><?php echo esc_html($hint); ?></p>
        </div>
        <?php
    }

    /**
     * Store theme or Fluko style for the method at checkout.
     */
    private function appearance(Gateway $gateway): void
    {
        $field = $gateway->get_form_fields()['style_mode'] ?? [];
        $current = MethodView::style((string) $gateway->get_option('style_mode', 'theme'));
        ?>
        <div class="fluko-segment fluko-segment--sm" role="radiogroup" aria-label="<?php echo esc_attr((string) ($field['title'] ?? '')); ?>">
            <?php foreach ((array) ($field['options'] ?? []) as $value => $label) : ?>
                <label><input type="radio" name="<?php echo esc_attr($gateway->get_field_key('style_mode')); ?>" value="<?php echo esc_attr((string) $value); ?>" <?php checked($current, (string) $value); ?>><span><?php echo esc_html((string) $label); ?></span></label>
            <?php endforeach; ?>
        </div>
        <?php
    }

    private function select(Gateway $gateway, string $key): void
    {
        $field = $gateway->get_form_fields()[$key] ?? [];
        $id = 'fluko-liqpay-' . str_replace('_', '-', $key);
        $current = (string) $gateway->get_option($key);
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Language', 'vitaliihura-checkout-for-liqpay'); ?></label>
            <select class="fluko-field" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($gateway->get_field_key($key)); ?>">
                <?php foreach ((array) ($field['options'] ?? []) as $value => $label) : ?>
                    <option value="<?php echo esc_attr((string) $value); ?>" <?php selected($current, (string) $value); ?>><?php echo esc_html((string) $label); ?></option>
                <?php endforeach; ?>
            </select>
            <p class="fluko-admin__field-hint"><?php echo esc_html((string) ($field['description'] ?? '')); ?></p>
        </div>
        <?php
    }

    private function purpose(Gateway $gateway): void
    {
        $field = $gateway->get_form_fields()['description_template'] ?? [];
        $id = 'fluko-liqpay-description-template';
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html((string) ($field['title'] ?? '')); ?></label>
            <input class="fluko-field" type="text" id="<?php echo esc_attr($id); ?>" maxlength="255" name="<?php echo esc_attr($gateway->get_field_key('description_template')); ?>"
                value="<?php echo esc_attr((string) $gateway->get_option('description_template')); ?>" placeholder="<?php echo esc_attr((string) ($field['placeholder'] ?? '')); ?>">
            <div class="fluko-chips">
                <?php foreach (['{order_number}', '{order_id}', '{site_title}', '{total}', '{currency}'] as $placeholder) : ?>
                    <button type="button" class="fluko-chip" data-fluko-insert="<?php echo esc_attr($id); ?>"><?php echo esc_html($placeholder); ?></button>
                <?php endforeach; ?>
            </div>
            <p class="fluko-admin__field-hint"><?php esc_html_e('Shown on the LiqPay page and on the card statement, up to 255 characters. A click on a placeholder inserts it.', 'vitaliihura-checkout-for-liqpay'); ?></p>
        </div>
        <?php
        $this->translations($gateway, 'description_template');
    }

    /**
     * Fields for the other site languages under a text setting. Shown only
     * when Polylang, WPML or TranslatePress gives the site more than one
     * language; an empty field shows the default text.
     */
    private function translations(Gateway $gateway, string $key, bool $multiline = false): void
    {
        $languages = Languages::others();

        if ($languages === []) {
            return;
        }

        $stored = $gateway->get_option($key . '_i18n', []);
        $stored = is_array($stored) ? $stored : [];
        $filled = array_filter($stored, static fn($text): bool => is_string($text) && trim($text) !== '');
        $base = 'fluko-liqpay-' . str_replace('_', '-', $key) . '-';
        ?>
        <details class="fluko-langs" <?php echo $filled !== [] ? 'open' : ''; ?>>
            <summary class="fluko-langs__summary">
                <?php
                /* translators: %s: comma separated language names. */
                echo esc_html(sprintf(__('Other languages: %s', 'vitaliihura-checkout-for-liqpay'), implode(', ', array_column($languages, 'name'))));
        ?>
            </summary>
            <div class="fluko-langs__fields">
                <?php foreach ($languages as $language) : ?>
                    <?php
            $id = $base . sanitize_html_class(strtolower($language['locale']));
                    $name = $gateway->get_field_key($key . '_i18n') . '[' . $language['locale'] . ']';
                    $value = is_string($stored[$language['locale']] ?? null) ? $stored[$language['locale']] : '';
                    ?>
                    <div class="fluko-admin__field">
                        <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php echo esc_html($language['name']); ?></label>
                        <?php if ($multiline) : ?>
                            <textarea class="fluko-field" id="<?php echo esc_attr($id); ?>" rows="2" name="<?php echo esc_attr($name); ?>" lang="<?php echo esc_attr(str_replace('_', '-', $language['locale'])); ?>"><?php echo esc_textarea($value); ?></textarea>
                        <?php else : ?>
                            <input class="fluko-field" type="text" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($value); ?>" lang="<?php echo esc_attr(str_replace('_', '-', $language['locale'])); ?>"<?php echo $key === 'description_template' ? ' maxlength="255"' : ''; ?>>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
                <p class="fluko-admin__field-hint">
                    <?php esc_html_e('An empty field shows the text above.', 'vitaliihura-checkout-for-liqpay'); ?>
                    <?php if ($key === 'description_template') : ?>
                        <?php esc_html_e('Placeholders work in every language.', 'vitaliihura-checkout-for-liqpay'); ?>
                    <?php endif; ?>
                </p>
            </div>
        </details>
        <?php
    }

    /**
     * The icon next to the method title: the plugin's card outline, the
     * store's own image or none.
     */
    private function icon(Gateway $gateway): void
    {
        $fields = $gateway->get_form_fields();
        $current = (string) $gateway->get_option('icon_style', 'card');
        ?>
        <div class="fluko-admin__field">
            <span class="fluko-label" id="fluko-liqpay-icon-label"><?php echo esc_html((string) ($fields['icon_style']['title'] ?? '')); ?></span>
            <div class="fluko-segment fluko-segment--sm" role="radiogroup" aria-labelledby="fluko-liqpay-icon-label">
                <?php foreach ((array) ($fields['icon_style']['options'] ?? []) as $value => $label) : ?>
                    <label><input type="radio" name="<?php echo esc_attr($gateway->get_field_key('icon_style')); ?>" value="<?php echo esc_attr((string) $value); ?>" <?php checked($current, (string) $value); ?>><span><?php echo esc_html((string) $label); ?></span></label>
                <?php endforeach; ?>
            </div>
            <p class="fluko-admin__field-hint"><?php esc_html_e('LiqPay and card scheme logos do not ship with the plugin. A store with a LiqPay contract can use the logo from the LiqPay brand book as its own image.', 'vitaliihura-checkout-for-liqpay'); ?></p>
        </div>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="fluko-liqpay-icon-url"><?php echo esc_html((string) ($fields['icon_url']['title'] ?? '')); ?></label>
            <input class="fluko-field" type="url" id="fluko-liqpay-icon-url" name="<?php echo esc_attr($gateway->get_field_key('icon_url')); ?>" value="<?php echo esc_attr((string) $gateway->get_option('icon_url')); ?>" placeholder="https://">
            <p class="fluko-admin__field-hint"><?php esc_html_e('Used with My own image. Media Library address of a PNG, SVG or WebP image.', 'vitaliihura-checkout-for-liqpay'); ?></p>
        </div>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="fluko-liqpay-icon-height"><?php echo esc_html((string) ($fields['icon_height']['title'] ?? '')); ?></label>
            <div class="fluko-unit">
                <input class="fluko-field" type="number" min="10" max="80" step="1" id="fluko-liqpay-icon-height" name="<?php echo esc_attr($gateway->get_field_key('icon_height')); ?>" value="<?php echo esc_attr((string) $gateway->iconHeight()); ?>">
                <span><?php esc_html_e('px', 'vitaliihura-checkout-for-liqpay'); ?></span>
            </div>
        </div>
        <?php
    }

    private function minutes(Gateway $gateway): void
    {
        $id = 'fluko-liqpay-expiry-minutes';
        ?>
        <div class="fluko-admin__field">
            <label class="fluko-label" for="<?php echo esc_attr($id); ?>"><?php esc_html_e('Payment link lifetime', 'vitaliihura-checkout-for-liqpay'); ?></label>
            <div class="fluko-unit">
                <input class="fluko-field" type="number" min="0" step="1" id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($gateway->get_field_key('expiry_minutes')); ?>"
                    value="<?php echo esc_attr((string) $gateway->get_option('expiry_minutes')); ?>" placeholder="0">
                <span><?php esc_html_e('min', 'vitaliihura-checkout-for-liqpay'); ?></span>
            </div>
            <p class="fluko-admin__field-hint"><?php esc_html_e('Zero follows the WooCommerce hold stock setting, or leaves the link open if that is off too.', 'vitaliihura-checkout-for-liqpay'); ?></p>
        </div>
        <?php
    }

    private static function short(string $key): string
    {
        return strlen($key) > 16 ? substr($key, 0, 10) . '...' . substr($key, -4) : $key;
    }
}
