<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\LiqPay;

use Fluko\LiqPay\Domain\PaymentRef;

defined('ABSPATH') || exit;

/**
 * The prefix of payment references sent to LiqPay.
 *
 * Without a prefix set by the owner, a short code made from the site address
 * is used. A copy of the shop on a staging site with the same LiqPay keys and
 * the same order numbers then issues other references, so a callback signed
 * for the copy never matches an order of the live shop, and the two sites do
 * not take each other's order_id at LiqPay. The code is not stored: a copied
 * database must not carry it over. Orders keep the references they issued,
 * so a later change of the address does not break them.
 */
final class ReferencePrefix
{
    public static function resolve(string $configured): string
    {
        $configured = trim($configured);

        return $configured !== '' && PaymentRef::isValidPrefix($configured) ? $configured : self::siteDefault();
    }

    /**
     * The prefix in force, read from the saved gateway settings.
     */
    public static function current(): string
    {
        $settings = get_option(Credentials::SETTINGS_OPTION, []);

        return self::resolve(is_array($settings) && is_string($settings['reference_prefix'] ?? null) ? $settings['reference_prefix'] : '');
    }

    /**
     * Six hex characters of the site address without the scheme, and a dash
     * that keeps the order number apart from the code.
     */
    public static function siteDefault(): string
    {
        $address = strtolower((string) preg_replace('#^https?://#i', '', untrailingslashit(home_url())));

        return substr(md5($address), 0, 6) . '-';
    }
}
