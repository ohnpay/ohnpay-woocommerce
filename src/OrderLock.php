<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * One request at a time works on an order's payment: the webhook, the customer
 * coming back and the scheduled check often arrive in the same second.
 */
final class OrderLock
{
    /**
     * Run `$work` with the order as it is now, read after the lock was taken.
     *
     * @template T
     *
     * @param callable(\WC_Order): T $work
     *
     * @return T
     *
     * @throws OrderBusyException when another request holds the order for longer than `$waitSeconds`.
     * @throws \OhnPay\Exception\OhnPayException when `$work` calls OhnPay and it fails.
     */
    public static function run(int $orderId, int $waitSeconds, callable $work)
    {
        global $wpdb;

        $name = 'ohnpay_' . md5(DB_NAME . $wpdb->prefix . $orderId);
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function for the database's own locks.
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, $waitSeconds));
        if ((string) $locked !== '1') {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Goes to the log, never to a page.
            throw new OrderBusyException("Order {$orderId} is being updated");
        }

        try {
            return $work(self::readFresh($orderId));
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As above.
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    /** The order from the database, not from what this request read before it waited. */
    private static function readFresh(int $orderId): \WC_Order
    {
        clean_post_cache($orderId);
        \WC_Cache_Helper::invalidate_cache_group('object_' . $orderId);

        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Goes to the log, never to a page.
            throw new \RuntimeException("Order {$orderId} does not exist");
        }
        $order->read_meta_data(true);

        return $order;
    }
}
