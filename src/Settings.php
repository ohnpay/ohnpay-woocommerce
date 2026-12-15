<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** The gateway's saved settings, read without building the gateway. */
final class Settings
{
    public const LIVE = 'live';
    public const TEST = 'test';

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
