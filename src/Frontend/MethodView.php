<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Frontend;

use Fluko\LiqPay\Domain\Mode;
use Fluko\LiqPay\Infrastructure\WooCommerce\Gateway;

defined('ABSPATH') || exit;

/**
 * What the customer sees under the LiqPay method at checkout. The classic
 * checkout, the Checkout block and the admin preview print the same markup,
 * so the preview shows exactly what the store shows.
 */
final class MethodView
{
    /** The author's site behind the name in the optional credit line. */
    public const CREDIT_URL = 'https://vitaliihura.com/';

    public const STYLES = ['theme', 'brand', 'none'];

    public function __construct(private readonly TemplateLoader $templates) {}

    /**
     * Theme style by default: payment elements follow the store look.
     */
    public static function style(string $stored): string
    {
        /**
         * Filters how the LiqPay method looks at checkout.
         *
         * @since 2.0.0
         *
         * @param string $style theme: follows the store theme, brand: Fluko style,
         *                      none: markup only, the theme styles everything.
         */
        $style = apply_filters('fluko_liqpay_style_mode', $stored);

        return is_string($style) && in_array($style, self::STYLES, true) ? $style : 'theme';
    }

    /**
     * @return array{description: string, style: string, test: bool, credit: bool, creditUrl: string}
     */
    public static function args(Gateway $gateway): array
    {
        return [
            'description' => $gateway->get_description(),
            'style' => self::style((string) $gateway->get_option('style_mode', 'theme')),
            'test' => $gateway->mode() === Mode::Test,
            // Off unless the store owner turns it on (guideline 10 of the plugin directory).
            'credit' => $gateway->get_option('show_credit', 'no') === 'yes',
            'creditUrl' => self::CREDIT_URL,
        ];
    }

    /**
     * @param array{description: string, style: string, test: bool, credit: bool, creditUrl: string} $args
     * @param bool $always Print the empty parts hidden, for the preview that fills them later.
     */
    public function render(array $args, bool $always = false): string
    {
        if (! $always && $args['description'] === '' && ! $args['test'] && ! $args['credit']) {
            return '';
        }

        return $this->templates->render('checkout/method', $args);
    }
}
