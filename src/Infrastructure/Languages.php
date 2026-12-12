<?php

declare(strict_types=1);

namespace Fluko\LiqPay\Infrastructure;

defined('ABSPATH') || exit;

/**
 * Site languages from Polylang, WPML or TranslatePress, for the settings that
 * have a text per language: the method title, its description and the payment
 * purpose. Translations live next to the setting under `<key>_i18n` as
 * locale => text, the same way 1.0.1 kept them, so they carry over unchanged.
 */
final class Languages
{
    /** Locale the order was placed in, saved when the buyer is sent to LiqPay. */
    public const ORDER_META = '_fluko_liqpay_locale';
    /** The same, written by 1.0.1. */
    public const LEGACY_ORDER_META = '_pglp_locale';
    /**
     * Form field with the language of the checkout page. Checkout runs in an
     * AJAX or REST request, where Polylang without its WooCommerce add-on
     * falls back to the default language, so the page passes its own.
     */
    public const FIELD = 'fluko_liqpay_locale';

    /** @var list<array{locale: string, code: string, name: string}>|null */
    private static ?array $languages = null;

    /**
     * Site languages, the default one first. A site without a multilingual
     * plugin has one language, its own locale.
     *
     * @return list<array{locale: string, code: string, name: string}>
     */
    public static function all(): array
    {
        if (self::$languages !== null) {
            return self::$languages;
        }

        $languages = self::fromPolylang() ?: self::fromWpml() ?: self::fromTranslatePress();

        /**
         * Filters the languages that get their own title, description and
         * payment purpose fields.
         *
         * @since 2.0.0
         *
         * @param list<array{locale: string, code: string, name: string}> $languages Default language first.
         */
        $filtered = apply_filters('fluko_liqpay_languages', $languages);
        $filtered = apply_filters_deprecated('pglp_languages', [$filtered], '2.0.0', 'fluko_liqpay_languages');
        $languages = is_array($filtered) ? self::clean($filtered) : $languages;

        if ($languages === []) {
            $locale = get_locale();
            $languages = [['locale' => $locale, 'code' => substr($locale, 0, 2), 'name' => self::name($locale)]];
        }

        self::$languages = self::defaultFirst($languages);

        return self::$languages;
    }

    /**
     * Languages other than the default one: those get the extra fields.
     *
     * @return list<array{locale: string, code: string, name: string}>
     */
    public static function others(): array
    {
        return array_slice(self::all(), 1);
    }

    public static function defaultLocale(): string
    {
        return self::all()[0]['locale'];
    }

    /**
     * The locale a text is shown in: the order's own when there is an order,
     * otherwise the visitor's.
     */
    public static function current(?\WC_Order $order = null): string
    {
        $locale = $order instanceof \WC_Order ? self::ofOrder($order) : '';

        if ($locale === '') {
            $locale = self::requested();
        }

        return $locale !== '' ? $locale : determine_locale();
    }

    public static function ofOrder(\WC_Order $order): string
    {
        foreach ([self::ORDER_META, self::LEGACY_ORDER_META] as $key) {
            $locale = $order->get_meta($key);

            if (is_string($locale) && $locale !== '') {
                return $locale;
            }
        }

        // WPML records the order language as a two letter code.
        $wpml = $order->get_meta('wpml_language');

        if (is_string($wpml) && $wpml !== '') {
            foreach (self::all() as $language) {
                if ($language['code'] === $wpml) {
                    return $language['locale'];
                }
            }
        }

        return '';
    }

    /**
     * Remembers the order language when the site has more than one, so the
     * payment purpose and later texts follow the buyer's language.
     */
    public static function remember(\WC_Order $order): void
    {
        if (count(self::all()) > 1) {
            $order->update_meta_data(self::ORDER_META, self::requested() ?: determine_locale());
        }
    }

    /**
     * The checkout page language sent in FIELD: posted by the classic form,
     * inside post_data when the classic checkout refreshes its payment list,
     * or as payment data of the Checkout block. Only a site language counts.
     */
    public static function requested(): string
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce checks the checkout nonce itself; the value only picks one of the site languages.
        $value = isset($_POST[self::FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::FIELD])) : null;

        if ($value === null && isset($_POST['post_data']) && is_string($_POST['post_data'])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the form string is only parsed; the one field read from it is checked below.
            parse_str(wp_unslash($_POST['post_data']), $fields);
            $value = $fields[self::FIELD] ?? null;
        }
        // phpcs:enable

        if (! is_string($value) || $value === '' || count(self::all()) < 2) {
            return '';
        }

        $value = self::sanitizeLocale($value);

        foreach (self::all() as $language) {
            if ($language['locale'] === $value) {
                return $value;
            }
        }

        return '';
    }

    /**
     * The text for a locale, or the default when there is none. uk and uk_UA
     * find each other; two regional variants do not, so a pt_BR buyer does not
     * get European Portuguese just because nobody translated pt_BR.
     *
     * @param mixed $translations locale => text.
     */
    public static function pick(string $default, $translations, string $locale): string
    {
        if (! is_array($translations) || $translations === []) {
            return $default;
        }

        if (is_string($translations[$locale] ?? null) && trim($translations[$locale]) !== '') {
            return $translations[$locale];
        }

        $code = substr($locale, 0, 2);
        $regional = strlen($locale) > 2;

        foreach ($translations as $key => $value) {
            $key = (string) $key;

            if (substr($key, 0, 2) !== $code || ! is_string($value) || trim($value) === '') {
                continue;
            }

            if (! $regional || strlen($key) <= 2) {
                return $value;
            }
        }

        return $default;
    }

    /**
     * Calls a function of Polylang or WPML, which may not be loaded.
     */
    private static function external(string $function, mixed ...$args): mixed
    {
        return is_callable($function) ? call_user_func_array($function, $args) : null;
    }

    /**
     * Keeps a locale to letters, digits, dash and underscore, as stored keys.
     */
    public static function sanitizeLocale(string $locale): string
    {
        return (string) preg_replace('/[^A-Za-z0-9_-]/', '', $locale);
    }

    /**
     * For tests: the language list is read once per request.
     */
    public static function reset(): void
    {
        self::$languages = null;
    }

    /**
     * @return list<array{locale: string, code: string, name: string}>
     */
    private static function fromPolylang(): array
    {
        if (! function_exists('pll_languages_list')) {
            return [];
        }

        $locales = self::external('pll_languages_list', ['fields' => 'locale']);
        $slugs = self::external('pll_languages_list', ['fields' => 'slug']);
        $names = self::external('pll_languages_list', ['fields' => 'name']);

        if (! is_array($locales)) {
            return [];
        }

        $languages = [];

        foreach (array_values($locales) as $index => $locale) {
            $languages[] = [
                'locale' => (string) $locale,
                'code' => (string) (is_array($slugs) ? ($slugs[$index] ?? substr((string) $locale, 0, 2)) : substr((string) $locale, 0, 2)),
                'name' => (string) (is_array($names) ? ($names[$index] ?? self::name((string) $locale)) : self::name((string) $locale)),
            ];
        }

        return self::clean($languages);
    }

    /**
     * @return list<array{locale: string, code: string, name: string}>
     */
    private static function fromWpml(): array
    {
        if (! function_exists('icl_get_languages')) {
            return [];
        }

        $list = self::external('icl_get_languages', 'skip_missing=0');

        if (! is_array($list)) {
            return [];
        }

        $languages = [];

        foreach ($list as $code => $language) {
            if (! is_array($language)) {
                continue;
            }

            $locale = (string) ($language['default_locale'] ?? $code);
            $name = (string) ($language['translated_name'] ?? '');
            $name = $name !== '' ? $name : (string) ($language['native_name'] ?? '');
            $languages[] = ['locale' => $locale, 'code' => (string) $code, 'name' => $name !== '' ? $name : self::name($locale)];
        }

        return self::clean($languages);
    }

    /**
     * @return list<array{locale: string, code: string, name: string}>
     */
    private static function fromTranslatePress(): array
    {
        $settings = get_option('trp_settings', []);

        if (! is_array($settings) || ! is_array($settings['translation-languages'] ?? null)) {
            return [];
        }

        $languages = [];

        foreach ($settings['translation-languages'] as $locale) {
            $locale = (string) $locale;
            $languages[] = ['locale' => $locale, 'code' => substr($locale, 0, 2), 'name' => self::name($locale)];
        }

        return self::clean($languages);
    }

    /**
     * @param list<array{locale: string, code: string, name: string}> $languages
     *
     * @return list<array{locale: string, code: string, name: string}>
     */
    private static function defaultFirst(array $languages): array
    {
        $default = self::siteDefault();

        foreach ($languages as $index => $language) {
            if ($index > 0 && $language['locale'] === $default) {
                unset($languages[$index]);
                array_unshift($languages, $language);
                break;
            }
        }

        return array_values($languages);
    }

    private static function siteDefault(): string
    {
        if (function_exists('pll_default_language')) {
            $locale = self::external('pll_default_language', 'locale');

            if (is_string($locale) && $locale !== '') {
                return $locale;
            }
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own filter, read to learn the default language.
        $wpml = apply_filters('wpml_default_language', null);

        if (is_string($wpml) && $wpml !== '' && function_exists('icl_get_languages')) {
            $list = self::external('icl_get_languages', 'skip_missing=0');

            if (is_array($list) && is_array($list[$wpml] ?? null) && is_string($list[$wpml]['default_locale'] ?? null)) {
                return $list[$wpml]['default_locale'];
            }
        }

        $trp = get_option('trp_settings', []);

        if (is_array($trp) && is_string($trp['default-language'] ?? null) && $trp['default-language'] !== '') {
            return $trp['default-language'];
        }

        return get_locale();
    }

    /**
     * @param array<mixed> $languages
     *
     * @return list<array{locale: string, code: string, name: string}>
     */
    private static function clean(array $languages): array
    {
        $clean = [];

        foreach ($languages as $language) {
            if (! is_array($language)) {
                continue;
            }

            $locale = self::sanitizeLocale((string) ($language['locale'] ?? ''));

            if ($locale === '' || isset($clean[$locale])) {
                continue;
            }

            $clean[$locale] = [
                'locale' => $locale,
                'code' => (string) ($language['code'] ?? substr($locale, 0, 2)),
                'name' => (string) ($language['name'] ?? self::name($locale)),
            ];
        }

        return array_values($clean);
    }

    /**
     * A readable name for a locale when the multilingual plugin gives none.
     */
    private static function name(string $locale): string
    {
        $names = [
            'uk' => 'Українська',
            'ru' => 'Русский',
            'en' => 'English',
            'pl' => 'Polski',
            'de' => 'Deutsch',
            'fr' => 'Français',
            'es' => 'Español',
            'it' => 'Italiano',
            'cs' => 'Čeština',
            'ro' => 'Română',
            'lt' => 'Lietuvių',
            'lv' => 'Latviešu',
            'et' => 'Eesti',
            'bg' => 'Български',
            'hu' => 'Magyar',
            'tr' => 'Türkçe',
            'pt' => 'Português',
            'nl' => 'Nederlands',
            'sv' => 'Svenska',
            'he' => 'עברית',
            'ka' => 'ქართული',
        ];

        return $names[strtolower(substr($locale, 0, 2))] ?? $locale;
    }
}
