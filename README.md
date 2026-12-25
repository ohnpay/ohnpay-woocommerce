# OhnPay for WooCommerce

Take bank transfers and other Thai payments in WooCommerce. The money goes straight to the store's own account; [OhnPay](https://ohnpay.com) verifies the payment and the plugin updates the order.

Needs WordPress 6.4, WooCommerce 8.2 and PHP 7.4 or later, and a shop in Thai baht. Works with the Checkout block, the classic checkout and both order storages (HPOS and posts).

## Connect a shop

1. Download [ohnpay-for-woocommerce.zip](https://github.com/ohnpay/ohnpay-woocommerce/releases/latest/download/ohnpay-for-woocommerce.zip) and upload it in Plugins > Add New > Upload Plugin.
2. Open WooCommerce > Settings > Payments > OhnPay and press **Connect to OhnPay** under Sandbox or Live.
3. Sign in on the OhnPay dashboard, pick the store and allow the site. The browser comes back connected.
4. Tick "Show OhnPay at checkout" and save. New shops start in test mode, where only people who manage the shop see OhnPay at checkout; turn it off to use Live.

Live and Sandbox are connected apart, each with a key of its own that can only open, read and cancel this site's payments. Live needs `https`; Sandbox also takes `http://localhost`. Where the button cannot be used, "Set up by hand" takes an API key, secret key and webhook secret.

The top of the settings page shows, for each mode:

| Row | Needs fixing when |
|---|---|
| Connection | OhnPay refuses the key: it was revoked, or the site's clock is off |
| Taking payments | The store is closed, or has no way to take money |
| Webhook | Requests arrived without a valid signature since the last good one |

"Cannot check right now" means OhnPay did not answer, not that the site is disconnected. "Check again" skips the 5-minute cache.

### Disconnect

| What happens | The key on this site |
|---|---|
| **Disconnect**, and OhnPay confirms | Deleted, and revoked at OhnPay |
| OhnPay refuses the key (401) | Deleted; check in the dashboard that the site is gone |
| OhnPay does not answer, or fails | Kept, so it can be tried again |
| Keys typed by hand | Deleted here only; revoke the API key in the dashboard |
| The site is a copy of the shop | Deleted here only; the real shop stays connected |

Deleting the plugin disconnects both modes by the same rules. Deactivating it does not.

A copy or a moved shop does not use the saved keys, as they are kept with the site's address (domain, port and folder). OhnPay stays off there until the site is connected again.

## Payment page

The **Payment page** setting picks what the customer sees after "Place order":

| Setting | What happens |
|---|---|
| Redirect (default) | They go to the OhnPay page and come back |
| Modal | The OhnPay page opens over the order's payment page in the shop |
| Inline | It opens inside that page |

Modal and Inline load `https://js.ohnpay.com/v1/ohnpay.js` on WooCommerce's payment page of the order, so they work the same from both checkouts and when an order is paid later. They need a connected site, or with keys typed by hand this site in the store's Allowed origins. Where they cannot open, the customer goes to the OhnPay page. They also bring the customer back on `http://localhost`, which Redirect cannot.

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
├── StatusPanel.php          # the top of the settings page
├── ConnectionController.php # its buttons, and the way back from OhnPay
├── TestModeNotice.php       # the reminder in wp-admin while in test mode
├── Connection.php           # connect and disconnect
├── Credentials.php          # the saved keys, for this site only
├── Site.php                 # the site's origin and address
├── Notice.php               # what a button came to
├── WebhookHistory.php       # when webhooks arrived, for the panel
├── Uninstaller.php          # deleting the plugin
├── Checkout.php             # starts a payment, or finds the one still open
├── PaymentPage.php          # the modal and inline checkout, with assets/checkout.js
├── Attempts.php             # the OhnPay Orders made for one WooCommerce order
├── OrderSync.php            # every status change of an order
├── OrderLock.php            # one request at a time per order
├── WebhookController.php    # /wp-json/ohnpay/v1/webhook/{live|test}
├── SyncScheduler.php        # the scheduled check
├── OrderHooks.php           # cancelling, stock, the customer's return
└── BlocksSupport.php        # the Checkout block, with assets/blocks.js
```

Keys are kept in the option `ohnpay_credentials`, apart from the settings, and are never printed back or logged.

`ohnpay_order_params` filters what is sent for a new payment. For development, `OHNPAY_BASE_URL` and `OHNPAY_DASHBOARD_URL` in `wp-config.php` point the plugin at another API server (with `/v1`) and dashboard.

## Development

Needs only Docker.

```bash
composer install
dev/setup.sh   # http://localhost:8099, admin / admin
dev/test.sh    # the tests, on that site's WooCommerce and database
node --test tests/checkout.test.mjs   # assets/checkout.js
dev/stop.sh    # remove the site
```

### Build the zip

```bash
composer update ohnpay/ohnpay-php   # the zip gets the SDK that is in vendor/
dev/build.sh                        # dist/ohnpay-for-woocommerce.zip
```

The build moves the SDK to the namespace `OhnPay\WooCommerce\Sdk`, so another plugin may bring its own version, and leaves out `dev/`, `tests/` and every development package. The version is in `ohnpay-for-woocommerce.php`, `readme.txt` and `src/Plugin.php`; the build stops when they differ, and when a file has what looks like an OhnPay API key.

### Release

Before a release, install the zip on a clean site and run [Plugin Check](https://wordpress.org/plugins/plugin-check/): `wp plugin check ohnpay-for-woocommerce`.

Raise the version in the three files, add its changes to the changelog in `readme.txt`, and merge to `main`. Then push a tag of that version:

```bash
git switch main && git pull
git tag v0.1.0 && git push origin v0.1.0
```

GitHub runs the tests, builds the zip and publishes it as a release. It stops when the tag differs from the plugin's version or is not on `main`.

### Translations

Strings are English in the code, with Thai in `languages/`. After changing one, run `wp i18n make-pot` with `--exclude=vendor,dev,tests,dist`, update `ohnpay-for-woocommerce-th.po` with `msgmerge`, and rebuild its `.mo` with `msgfmt`.

## License

[GPL-2.0-or-later](LICENSE). The SDK in the zip is under the MIT license.
