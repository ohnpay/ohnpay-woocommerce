<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * The keys of each mode, in an option of their own that WordPress does not load
 * on every page, and that no page ever prints back.
 *
 * They are kept with the address of the site that got them. On a copy of the shop
 * at another address `get` answers as if there were none, so a staging site can
 * neither take a payment nor cancel one of the real shop.
 */
final class Credentials
{
    public const API_KEY = 'api_key';
    public const SECRET_KEY = 'secret_key';
    public const WEBHOOK_SECRET = 'webhook_secret';

    /** OhnPay's ID of the connection; only keys from the connect button have one. */
    public const SITE_CONNECTION_ID = 'site_connection_id';

    /** `Site::address()` of the site the keys are for. */
    private const ADDRESS = 'address';

    /** The exact origin OhnPay connected. */
    private const ORIGIN = 'origin';

    private const OPTION = 'ohnpay_credentials';

    /** One saved value this site may use, or an empty string. */
    public static function get(string $mode, string $name): string
    {
        return self::isFromAnotherSite($mode) ? '' : self::read($mode, $name);
    }

    /** Whether the mode can call the API. The webhook secret is not needed for that. */
    public static function canCall(string $mode): bool
    {
        return self::get($mode, self::API_KEY) !== '' && self::get($mode, self::SECRET_KEY) !== '';
    }

    /** Whether anything is saved, complete or not, of this site or another. */
    public static function has(string $mode): bool
    {
        return self::all($mode) !== [];
    }

    /** Whether the keys came from the connect button and not by hand, on this site. */
    public static function isConnected(string $mode): bool
    {
        return self::get($mode, self::SITE_CONNECTION_ID) !== '';
    }

    /** Whether keys are saved that another site got: this one is a copy, or has moved. */
    public static function isFromAnotherSite(string $mode): bool
    {
        return self::has($mode) && self::address($mode) !== Site::address();
    }

    /** The address of the site the keys are for, or an empty string. */
    public static function address(string $mode): string
    {
        return self::read($mode, self::ADDRESS);
    }

    /**
     * Whether OhnPay takes this URL in a new payment. The key of a connected site
     * may only name URLs on the exact origin it was connected for.
     */
    public static function allowsUrl(string $mode, string $url): bool
    {
        return !self::isConnected($mode) || Site::originOf($url) === self::read($mode, self::ORIGIN);
    }

    /**
     * Keep what `SiteConnect::finish` answered, in place of whatever was there.
     *
     * @param array{apiKey: string, secretKey: string, webhookSecret: string, siteConnectionId: string} $credentials
     * @param string $origin The origin the Owner allowed.
     *
     * @return bool False when WordPress could not write it.
     */
    public static function connect(string $mode, array $credentials, string $origin): bool
    {
        self::save($mode, [
            self::API_KEY => $credentials['apiKey'],
            self::SECRET_KEY => $credentials['secretKey'],
            self::WEBHOOK_SECRET => $credentials['webhookSecret'],
            self::SITE_CONNECTION_ID => $credentials['siteConnectionId'],
            self::ORIGIN => $origin,
            self::ADDRESS => Site::address(),
        ]);

        return self::get($mode, self::API_KEY) === $credentials['apiKey'];
    }

    /**
     * Keep keys the shop typed. They add to the ones typed before, but never to
     * those of a connection or of another site.
     *
     * @param array<string, string> $values By `API_KEY`, `SECRET_KEY` and `WEBHOOK_SECRET`.
     */
    public static function paste(string $mode, array $values): void
    {
        $keeps = !self::isConnected($mode) && !self::isFromAnotherSite($mode);

        self::save($mode, [self::ADDRESS => Site::address()] + $values + ($keeps ? self::all($mode) : []));
    }

    public static function forget(string $mode): void
    {
        self::save($mode, []);
    }

    /** @param array<string, string> $values */
    private static function save(string $mode, array $values): void
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $saved[$mode] = $values;
        $saved = array_filter($saved);

        if ($saved === []) {
            delete_option(self::OPTION);
        } else {
            update_option(self::OPTION, $saved, false);
        }

        // What was learned with the earlier keys says nothing about these.
        Api::forgetCheck($mode);
        WebhookHistory::forget($mode);
    }

    private static function read(string $mode, string $name): string
    {
        return (string) (self::all($mode)[$name] ?? '');
    }

    /** @return array<string, string> */
    private static function all(string $mode): array
    {
        $saved = get_option(self::OPTION, []);

        return is_array($saved) && is_array($saved[$mode] ?? null) ? $saved[$mode] : [];
    }
}
