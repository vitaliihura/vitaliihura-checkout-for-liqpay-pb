<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Admin;

use Fluko\LiqPay\Infrastructure\Order\PaymentStore;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;
use Fluko\LiqPay\Kernel\RunsInSafeMode;

defined('ABSPATH') || exit;

/**
 * "All LiqPay orders" on the plugin page: the core orders list filtered by
 * the payment method, with HPOS and with orders stored as posts. The
 * attention view narrows it to orders the plugin could not settle, so the
 * full list gets core paging and bulk actions.
 */
final class OrdersFilter implements RunsInSafeMode
{
    private const PARAM = 'fluko_liqpay_orders';
    public const ATTENTION = 'attention';
    /** wc_get_orders() argument that the posts storage turns into the attention meta query. */
    private const QUERY_VAR = 'fluko_liqpay_attention';

    public function register(): void
    {
        add_filter('woocommerce_order_list_table_prepare_items_query_args', [$this, 'hpos']);
        add_action('pre_get_posts', [$this, 'posts']);
        add_filter('woocommerce_order_data_store_cpt_get_orders_query', [$this, 'postsQuery'], 10, 2);
        add_action('admin_notices', [$this, 'notice']);
    }

    /**
     * Core keeps its title and status counts for the whole store, so the
     * filtered list says what it shows and how to leave it.
     */
    public function notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if ($screen === null || ! in_array($screen->id, ['woocommerce_page_wc-orders', 'edit-shop_order'], true) || ! $this->requested()) {
            return;
        }

        $text = $this->attention()
            ? __('Only LiqPay orders that need attention are shown.', 'vitaliihura-checkout-for-liqpay')
            : __('Only orders paid with LiqPay are shown.', 'vitaliihura-checkout-for-liqpay');

        wp_admin_notice(
            sprintf(
                '%s <a href="%s">%s</a>',
                esc_html($text),
                esc_url(remove_query_arg([self::PARAM, 'paged'])),
                esc_html__('Show all orders', 'vitaliihura-checkout-for-liqpay'),
            ),
            ['type' => 'info'],
        );
    }

    /**
     * wc_get_orders() arguments for orders that need a person. HPOS reads
     * meta_query directly; the posts storage drops it with a doing-it-wrong
     * notice, so there a flag goes in and postsQuery() adds the condition.
     *
     * @return array<string, mixed>
     */
    public static function attentionArgs(): array
    {
        $hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        return $hpos
            ? ['meta_query' => self::attentionQuery()] // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screen, one short page.
            : [self::QUERY_VAR => true];
    }

    /**
     * @param array<string, mixed> $wpArgs    WP_Query arguments built by the posts storage.
     * @param array<string, mixed> $queryVars wc_get_orders() arguments.
     *
     * @return array<string, mixed>
     */
    public function postsQuery(array $wpArgs, array $queryVars): array
    {
        if (! empty($queryVars[self::QUERY_VAR])) {
            $wpArgs['meta_query'] = isset($wpArgs['meta_query']) && is_array($wpArgs['meta_query']) ? $wpArgs['meta_query'] : []; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin screen, one short page.
            $wpArgs['meta_query'][] = self::attentionQuery();
        }

        return $wpArgs;
    }

    public static function url(string $view = ''): string
    {
        $hpos = class_exists(\Automattic\WooCommerce\Utilities\OrderUtil::class)
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

        return add_query_arg(self::PARAM, $view === self::ATTENTION ? self::ATTENTION : '1', admin_url($hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order'));
    }

    /**
     * Orders with an open attention item or a refund without an answer.
     *
     * @return array<int|string, mixed>
     */
    public static function attentionQuery(): array
    {
        return [
            'relation' => 'OR',
            ['key' => PaymentStore::ATTENTION, 'compare' => 'EXISTS'],
            ['key' => PaymentStore::REFUND_PENDING, 'compare' => 'EXISTS'],
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    public function hpos(array $args): array
    {
        if ($this->requested()) {
            $args['payment_method'] = Gateway::ID;

            if ($this->attention()) {
                $args['meta_query'] = isset($args['meta_query']) && is_array($args['meta_query']) && $args['meta_query'] !== [] // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list, paged by core.
                    ? ['relation' => 'AND', $args['meta_query'], self::attentionQuery()]
                    : self::attentionQuery();
            }
        }

        return $args;
    }

    public function posts(\WP_Query $query): void
    {
        if (! is_admin() || ! $query->is_main_query() || $query->get('post_type') !== 'shop_order' || ! $this->requested()) {
            return;
        }

        $method = ['key' => '_payment_method', 'value' => Gateway::ID];
        // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin list, the same query core runs for its own filters.
        $query->set('meta_query', $this->attention() ? ['relation' => 'AND', $method, self::attentionQuery()] : [$method]);
    }

    private function requested(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only list filter.
        return isset($_GET[self::PARAM]) && current_user_can('edit_shop_orders');
    }

    private function attention(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only list filter.
        return isset($_GET[self::PARAM]) && sanitize_key(wp_unslash($_GET[self::PARAM])) === self::ATTENTION;
    }
}
