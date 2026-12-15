<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * The `orderId` sent to OhnPay: `WC-{site}-{order}-{attempt}`, such as
 * `WC-3f9a1c-1001-1`. It must be unique in the whole store, and two sites that
 * share one API key both have an order 1001, so the site is part of it.
 */
final class OrderId
{
    public static function make(int $wcOrderId, int $attemptNumber): string
    {
        return sprintf('WC-%s-%d-%d', self::site(), $wcOrderId, $attemptNumber);
    }

    /** The WooCommerce order ID inside, or null for an `orderId` this plugin did not make. */
    public static function wcOrderId(string $orderId): ?int
    {
        return preg_match('/^WC-[0-9a-f]{6}-([1-9]\d{0,18})-\d+$/D', $orderId, $match) === 1 ? (int) $match[1] : null;
    }

    private static function site(): string
    {
        return substr(md5(home_url()), 0, 6);
    }
}
