<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Kernel\Admin\AdminUi;
use Fluko\LiqPay\Kernel\PluginInfo;
use Fluko\LiqPay\Kernel\RunsInSafeMode;
use Fluko\LiqPay\Kernel\SafeMode;

defined('ABSPATH') || exit;

/**
 * WooCommerce > Fluko LiqPay: overview, gateway settings, diagnostics and the log
 * on one page.
 *
 * Every translated string is produced on or after init: calling translation
 * functions earlier triggers the _load_textdomain_just_in_time notice.
 */
final class SettingsPage implements RunsInSafeMode
{
    public const SLUG = 'fluko-liqpay';
    private const OLD_SLUG = 'fluko-liqpay-settings';

    private string $hook = '';

    public function __construct(
        private readonly PluginInfo $info,
        private readonly AdminUi $adminUi,
        private readonly SafeMode $safeMode,
        private readonly NoticesPanel $notices,
        private readonly OverviewTab $overview,
        private readonly GatewaySettingsTab $settings,
        private readonly DiagnosticsTab $diagnostics,
        private readonly LogTab $log,
    ) {}

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPage'], 60);
        add_action('admin_page_access_denied', [$this, 'redirectOldPage']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_filter('plugin_action_links_' . plugin_basename($this->info->file), [$this, 'addActionLink']);
    }

    public function addPage(): void
    {
        $hook = add_submenu_page(
            'woocommerce',
            __('LiqPay payments', 'vitaliihura-checkout-for-liqpay'),
            'Fluko LiqPay',
            $this->info->capability,
            self::SLUG,
            [$this, 'render'],
        );

        if (is_string($hook) && $hook !== '') {
            $this->hook = $hook;
            add_action('load-' . $hook, [$this->notices, 'capture']);
        }
    }

    /**
     * Bookmarks of the old Settings > Fluko page keep working.
     */
    public function redirectOldPage(): void
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read only routing.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        // phpcs:enable

        if ($page === self::OLD_SLUG && current_user_can($this->info->capability)) {
            wp_safe_redirect($this->info->settingsUrl($tab === 'general' ? 'settings' : $tab));
            exit;
        }
    }

    /**
     * @param array<string, string> $links
     *
     * @return array<string, string>
     */
    public function addActionLink(array $links): array
    {
        $settings = sprintf('<a href="%s">%s</a>', esc_url($this->info->settingsUrl('settings')), esc_html__('Settings', 'vitaliihura-checkout-for-liqpay'));

        return ['settings' => $settings] + $links;
    }

    /**
     * Assets load on this screen only. A plugin that enqueues globally slows
     * down every other admin page for no reason.
     */
    public function enqueueAssets(string $hook): void
    {
        if ($this->hook === '' || $hook !== $this->hook) {
            return;
        }

        AdminAssets::enqueue($this->info, $this->adminUi);
    }

    public function render(): void
    {
        if (! current_user_can($this->info->capability)) {
            wp_die(esc_html__('You are not allowed to open this page.', 'vitaliihura-checkout-for-liqpay'));
        }

        $tabs = [
            'overview' => __('Overview', 'vitaliihura-checkout-for-liqpay'),
            'settings' => __('Settings', 'vitaliihura-checkout-for-liqpay'),
            'diagnostics' => __('Diagnostics', 'vitaliihura-checkout-for-liqpay'),
            'log' => __('Log', 'vitaliihura-checkout-for-liqpay'),
        ];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only, picks the tab.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'overview';
        $tab = isset($tabs[$tab]) ? $tab : 'overview';
        ?>
        <div class="wrap fluko-admin fluko-liqpay">
            <div class="fluko-admin__hero">
                <div class="fluko-admin__hero-text">
                    <span class="fluko-admin__brand">Fluko</span>
                    <span class="fluko-admin__version">
                        <?php
                        /* translators: %s: plugin version. */
                        echo esc_html(sprintf(__('version %s', 'vitaliihura-checkout-for-liqpay'), $this->info->version));
        ?>
                    </span>
                    <h1 class="fluko-admin__title"><?php esc_html_e('LiqPay payments', 'vitaliihura-checkout-for-liqpay'); ?></h1>
                    <div class="fluko-admin__hero-meta">
                        <?php if ($this->safeMode->active()) : ?>
                            <span class="fluko-admin__hero-pill fluko-admin__hero-pill--error"><?php esc_html_e('Safe mode', 'vitaliihura-checkout-for-liqpay'); ?></span>
                        <?php endif; ?>
                        <?php foreach ($this->overview->heroPills() as [$tone, $text]) : ?>
                            <span class="fluko-admin__hero-pill<?php echo $tone !== '' ? ' fluko-admin__hero-pill--' . esc_attr($tone) : ''; ?>"><?php echo esc_html($text); ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="fluko-admin__hero-side">
                    <a class="fluko-btn fluko-btn--line" href="<?php echo esc_url(OrdersFilter::url()); ?>"><?php esc_html_e('LiqPay orders', 'vitaliihura-checkout-for-liqpay'); ?></a>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="<?php echo esc_attr(ConnectionCheck::ACTION); ?>">
                        <input type="hidden" name="tab" value="<?php echo esc_attr($tab); ?>">
                        <?php wp_nonce_field(ConnectionCheck::ACTION); ?>
                        <?php // Orange asks for the check only while the keys need it; once they passed it is a quiet repeat.?>
                        <button type="submit" class="fluko-btn <?php echo $this->overview->connection() === 'ok' ? 'fluko-btn--line' : 'fluko-btn--accent'; ?>"><?php esc_html_e('Check connection', 'vitaliihura-checkout-for-liqpay'); ?></button>
                    </form>
                </div>
            </div>

            <div class="fluko-admin__bar">
                <nav class="fluko-admin__tabs" aria-label="<?php esc_attr_e('LiqPay sections', 'vitaliihura-checkout-for-liqpay'); ?>">
                    <?php foreach ($tabs as $id => $label) : ?>
                        <a href="<?php echo esc_url($this->info->settingsUrl($id === 'overview' ? '' : $id)); ?>"
                            <?php echo $id === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                    <?php endforeach; ?>
                </nav>
                <?php $this->notices->renderToggle(); ?>
            </div>

            <?php $this->notices->renderPanel(); ?>
            <?php $this->renderMessages($tab); ?>

            <?php
            if ($tab === 'settings') {
                $this->settings->render();
            } elseif ($tab === 'diagnostics') {
                $this->diagnostics->render();
            } elseif ($tab === 'log') {
                $this->log->render();
            } else {
                $this->overview->render();
            }
        ?>
        </div>
        <?php
    }

    private function renderMessages(string $tab): void
    {
        Flash::render();

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only flag set by the diagnostics redirect.
        if ($tab === 'diagnostics' && isset($_GET['updated'])) {
            printf('<div class="fluko-admin__message fluko-admin__message--success" role="status"><p>%s</p></div>', esc_html__('Saved.', 'vitaliihura-checkout-for-liqpay'));
        }
    }
}
