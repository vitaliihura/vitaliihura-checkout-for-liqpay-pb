<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure\WooCommerce;

defined('ABSPATH') || exit;

/**
 * Numeric ISO 3166-1 codes LiqPay expects in `sender_country_code`, for the
 * countries the plugin 1.0.1 already sent.
 */
final class Countries
{
    private const NUMERIC = [
        'AT' => '040',
        'AU' => '036',
        'AZ' => '031',
        'BE' => '056',
        'BG' => '100',
        'BY' => '112',
        'CA' => '124',
        'CH' => '756',
        'CN' => '156',
        'CY' => '196',
        'CZ' => '203',
        'DE' => '276',
        'DK' => '208',
        'EE' => '233',
        'ES' => '724',
        'FI' => '246',
        'FR' => '250',
        'GB' => '826',
        'GE' => '268',
        'GR' => '300',
        'HR' => '191',
        'HU' => '348',
        'IE' => '372',
        'IL' => '376',
        'IT' => '380',
        'JP' => '392',
        'KZ' => '398',
        'LT' => '440',
        'LU' => '442',
        'LV' => '428',
        'MD' => '498',
        'NL' => '528',
        'NO' => '578',
        'NZ' => '554',
        'PL' => '616',
        'PT' => '620',
        'RO' => '642',
        'SE' => '752',
        'SI' => '705',
        'SK' => '703',
        'TR' => '792',
        'UA' => '804',
        'US' => '840',
    ];

    public static function numeric(string $alpha2): string
    {
        return self::NUMERIC[strtoupper($alpha2)] ?? '';
    }
}
