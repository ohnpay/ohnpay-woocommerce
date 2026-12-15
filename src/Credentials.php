<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * The keys of each mode, in an option of their own that WordPress does not load
 * on every page, and that no page ever prints back.
 */
final class Credentials
{
    public const API_KEY = 'api_key';
    public const SECRET_KEY = 'secret_key';
    public const WEBHOOK_SECRET = 'webhook_secret';

    private const OPTION = 'ohnpay_credentials';

    /** One saved value, or an empty string. */
    public static function get(string $mode, string $name): string
    {
        $saved = get_option(self::OPTION, []);

        return is_array($saved) ? (string) ($saved[$mode][$name] ?? '') : '';
    }

    /** Whether the mode can call the API. The webhook secret is not needed for that. */
    public static function canCall(string $mode): bool
    {
        return self::get($mode, self::API_KEY) !== '' && self::get($mode, self::SECRET_KEY) !== '';
    }

    public static function set(string $mode, string $name, string $value): void
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $saved[$mode][$name] = $value;

        update_option(self::OPTION, $saved, false);
    }

    public static function forget(string $mode): void
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        unset($saved[$mode]);

        update_option(self::OPTION, $saved, false);
    }
}
