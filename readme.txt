=== Fluko Payments with LiqPay for WooCommerce ===
Contributors: vitaliihura
Tags: liqpay, privat24, woocommerce, payment gateway, ukraine
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take card, Apple Pay, Google Pay and Privat24 payments in WooCommerce through LiqPay. Refunds right from the order screen.

== Description ==

This plugin adds LiqPay to your WooCommerce checkout. The customer pays on the secure LiqPay page by card, Apple Pay, Google Pay or Privat24 and comes back to your store. The order is marked as paid on its own.

The plugin is free, there is no paid version. It is an independent plugin, not made or supported by LiqPay or PrivatBank.

= What it does =

* Works with the block checkout, the classic checkout and the order pay page.
* Marks an order as paid only after LiqPay confirms the payment and the amount and currency match the order.
* If the confirmation from LiqPay is late or lost, the plugin asks LiqPay itself. You can also check any order with one click.
* Full and partial refunds from the order screen.
* The order shows the LiqPay payment ID, the masked card number, the bank and the LiqPay fee.
* Test mode with sandbox keys. While you test, the method can be shown to store managers only.
* The method can follow the look of your theme or use the Fluko style, with a preview before you save.
* On a multilingual store (Polylang, WPML or TranslatePress) the method name, description and payment purpose can be set for each language.
* Diagnostics and a log help you find the cause when something goes wrong. Card details and keys never get into the log.

= Requirements =

* WordPress 6.7 or newer, WooCommerce 10.0 or newer, PHP 8.1 or newer.
* A LiqPay merchant account with a public and a private key.
* The store sells in UAH, USD or EUR.

= Source code =

The plugin ships with its full source, including the uncompressed JavaScript and SCSS in `assets/src`. The same code is on GitHub: https://github.com/vitaliihura/vitaliihura-checkout-for-liqpay-pb. To build the assets run `npm ci && npm run build`.

= Fonts =

The plugin settings screens use the Inter and Unbounded fonts. They are bundled with the plugin, load only on its own screens and are licensed under the SIL Open Font License 1.1: https://openfontlicense.org.

== External services ==

The plugin works with LiqPay, a payment service of JSC CB PrivatBank (https://www.liqpay.ua/). Nothing is sent to LiqPay until you enter your keys and turn the payment method on.

When a customer pays with LiqPay, their browser sends LiqPay the order number, amount, currency, payment purpose, the address to return to and the address for payment notifications, at https://www.liqpay.ua/api/3/checkout. The billing name and address and the product names are added only if you turn this on in the settings. The customer enters card details on the LiqPay page, your store never receives them.

To check a payment status or make a refund, the plugin sends the order number, and for a refund the amount, to https://www.liqpay.ua/api/request. The key check on the settings screen sends one status request for an order number that does not exist.

LiqPay sends payment notifications back to your store. The plugin saves the LiqPay payment ID, status, masked card number, bank and fee in the order.

Terms of use: https://www.liqpay.ua/en/information/terms
Privacy policy: https://privatbank.ua/personal-information

== Installation ==

1. Install and activate the plugin. WooCommerce has to be active.
2. Open WooCommerce > Fluko LiqPay > Settings.
3. Enter the public and private key from your LiqPay account and turn on Take payments with LiqPay.
4. To try it first, switch Mode to Test and enter the sandbox keys.
5. Place a test order. There is nothing to set up on the LiqPay side.

== Frequently Asked Questions ==

= Do I need to set a callback URL in my LiqPay account? =

No. The plugin tells LiqPay where to send the result with every payment.

= The customer paid but the order is still pending. What now? =

Open the order and click Check status now in the LiqPay box. The plugin also checks by itself when the customer returns to the store and later on a schedule. If nothing changes, look at WooCommerce > Fluko LiqPay > Diagnostics and ask in the support forum.

= Payment checks run late. Why? =

WordPress runs scheduled tasks only when someone visits the site. On a quiet site ask your host to run them from the server every minute, for example with WP-CLI: `wp action-scheduler run`. The Diagnostics tab tells you when tasks are late.

= Which currencies are supported? =

UAH, USD and EUR. The method is hidden when the store sells in another currency.

= Can I refund part of an order? =

Yes. Enter the amount in the WooCommerce refund form and click the refund button with the payment method name, not Refund manually.

= I run a multilingual store. What do I fill in? =

Under Other languages each field has a version for every language of Polylang, WPML or TranslatePress. Leave a field empty to use the main language. The payment purpose follows the language the order was placed in.

= Why is there no LiqPay logo next to the method? =

The plugin does not ship LiqPay or card logos. It shows a card icon, your own image or no icon. If you have a LiqPay contract, you can upload the logo from the LiqPay brand book as your own image.

= I update from version 1.0.1. What changes? =

The plugin gets a new name and a new settings screen. The payment method, its settings, keys and unpaid orders carry over by themselves, and refunds of old orders work as before. Update WooCommerce to 10.0 or newer first.

= Several shops or a staging copy use one LiqPay account. Is that a problem? =

No. Each site sends its own order numbers to LiqPay, so a copy of the store cannot mark orders of the live site as paid. You can also set your own prefix for the order numbers in the settings.

= Can my theme change how the method looks at checkout? =

Yes. Copy a file from the plugin templates folder to yourtheme/vitaliihura-checkout-for-liqpay/ and edit the copy.

= Does my store see or keep card details? =

No. Card details are entered on the LiqPay page. The order keeps only the masked card number LiqPay returns.

= How do I report a security issue? =

Write to support@vitaliihura.com with Security in the subject, not to the public support forum.

== Screenshots ==

1. Settings: the method name and description with a preview of the checkout.
2. Keys and mode: live and sandbox keys, test mode for store managers only.
3. An order with the LiqPay box after a partial refund.
4. The LiqPay method at the block checkout.
5. Diagnostics: connection, recent errors and debug logging.

== Changelog ==

= 2.0.0 =
* New name: Fluko Payments with LiqPay for WooCommerce. Settings, keys and unpaid orders carry over by themselves.
* The plugin is rewritten and works with the current version of the LiqPay API.
* Private keys are now stored encrypted.
* New settings screen under WooCommerce > Fluko LiqPay: overview, settings with a checkout preview, diagnostics and a log.
* The method can follow the look of your theme or use the Fluko style.
* Problems are reported in Tools > Site Health.
* Checkout templates can be changed in your theme.
* Now needs PHP 8.1, WordPress 6.7 and WooCommerce 10.0.

= 1.0.1 =
* Fixed the plugin description on the plugin page.
* Updated the plugin tags.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 2.0.0 =
New name and a full rewrite. Settings, keys and unpaid orders carry over. Needs WooCommerce 10.0, WordPress 6.7 and PHP 8.1: update WooCommerce first, otherwise the payment method stops working.
