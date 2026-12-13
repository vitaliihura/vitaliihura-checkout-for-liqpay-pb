# Fluko Payments with LiqPay for WooCommerce

![Fluko Payments with LiqPay for WooCommerce](.wordpress-org/banner-1544x500.png)

Take card, Apple Pay, Google Pay and Privat24 payments in WooCommerce through
[LiqPay](https://www.liqpay.ua/), the payment service of PrivatBank. Refunds
right from the order screen.

On the WordPress plugin directory:
[wordpress.org/plugins/vitaliihura-checkout-for-liqpay](https://wordpress.org/plugins/vitaliihura-checkout-for-liqpay/)

The plugin is free, there is no paid version. It is an independent plugin, not
made or supported by LiqPay or PrivatBank.

## What it does

<img src=".wordpress-org/screenshot-4.png" alt="The LiqPay method at the block checkout" width="640">

The customer pays on the secure LiqPay page and comes back to the store. The
order is marked as paid on its own.

- Works with the block checkout, the classic checkout and the order pay page.
- Marks an order as paid only after LiqPay confirms the payment and the amount
  and currency match the order.
- If the confirmation from LiqPay is late or lost, the plugin asks LiqPay
  itself. Any order can also be checked with one click.
- Full and partial refunds from the order screen. The order shows the LiqPay
  payment ID, the masked card number, the bank and the LiqPay fee.
- Test mode with sandbox keys, which can be shown to store managers only.
- The method follows the look of the theme or uses the Fluko style.
- Separate texts for each language of a multilingual store: Polylang, WPML or
  TranslatePress.
- Diagnostics and a log for the cases when something goes wrong. Card details
  and keys never get into the log.

| An order after a partial refund | Keys and test mode |
|---|---|
| ![The order screen with the LiqPay box after a partial refund](.wordpress-org/screenshot-3.png) | ![Live and sandbox keys, test mode for store managers only](.wordpress-org/screenshot-2.png) |

<img src=".wordpress-org/screenshot-1.png" alt="The settings screen with a preview of the checkout" width="820">

## Requirements

- WordPress 6.7 or newer
- WooCommerce 10.0 or newer
- PHP 8.1 or newer
- A LiqPay merchant account, store currency UAH, USD or EUR

## Installation

Install the plugin from the WordPress plugin directory, or download the archive
from the release on this page and upload it on the Plugins screen.

Then open WooCommerce > Fluko LiqPay > Settings, enter the keys from your
LiqPay account and turn on Take payments with LiqPay. There is nothing to set
up on the LiqPay side.

Version 1.0.1 updates in place: the payment method, its settings, keys and
unpaid orders carry over by themselves.

## Help

Questions go to the
[support forum](https://wordpress.org/support/plugin/vitaliihura-checkout-for-liqpay/).
Security issues go to support@vitaliihura.com with Security in the subject, see
[SECURITY.md](SECURITY.md).

## For developers

The compiled scripts and styles in `assets/dist` are built from `assets/src`:

```bash
npm ci && npm run build
```

Every `fluko_liqpay_` hook appeared in 2.0.0, signatures stay stable within a
minor version. The `pglp_` hooks of 1.0.1 keep working until the next major
version and point to the new name in a deprecation notice.

| Hook | Type | What it is for |
|---|---|---|
| `fluko_liqpay_loaded` | action | Runs after the plugin has built its modules, add-ons hook in here |
| `fluko_liqpay_payment_started` | action | The customer leaves for the LiqPay page: `$order` |
| `fluko_liqpay_return_pending` | action | The customer is back and the order still waits for payment: `$order` |
| `fluko_liqpay_before_apply_status` | action | A LiqPay event is about to change the order, under the order lock: `$order`, `$payload`, `$group` |
| `fluko_liqpay_payment_processed` | action | A LiqPay event has changed the order, same arguments |
| `fluko_liqpay_checkout_params` | filter | Signed parameters sent to LiqPay, for example `split_rules` or `info`: `$params`, `$order` |
| `fluko_liqpay_callback_url` | filter | Address LiqPay sends the result to: `$url` |
| `fluko_liqpay_gateway_supports` | filter | Features the gateway declares to WooCommerce: `$supports`, `$gateway` |
| `fluko_liqpay_currencies` | filter | Store currencies that get the method, `UAH`, `USD` and `EUR` by default |
| `fluko_liqpay_style_mode` | filter | The look: `theme`, `brand` or `none` for no plugin CSS |
| `fluko_liqpay_enqueue_styles` | filter | Whether the storefront CSS loads: `$enqueue`, `$style` |
| `fluko_liqpay_theme_adapters` | filter | Extra stylesheets per parent theme folder for the `theme` look |
| `fluko_liqpay_languages` | filter | Languages that get their own method name, description and payment purpose |
| `fluko_liqpay_template` | filter | Template file for a storefront part: `$file`, `$name` |
| `fluko_liqpay_log_directory` | filter | Folder of the plugin log when it writes the log itself |
| `fluko_liqpay_log_retention_days` | filter | Days the plugin keeps its own log files, 30 by default |

The keys `version`, `public_key`, `action`, `amount`, `currency` and
`order_id` cannot be changed through `fluko_liqpay_checkout_params`. For
example, a payment purpose with the store name instead of the one from the
settings:

```php
add_filter( 'fluko_liqpay_checkout_params', function ( $params, $order ) {
    $params['description'] = get_bloginfo( 'name' ) . ', order ' . $order->get_order_number();
    return $params;
}, 10, 2 );
```

Storefront templates can be copied to `yourtheme/vitaliihura-checkout-for-liqpay/`
and changed there. Each template has a version in its header.

## License

GPL-2.0-or-later, see [LICENSE](LICENSE).
