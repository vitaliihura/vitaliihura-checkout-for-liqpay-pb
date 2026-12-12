/**
 * Plugin page and order box behaviour. Plain DOM, no dependencies: every
 * part looks for its own data attribute and does nothing when it is absent.
 */
import './admin.scss';

const i18n = window.flukoLiqpayAdmin || {};

document.addEventListener('click', (event) => {
    const toggle = event.target.closest('.fluko-admin__notices-toggle');

    if (toggle) {
        const open = toggle.getAttribute('aria-expanded') !== 'true';
        const panel = document.getElementById(
            toggle.getAttribute('aria-controls')
        );

        toggle.setAttribute('aria-expanded', String(open));

        if (panel) {
            panel.hidden = !open;
        }

        return;
    }

    const copy = event.target.closest('[data-fluko-copy]');

    if (copy && navigator.clipboard) {
        navigator.clipboard.writeText(copy.dataset.flukoCopy).then(() => {
            const text = copy.textContent;

            copy.textContent = i18n.copied || text;
            window.setTimeout(() => {
                copy.textContent = text;
            }, 1600);
        });

        return;
    }

    const chip = event.target.closest('[data-fluko-insert]');

    if (chip) {
        const field = document.getElementById(chip.dataset.flukoInsert);

        if (field) {
            field.setRangeText(
                chip.textContent,
                field.selectionStart,
                field.selectionEnd,
                'end'
            );
            field.dispatchEvent(new Event('input', { bubbles: true }));
            field.focus();
        }

        return;
    }

    const replace = event.target.closest('[data-fluko-replace]');

    if (replace) {
        const holder = replace.closest('.fluko-admin__field');
        const box = holder.querySelector('[data-fluko-secret]');
        const input = holder.querySelector('[data-fluko-replace-field]');

        box.hidden = true;
        input.hidden = false;
        input.querySelector('input').focus();

        return;
    }

    const check = event.target.closest('[data-fluko-liqpay-check]');

    if (check && i18n.checkUrl) {
        checkStatus(check);
    }
});

function checkStatus(button) {
    const box = button.closest('.fluko-admin--box');
    const out = box ? box.querySelector('[data-fluko-liqpay-result]') : null;
    const say = (text) => {
        if (out) {
            out.textContent = text;
        }
    };

    button.disabled = true;
    say(i18n.checking);

    window
        .fetch(i18n.checkUrl.replace('%d', button.dataset.flukoLiqpayCheck), {
            method: 'POST',
            headers: { 'X-WP-Nonce': i18n.nonce },
            credentials: 'same-origin',
        })
        .then((response) =>
            response.json().then((json) => {
                if (!response.ok) {
                    throw new Error(json.message || i18n.checkFailed);
                }

                say(json.message);

                if (json.changed) {
                    window.location.reload();
                }
            })
        )
        .catch((error) => say(error.message || i18n.checkFailed))
        .finally(() => {
            button.disabled = false;
        });
}

/**
 * Settings form: the unsaved changes counter in the save bar and the table
 * of contents that follows the scroll.
 *
 * @param {HTMLFormElement} form The settings form.
 */
function settingsForm(form) {
    const status = form.querySelector('[data-fluko-dirty]');
    const bar = form.querySelector('.fluko-admin__savebar');
    const initial = new Map();
    const fields = () =>
        Array.from(form.elements).filter(
            (el) => el.name && el.type !== 'hidden'
        );
    const value = (el) =>
        el.type === 'checkbox' || el.type === 'radio'
            ? String(el.checked)
            : el.value;

    fields().forEach((el) => initial.set(el, value(el)));

    const update = () => {
        const changed = new Set();

        fields().forEach((el) => {
            if (!initial.has(el) || initial.get(el) !== value(el)) {
                changed.add(el.type === 'radio' ? el.name : el);
            }
        });

        if (status) {
            const count = changed.size;

            // One phrase for any number: Ukrainian and Russian plurals need more than two forms.
            status.textContent =
                count === 0
                    ? status.dataset.clean
                    : status.dataset.many.replace('%d', count);
            status.classList.toggle('fluko-status--ok', count === 0);
            status.classList.toggle('fluko-status--warning', count > 0);
        }

        // The save button turns orange only when there is something to save.
        if (bar) {
            bar.dataset.flukoState = changed.size === 0 ? 'clean' : 'dirty';
        }
    };

    form.addEventListener('input', update);
    form.addEventListener('change', update);

    const links = Array.from(form.querySelectorAll('.fluko-admin__toc a'));
    const sections = links
        .map((link) => document.getElementById(link.hash.slice(1)))
        .filter(Boolean);

    if (sections.length && 'IntersectionObserver' in window) {
        const observer = new window.IntersectionObserver(
            (entries) => {
                entries
                    .filter((entry) => entry.isIntersecting)
                    .forEach((entry) => {
                        links.forEach((link) => {
                            if (link.hash === `#${entry.target.id}`) {
                                link.setAttribute('aria-current', 'true');
                            } else {
                                link.removeAttribute('aria-current');
                            }
                        });
                    });
            },
            { rootMargin: '-30% 0px -60% 0px' }
        );

        sections.forEach((section) => observer.observe(section));
    }
}

/**
 * Keys and mode: only the parts of the mode chosen in the switch are shown,
 * with a short fade. The hidden pair stays in the form, so its keys are still
 * saved and keep serving the orders created in that mode.
 *
 * @param {HTMLFormElement} form The settings form.
 */
function modeSwitch(form) {
    const parts = Array.from(form.querySelectorAll('[data-fluko-mode]'));
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');
    const fade = (els, from, to, duration) =>
        Promise.all(
            els.map((el) =>
                el.animate
                    ? el
                          .animate([{ opacity: from }, { opacity: to }], {
                              duration,
                              easing: from ? 'ease-in' : 'ease-out',
                          })
                          .finished.catch(() => null)
                    : null
            )
        );

    form.addEventListener('change', (event) => {
        const radio = event.target;

        if (
            radio.type !== 'radio' ||
            !radio.closest('[data-fluko-mode-switch]')
        ) {
            return;
        }

        const leaving = parts.filter(
            (el) =>
                el.hasAttribute('data-fluko-current') &&
                el.dataset.flukoMode !== radio.value
        );
        const coming = parts.filter(
            (el) => el.dataset.flukoMode === radio.value
        );
        const show = () => {
            parts.forEach((el) => {
                const on = el.dataset.flukoMode === radio.value;

                el.toggleAttribute('data-fluko-current', on);
                el.classList.toggle(
                    'fluko-keys--active',
                    on && el.classList.contains('fluko-keys')
                );
            });

            if (!still.matches) {
                fade(coming, 0, 1, 200);
            }
        };

        if (still.matches || !leaving.length) {
            show();

            return;
        }

        fade(leaving, 1, 0, 120).then(show);
    });
}

/**
 * Checkout preview: the frame shows a storefront page in the store theme;
 * the form sends it the unsaved title, description, look, mode and credit
 * line, and the page reports its height back.
 *
 * @param {HTMLFormElement} form The settings form.
 */
function checkoutPreview(form) {
    const frame = form.querySelector('[data-fluko-checkout-preview]');

    if (!frame) {
        return;
    }

    const origin = frame.dataset.flukoCheckoutPreview;
    const field = (name) => form.elements.namedItem(name);
    const checked = (name, fallback) => {
        const input = form.querySelector(`input[name="${name}"]:checked`);

        return input ? input.value : fallback;
    };
    const send = () => {
        if (!frame.contentWindow) {
            return;
        }

        frame.contentWindow.postMessage(
            {
                type: 'fluko-liqpay-preview',
                title: field(frame.dataset.title)?.value || '',
                description: field(frame.dataset.description)?.value || '',
                style: checked(frame.dataset.style, 'theme'),
                test: checked(frame.dataset.mode, 'test') === 'test',
                credit: Boolean(field(frame.dataset.credit)?.checked),
            },
            origin
        );
    };

    window.addEventListener('message', (event) => {
        if (
            event.origin === origin &&
            event.source === frame.contentWindow &&
            event.data?.type === 'fluko-liqpay-preview-height'
        ) {
            frame.style.height = `${Math.min(
                Math.max(Number(event.data.height) || 0, 60),
                600
            )}px`;
        }
    });
    frame.addEventListener('load', send);
    form.addEventListener('input', send);
    form.addEventListener('change', send);
}

document.querySelectorAll('[data-fluko-settings]').forEach((form) => {
    settingsForm(form);
    modeSwitch(form);
    checkoutPreview(form);
});
