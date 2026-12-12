/**
 * Storefront behaviour: the close button of the notice and the light or
 * dark variant of the Fluko style. The close button stays hidden until this
 * script runs, so without JavaScript nothing broken is shown.
 */
import { __ } from '@wordpress/i18n';

import { applyScheme } from './js/scheme';
import './storefront.scss';

const closeNotice = (notice) => {
    notice.remove();
};

document.querySelectorAll('[data-fluko-liqpay-notice]').forEach((notice) => {
    const button = notice.querySelector('[data-fluko-liqpay-close]');

    if (!button) {
        return;
    }

    button.hidden = false;
    button.setAttribute(
        'aria-label',
        __('Close the notice', 'vitaliihura-checkout-for-liqpay')
    );
    button.addEventListener('click', () => closeNotice(notice));
});

// The classic checkout reloads the payment list after every change of the
// address, so new method blocks are picked up as they appear.
const schemes = () =>
    document
        .querySelectorAll('.fluko-liqpay-method[data-fluko-style="brand"]')
        .forEach(applyScheme);

schemes();

if ('MutationObserver' in window && document.querySelector('form.checkout')) {
    new window.MutationObserver(schemes).observe(
        document.querySelector('form.checkout'),
        { childList: true, subtree: true }
    );
}
