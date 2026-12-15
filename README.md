# OhnPay for WooCommerce

Take bank transfers and other Thai payments in WooCommerce. The money goes straight to the store's own account; [OhnPay](https://ohnpay.com) verifies the payment and the plugin updates the order.

Needs WordPress 6.4, WooCommerce 8.2 and PHP 7.4 or later, and a shop in Thai baht. Works with the Checkout block, the classic checkout and both order storages (HPOS and posts).

**Not ready to install on a shop yet.** There is no zip to install: the connect button, the status panel and the packaging are the next step.

## How an order follows its payment

| OhnPay | WooCommerce order |
|---|---|
| `PENDING`, `VERIFYING` | Pending payment |
| `REVIEW` (another amount was transferred) | On hold, until the shop decides in the OhnPay dashboard |
| `PAID` | Processing or Completed |
| `EXPIRED` | Failed; the customer can pay again |
| `CANCELLED` | Cancelled |

- The status is always read from OhnPay's API with the shop's key. A webhook or the customer's return only says that it is time to read it.
- If no webhook arrives, a scheduled check reads it every 5 minutes.
- Money for an order that was cancelled, or whose total changed, puts it on hold with a note. It is never shipped by itself.
- A second payment of one order leaves a note to refund it.

On `http` or `localhost` OhnPay cannot call the shop or send the customer back, so only the scheduled check updates orders.

## Code

```text
ohnpay-for-woocommerce.php   # plugin header, starts src/Plugin.php
src/
├── Gateway.php              # the payment method and its settings
├── Checkout.php             # starts a payment, or finds the one still open
├── Attempts.php             # the OhnPay Orders made for one WooCommerce order
├── OrderSync.php            # every status change of an order
├── OrderLock.php            # one request at a time per order
├── WebhookController.php    # /wp-json/ohnpay/v1/webhook/{live|test}
├── SyncScheduler.php        # the scheduled check
├── OrderHooks.php           # cancelling, stock, the customer's return
└── BlocksSupport.php        # the Checkout block, with assets/blocks.js
```

Keys are kept in the option `ohnpay_credentials`, apart from the settings, and are never printed back.

`ohnpay_order_params` filters what is sent for a new payment. `OHNPAY_BASE_URL` points the plugin at another API server, for development.

## Development

Needs only Docker.

```bash
composer install
dev/setup.sh   # http://localhost:8099, admin / admin
dev/test.sh    # the tests, on that site's WooCommerce and database
dev/stop.sh    # remove the site
```

Strings are English in the code, with Thai in `languages/`. After changing one, update `ohnpay-for-woocommerce-th.po` and rebuild its `.mo` with `msgfmt`.
