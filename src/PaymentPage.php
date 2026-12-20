<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * WooCommerce's payment page of one order, where OhnPay's checkout opens as a
 * modal or inline. Every checkout leads here in those styles, so each works the
 * same from the Checkout block, the classic checkout and a link to pay later.
 */
final class PaymentPage
{
    private const SCRIPT = 'ohnpay-checkout';
    private const SDK = 'ohnpay-js';

    private const SDK_URL = 'https://js.ohnpay.com/v1/ohnpay.js';

    public static function register(): void
    {
        add_action('woocommerce_receipt_' . Plugin::GATEWAY_ID, [self::class, 'show']);
    }

    /** @param int|string $orderId WooCommerce has checked the order's key and that it still needs a payment. */
    public static function show($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof \WC_Order) {
            return;
        }

        try {
            $url = Checkout::start($order->get_id());
        } catch (PaymentException $error) {
            // Escaped where it was thrown, as both checkouts print it too.
            wc_print_notice($error->getMessage(), 'error');

            return;
        }

        $returnUrl = $order->get_checkout_order_received_url();
        if ($url === $returnUrl) {
            echo '<p>' . esc_html__('This order is paid.', 'ohnpay-for-woocommerce') . ' <a href="' . esc_url($returnUrl) . '">'
                . esc_html__('See your order', 'ohnpay-for-woocommerce') . '</a></p>';

            return;
        }

        self::enqueueScripts();
        self::printCheckout($url, $returnUrl);
    }

    /** The link to OhnPay's page is always there, for a browser that cannot open the checkout here. */
    private static function printCheckout(string $paymentUrl, string $returnUrl): void
    {
        echo '<div class="ohnpay-checkout" data-mode="' . esc_attr(Settings::checkoutStyle()) . '"'
            . ' data-payment-url="' . esc_url($paymentUrl) . '" data-return-url="' . esc_url($returnUrl) . '"'
            . ' data-locale="' . esc_attr(strpos(determine_locale(), 'th') === 0 ? 'th' : 'en') . '">'
            . '<div class="ohnpay-checkout-frame" hidden></div>'
            . '<p><button type="button" class="button alt ohnpay-checkout-open" hidden>'
            . esc_html__('Pay now', 'ohnpay-for-woocommerce') . '</button> '
            . '<a href="' . esc_url($paymentUrl) . '">' . esc_html__('Pay on the OhnPay page instead', 'ohnpay-for-woocommerce') . '</a></p>'
            . '</div>';
    }

    private static function enqueueScripts(): void
    {
        if (Settings::checkoutStyle() === Settings::REDIRECT) {
            return;
        }

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion, PluginCheck.CodeAnalysis.EnqueuedResourceOffloading.OffloadedContent -- The service's own script, whose address names its version.
        wp_enqueue_script(self::SDK, self::SDK_URL, [], null, true);
        wp_enqueue_script(self::SCRIPT, Plugin::url('assets/checkout.js'), [self::SDK], Plugin::VERSION, true);
    }
}
