/**
 * Light or dark variant of the Fluko style. prefers-color-scheme tells the
 * system setting of the buyer, not the colour of the store, so the variant
 * follows the first opaque background above the element instead.
 */

/**
 * @param {Element} root Element inside the store page.
 * @return {'light'|'dark'} Dark when white text reads better than black.
 */
export function detectScheme(root) {
    for (let node = root.parentElement; node; node = node.parentElement) {
        const parts = window
            .getComputedStyle(node)
            .backgroundColor.match(/[\d.]+/g);

        if (!parts || parts.length < 3) {
            continue;
        }

        const [r, g, b, a = 1] = parts.map(Number);

        if (a < 1) {
            continue;
        }

        const lin = (c) => {
            const v = c / 255;

            return v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4;
        };
        const luminance = 0.2126 * lin(r) + 0.7152 * lin(g) + 0.0722 * lin(b);

        return luminance < 0.179 ? 'dark' : 'light';
    }

    return 'light';
}

/**
 * Sets data-fluko-scheme on a method block in the Fluko style.
 *
 * @param {HTMLElement} el The .fluko-liqpay-method element.
 */
export function applyScheme(el) {
    if (el.dataset.flukoStyle === 'brand') {
        el.dataset.flukoScheme = detectScheme(el);
    } else {
        delete el.dataset.flukoScheme;
    }
}
