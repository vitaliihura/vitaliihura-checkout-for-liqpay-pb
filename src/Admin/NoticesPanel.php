<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

defined('ABSPATH') || exit;

/**
 * Notices of WordPress and other plugins on the plugin page. They are taken
 * off the core hooks before core prints them and shown in one panel under
 * the tabs, so they do not land under the hero. Nothing is dropped: errors
 * open the panel by themselves.
 */
final class NoticesPanel
{
    private const HOOKS = ['admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices'];

    /** @var array<non-empty-string, \WP_Hook> */
    private array $captured = [];

    private ?string $html = null;

    /**
     * Runs on load-{page}, before core prints the notices.
     */
    public function capture(): void
    {
        global $wp_filter;

        foreach (self::HOOKS as $hook) {
            if (isset($wp_filter[$hook]) && $wp_filter[$hook] instanceof \WP_Hook) {
                // Cloned: remove_all_actions() empties the same object.
                $this->captured[$hook] = clone $wp_filter[$hook];
                remove_all_actions($hook);
            }
        }
    }

    public function html(): string
    {
        if ($this->html !== null) {
            return $this->html;
        }

        global $wp_filter;

        ob_start();

        foreach ($this->captured as $hook => $callbacks) {
            $wp_filter[$hook] = $callbacks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- puts back what capture() took off.
            do_action($hook); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- replays the core notice hooks.
        }

        $this->html = trim((string) ob_get_clean());

        return $this->html;
    }

    public function count(): int
    {
        return (int) preg_match_all('/<div[^>]+class=["\'][^"\']*\b(?:notice|updated|error|update-nag)\b/', $this->html());
    }

    public function hasError(): bool
    {
        return preg_match('/class=["\'][^"\']*\b(?:notice-error|error)\b/', $this->html()) === 1;
    }

    public function renderToggle(): void
    {
        $count = $this->count();

        if ($count === 0) {
            return;
        }
        ?>
        <button type="button" class="fluko-admin__notices-toggle" data-level="<?php echo esc_attr($this->hasError() ? 'error' : 'info'); ?>"
            aria-expanded="<?php echo $this->hasError() ? 'true' : 'false'; ?>" aria-controls="fluko-liqpay-notices">
            <?php esc_html_e('WordPress notices', 'vitaliihura-checkout-for-liqpay'); ?>
            <span class="fluko-admin__notices-count"><?php echo esc_html((string) $count); ?></span>
            <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 15.5 5.5 9l1.4-1.4 5.1 5.1 5.1-5.1L18.5 9z"/></svg>
        </button>
        <?php
    }

    public function renderPanel(): void
    {
        if ($this->count() === 0) {
            // Core moves notices printed later right after this line.
            echo '<hr class="wp-header-end">';

            return;
        }
        ?>
        <div class="fluko-admin__notices" id="fluko-liqpay-notices" <?php echo $this->hasError() ? '' : 'hidden'; ?>>
            <p class="fluko-admin__notices-title"><?php esc_html_e('Messages from WordPress and other plugins. They are kept here so they do not cover the page.', 'vitaliihura-checkout-for-liqpay'); ?></p>
            <hr class="wp-header-end">
            <?php echo $this->html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- notices of core and other plugins, escaped by their authors.?>
        </div>
        <?php
    }
}
