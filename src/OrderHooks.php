<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\OhnPayException;

/** What the plugin does when WooCommerce, the shop or the customer touches an order paid with OhnPay. */
final class OrderHooks
{
    /** How long after the deadline an open payment may keep stock reserved, if OhnPay cannot be read. */
    private const KEEP_AFTER_DEADLINE = DAY_IN_SECONDS;

    public static function register(): void
    {
        add_filter('woocommerce_cancel_unpaid_order', [self::class, 'keepWhilePayable'], 10, 2);
        add_action('woocommerce_order_status_cancelled', [self::class, 'closePayment'], 10, 2);
        add_action('template_redirect', [self::class, 'syncOnReturn']);
        add_filter('woocommerce_thankyou_order_received_text', [self::class, 'explainWaiting'], 10, 2);
    }

    /**
     * WooCommerce cancels orders that stay unpaid for the "hold stock" time. The
     * customer may have transferred at the last second, so wait until OhnPay says
     * the payment ended.
     *
     * @param bool $cancel
     * @param \WC_Order $order
     */
    public static function keepWhilePayable($cancel, $order): bool
    {
        if (!self::isOurs($order)) {
            return (bool) $cancel;
        }

        foreach (Attempts::of($order)->all() as $attempt) {
            if ($attempt->isOpen() && time() < $attempt->expiresAt + self::KEEP_AFTER_DEADLINE) {
                return false;
            }
        }

        return (bool) $cancel;
    }

    /**
     * A cancelled order must stop taking money: close its payment page too. If
     * OhnPay refuses because the customer just paid, the payment is still watched
     * and puts the order on hold.
     *
     * @param int $orderId
     * @param \WC_Order $order
     */
    public static function closePayment($orderId, $order): void
    {
        if (OrderSync::isApplying() || !self::isOurs($order)) {
            return;
        }

        $attempts = Attempts::of($order);
        foreach ($attempts->all() as $attempt) {
            if ($attempt->status !== 'PENDING' || !Credentials::canCall($attempt->mode)) {
                continue;
            }

            try {
                Api::quickClient($attempt->mode)->orders->cancel((string) $attempt->transactionId);
                $attempt->status = 'CANCELLED';
                $attempts->save();
            } catch (OhnPayException $error) {
                Log::failure("Could not cancel the payment of order {$orderId}", $error);
                $order->add_order_note(sprintf(
                    /* translators: %s: OhnPay Transaction ID */
                    __('The OhnPay payment %s could not be cancelled, so the customer may still pay it.', 'ohnpay-for-woocommerce'),
                    $attempt->transactionId
                ));
            }
        }
    }

    /** The customer is back from the payment page: read the status before the order page is drawn. */
    public static function syncOnReturn(): void
    {
        if (!is_order_received_page()) {
            return;
        }

        $orderId = absint(get_query_var('order-received'));
        $order = wc_get_order($orderId);
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The order's key is the proof, as on WooCommerce's own page.
        $key = isset($_GET['key']) ? sanitize_text_field(wp_unslash($_GET['key'])) : '';
        $isCustomer = $order instanceof \WC_Order && hash_equals($order->get_order_key(), $key);
        if (!$isCustomer || !self::isOurs($order) || !Attempts::of($order)->hasOpen()) {
            return;
        }

        try {
            OrderSync::run($orderId, true);
        } catch (OhnPayException | \RuntimeException $error) {
            // The page shows the order as it is; the webhook or the scheduled check follows.
            Log::failure("Could not read order {$orderId} on return", $error);
        }
    }

    /**
     * WooCommerce thanks the customer for the order even when it is not paid yet.
     *
     * @param string $text
     * @param \WC_Order|false $order
     */
    public static function explainWaiting($text, $order): string
    {
        if (!$order instanceof \WC_Order || !self::isOurs($order)) {
            return (string) $text;
        }

        if ($order->has_status('on-hold')) {
            return esc_html__('We received your transfer and the shop is checking it. Please do not pay again.', 'ohnpay-for-woocommerce');
        }
        if ($order->has_status('pending')) {
            return esc_html__('We have not received your payment yet. If you just paid, refresh this page in a moment.', 'ohnpay-for-woocommerce')
                . ' <a href="' . esc_url($order->get_checkout_payment_url()) . '">'
                . esc_html__('Pay for this order', 'ohnpay-for-woocommerce') . '</a>';
        }

        return (string) $text;
    }

    /** @param mixed $order */
    private static function isOurs($order): bool
    {
        return $order instanceof \WC_Order && Attempts::of($order)->latest() !== null;
    }
}
