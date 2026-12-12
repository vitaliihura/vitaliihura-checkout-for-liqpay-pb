# Fluko Payments with LiqPay for WooCommerce

Take card, Apple Pay, Google Pay and Privat24 payments in WooCommerce through
[LiqPay](https://www.liqpay.ua/), the payment service of PrivatBank.

On the WordPress plugin directory:
[wordpress.org/plugins/vitaliihura-checkout-for-liqpay](https://wordpress.org/plugins/vitaliihura-checkout-for-liqpay/)

This plugin is free and independent. It is not made or supported by LiqPay or
PrivatBank.

## What it does

The customer pays on the secure LiqPay page and comes back to the store. The
order is marked as paid on its own.

- Works with the block checkout, the classic checkout and the order pay page.
- Marks an order as paid only after LiqPay confirms the payment and the amount
  and currency match the order.
- If the confirmation from LiqPay is late or lost, the plugin asks LiqPay
  itself. Any order can also be checked with one click.
- Full and partial refunds from the order screen.
- Test mode with sandbox keys, which can be shown to store managers only.
- Separate texts for each language of a multilingual store.
- Diagnostics and a log for the cases when something goes wrong.

## Requirements

- WordPress 6.7 or newer
- WooCommerce 10.0 or newer
- PHP 8.1 or newer
- A LiqPay merchant account, store currency UAH, USD or EUR

## Installation

Install the plugin from the WordPress plugin directory, or download the archive
from the release on this page and upload it on the Plugins screen.

Then open WooCommerce > Fluko LiqPay > Settings, enter the keys from your
LiqPay account and turn on Take payments with LiqPay.

## Help

Questions go to the
[support forum](https://wordpress.org/support/plugin/vitaliihura-checkout-for-liqpay/).
Security issues go to support@vitaliihura.com, see [SECURITY.md](SECURITY.md).

## For developers

The compiled scripts and styles in `assets/dist` are built from `assets/src`:

```bash
npm ci && npm run build
```

Actions and filters start with `fluko_liqpay_` and are documented in the code
with the version that added them. The checkout templates can be copied to
`yourtheme/vitaliihura-checkout-for-liqpay/` and changed there.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
