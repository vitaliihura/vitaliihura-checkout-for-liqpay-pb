/**
 * The LiqPay method in the Checkout block. Payment happens on the LiqPay
 * page, so the block shows the title, the description and the test mode
 * note, in the same markup as templates/checkout/method.php.
 */
import { registerPaymentMethod } from '@woocommerce/blocks-registry';
import { getSetting } from '@woocommerce/settings';
import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import { applyScheme } from './js/scheme';

const settings = getSetting('pglp_liqpay_data', {});
// The server sends plain text with entities decoded; React escapes it.
const title =
    settings.title ||
    __('Card, Apple Pay, Google Pay', 'vitaliihura-checkout-for-liqpay');
const description = settings.description || '';
const style = settings.style || 'theme';
const test = Boolean(settings.test);
const credit = Boolean(settings.credit);
const creditUrl = settings.creditUrl || '';
/* translators: %s: the author's name, linked to the author's site. */
const creditLine = __(
    'Fluko payments by %s',
    'vitaliihura-checkout-for-liqpay'
);
// The translated line keeps %s where the linked name goes.
const [creditBefore = '', creditAfter = ''] = creditLine.split('%s');
const icon = settings.icon || 'card';
const iconUrl = settings.iconUrl || '';
const iconHeight = Number(settings.iconHeight) || 24;
// Language of the checkout page; empty on a site with one language.
const locale = settings.locale || '';

// The plugin's own card outline or the store's image; no LiqPay or card
// scheme logos ship with the plugin.
const Icon = () => {
    if (icon === 'custom' && iconUrl) {
        return (
            <img
                className="fluko-liqpay-icon"
                src={iconUrl}
                alt=""
                height={iconHeight}
                style={{ maxHeight: `${iconHeight}px`, width: 'auto' }}
            />
        );
    }

    if (icon !== 'card') {
        return null;
    }

    return (
        <svg
            className="fluko-liqpay-icon"
            width={iconHeight}
            height={iconHeight}
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.8"
            strokeLinecap="round"
            strokeLinejoin="round"
            aria-hidden="true"
            focusable="false"
        >
            <rect x="2.5" y="5" width="19" height="14" rx="2.5" />
            <path d="M2.5 10h19M6.5 15h4" />
        </svg>
    );
};

// A component, not an element: the block passes props to the label and an
// element would print them as HTML attributes.
const Label = () => (
    <span className="fluko-liqpay-label">
        <span>{title}</span>
        <Icon />
    </span>
);

const Lock = () => (
    <svg
        className="fluko-liqpay-method__icon"
        width="16"
        height="16"
        viewBox="0 0 16 16"
        aria-hidden="true"
        focusable="false"
    >
        <path
            fill="currentColor"
            d="M8 1a3.5 3.5 0 0 0-3.5 3.5V6H4a1.5 1.5 0 0 0-1.5 1.5v6A1.5 1.5 0 0 0 4 15h8a1.5 1.5 0 0 0 1.5-1.5v-6A1.5 1.5 0 0 0 12 6h-.5V4.5A3.5 3.5 0 0 0 8 1Zm2 5H6V4.5a2 2 0 1 1 4 0V6Z"
        />
    </svg>
);

// A callback ref checks the scheme on every mount: multi-step checkouts
// show the method late.
const scheme = (el) => {
    if (el) {
        applyScheme(el);
    }
};

// The Store API request does not tell a multilingual plugin which page it
// came from, so the page language goes with the payment data and the order
// keeps the buyer's language (Languages::FIELD on the server).
const usePageLanguage = (eventRegistration) => {
    const onPaymentSetup = eventRegistration?.onPaymentSetup;

    useEffect(() => {
        if (!locale || !onPaymentSetup) {
            return undefined;
        }

        return onPaymentSetup(() => ({
            type: 'success',
            meta: { paymentMethodData: { fluko_liqpay_locale: locale } },
        }));
    }, [onPaymentSetup]);
};

const Content = ({ eventRegistration }) => {
    usePageLanguage(eventRegistration);

    if (!description && !test && !credit) {
        return null;
    }

    return (
        <div
            className="fluko-liqpay-method"
            data-fluko-style={style}
            ref={scheme}
        >
            {description && (
                <p className="fluko-liqpay-method__text">
                    <Lock />
                    <span className="fluko-liqpay-method__description">
                        {description}
                    </span>
                </p>
            )}
            {test && (
                <p className="fluko-liqpay-method__test">
                    <span className="fluko-liqpay-method__badge">
                        {__('Test mode', 'vitaliihura-checkout-for-liqpay')}
                    </span>{' '}
                    <span>
                        {__(
                            'No money is taken.',
                            'vitaliihura-checkout-for-liqpay'
                        )}
                    </span>
                </p>
            )}
            {credit && (
                <p className="fluko-liqpay-method__credit">
                    {creditBefore}
                    {/* Browsers send only the store origin, so the author sees which stores use it. */}
                    {/* eslint-disable-next-line react/jsx-no-target-blank */}
                    <a href={creditUrl} target="_blank" rel="noopener nofollow">
                        Vitalii Hura
                    </a>
                    {creditAfter}
                </p>
            )}
        </div>
    );
};

registerPaymentMethod({
    name: 'pglp_liqpay',
    label: <Label />,
    ariaLabel: title,
    content: <Content />,
    edit: <Content />,
    canMakePayment: () => true,
    supports: {
        features: settings.supports || ['products'],
    },
});
