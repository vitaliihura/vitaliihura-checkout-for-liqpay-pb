/**
 * The checkout preview page inside the Settings tab. It takes the unsaved
 * values from the settings screen and reports its height back, so the frame
 * fits the content. Messages from any other origin are ignored.
 */
import { applyScheme } from './js/scheme';
import './checkout-preview.scss';

const admin = (window.flukoLiqpayPreview || {}).admin || '';
const root = document.querySelector('[data-fluko-preview-root]');

const height = () => {
    if (root && window.parent !== window && admin) {
        window.parent.postMessage(
            {
                type: 'fluko-liqpay-preview-height',
                height: Math.ceil(
                    root.getBoundingClientRect().bottom + window.scrollY
                ),
            },
            admin
        );
    }
};

const update = (data) => {
    const method = root.querySelector('.fluko-liqpay-method');

    if (!method) {
        return;
    }

    const title = root.querySelector('[data-fluko-preview-title]');
    const content = root.querySelector('[data-fluko-preview-content]');
    const text = method.querySelector('.fluko-liqpay-method__text');
    const test = method.querySelector('.fluko-liqpay-method__test');
    const credit = method.querySelector('.fluko-liqpay-method__credit');

    title.textContent = data.title;
    method.querySelector('.fluko-liqpay-method__description').textContent =
        data.description;
    text.hidden = data.description === '';
    test.hidden = !data.test;
    credit.hidden = !data.credit;
    content.hidden = text.hidden && test.hidden && credit.hidden;
    method.dataset.flukoStyle = data.style;
    applyScheme(method);
    height();
};

window.addEventListener('message', (event) => {
    if (
        event.origin !== admin ||
        !event.data ||
        event.data.type !== 'fluko-liqpay-preview'
    ) {
        return;
    }

    update(event.data);
});

if (root) {
    root.querySelectorAll('.fluko-liqpay-method').forEach(applyScheme);

    if ('ResizeObserver' in window) {
        new window.ResizeObserver(height).observe(root);
    }

    height();
    window.addEventListener('load', height);
}

// The form only shows the method: Enter in it must not send anything.
root?.querySelector('form')?.addEventListener('submit', (event) => {
    event.preventDefault();
});
