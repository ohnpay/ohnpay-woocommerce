<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** The gateway's saved settings, read without building the gateway. */
final class Settings
{
    public const LIVE = 'live';
    public const TEST = 'test';

    /** How the customer sees OhnPay's checkout. */
    public const REDIRECT = 'redirect';
    public const MODAL = 'modal';
    public const INLINE = 'inline';

    private const DEFAULT_PAYMENT_MINUTES = 15;

    public static function isEnabled(): bool
    {
        return self::get('enabled') === 'yes';
    }

    /** The mode new payments use. An earlier payment keeps the mode it was made in. */
    public static function mode(): string
    {
        return self::get('testmode') === 'no' ? self::LIVE : self::TEST;
    }

    /**
     * Whether this visitor may pay in the mode in use. A Sandbox payment completes
     * an order without any money, so only those who run the shop may make one.
     */
    public static function isOpenToVisitor(): bool
    {
        return self::mode() === self::LIVE || current_user_can('manage_woocommerce');
    }

    /** What OhnPay calls the mode, the same in every language. */
    public static function label(string $mode): string
    {
        return $mode === self::LIVE ? 'Live' : 'Sandbox';
    }

    /** The gateway's page in WooCommerce > Settings > Payments. */
    public static function url(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=checkout&section=' . Plugin::GATEWAY_ID);
    }

    /** Redirect unless the shop chose otherwise: it needs nothing of the site or the browser. */
    public static function checkoutStyle(): string
    {
        $style = self::get('checkout_style');

        return in_array($style, [self::MODAL, self::INLINE], true) ? $style : self::REDIRECT;
    }

    /** How long a customer has to transfer, in seconds; the API takes 1 minute to 1 day. */
    public static function paymentSeconds(): int
    {
        $minutes = (int) self::get('payment_minutes');

        return min(1440, max(5, $minutes ?: self::DEFAULT_PAYMENT_MINUTES)) * 60;
    }

    private static function get(string $key): string
    {
        $settings = get_option('woocommerce_' . Plugin::GATEWAY_ID . '_settings', []);

        return is_array($settings) ? (string) ($settings[$key] ?? '') : '';
    }
}
