=== OhnPay for WooCommerce ===
Contributors: ohnpay
Tags: payment, promptpay, bank transfer, thailand, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Take bank transfers and other Thai payments, verified by OhnPay. The money goes straight to your own account.

== Description ==

Your customer pays on OhnPay's page by bank transfer, PromptPay or the other ways you turned on in the OhnPay dashboard. OhnPay verifies the payment and the plugin updates the order. The money goes straight to your own account; OhnPay never holds it.

* Connect with one button. There are no keys to copy.
* The key your site gets can only open, read and cancel its own payments. It cannot refund or see your other orders.
* The settings page shows whether the connection, your store and the webhooks work.
* The payment page opens on OhnPay's site, or as a modal or inline in your shop.
* Works with the Checkout block, the classic checkout and both order storages.

Needs WooCommerce 8.2 or later, a shop in Thai baht and an OhnPay store.

== Installation ==

1. Upload the zip in Plugins > Add New > Upload Plugin, and activate it.
2. Open WooCommerce > Settings > Payments > OhnPay.
3. Press "Connect to OhnPay" under Sandbox. Sign in, pick your store and allow the site.
4. Tick "Show OhnPay at checkout", save, and try an order while signed in as the shop's manager. No real money moves in Sandbox, and customers do not see OhnPay yet.
5. Connect Live, turn off "Test mode" and save.

== Frequently Asked Questions ==

= Why do customers not see OhnPay at checkout? =

In test mode only people who manage the shop see it, because a Sandbox payment completes an order without any money. Connect Live and turn off "Test mode".

= What happens when I copy the shop to a staging site? =

The copy does not use the keys of the real shop, so it can neither take a payment nor cancel one. Connect the copy to Sandbox by itself if you want to test there.

= What happens when I deactivate or delete the plugin? =

Deactivating keeps the connection. Deleting the plugin disconnects the site from OhnPay. If OhnPay cannot be reached at that moment, the key stays in the database: install the plugin again and press "Disconnect", or disconnect the site in the OhnPay dashboard.

== External services ==

This plugin works with OhnPay (https://ohnpay.com), which verifies the payments.

* When you press "Connect to OhnPay", your browser opens OhnPay's dashboard (dashboard.ohnpay.com, which leads to merchant.ohnpay.com) with the address of your site.
* When a customer starts to pay, the plugin sends the amount, the order number, the shop's name and the customer's name, email and phone number to api.ohnpay.com, or to sandbox-api.ohnpay.com in test mode. The customer pays on OhnPay's page.
* If you set "Payment page" to Modal or Inline, the customer's browser loads js.ohnpay.com/v1/ohnpay.js on the order's payment page, which shows OhnPay's page inside your shop.
* While a payment is open, and to show or hide the payment method, the plugin reads its status and the store's payment methods from the same servers.

Terms: https://ohnpay.com/terms. Privacy policy: https://ohnpay.com/privacy.

== Changelog ==

= 0.1.0 =
* First version.
