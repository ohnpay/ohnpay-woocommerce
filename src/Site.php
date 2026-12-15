<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use WpOrg\Requests\Exception as IdnException;
use WpOrg\Requests\IdnaEncoder;

/**
 * Where this site is, by its Site Address: the customer's return and the webhook
 * are on it, even when wp-admin is on another one.
 */
final class Site
{
    /** This site's origin as a browser writes it, such as `https://shop.example`. */
    public static function origin(): string
    {
        return self::originOf(home_url());
    }

    /** The origin of a URL: lower case, punycode, no default port. Empty for what is not a full URL. */
    public static function originOf(string $url): string
    {
        $parts = wp_parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $scheme = strtolower($parts['scheme']);
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;

        return $scheme . '://' . self::asciiHost($parts['host']) . ($port === $defaultPort ? '' : ":{$port}");
    }

    /** The URL with its origin written as `originOf` does, as OhnPay takes ASCII only. */
    public static function asciiUrl(string $url): string
    {
        return (string) preg_replace('~^[^/]+//[^/?#]+~', self::originOf($url), $url, 1);
    }

    /**
     * What tells this site from a copy of it, such as `shop.example` or
     * `shop.example/staging`. Read from the saved address and without a scheme:
     * language plugins change `home_url()` from page to page, and WordPress's cron
     * sees `http` on some `https` sites. A paid order must not wait for either.
     */
    public static function address(): string
    {
        $home = (string) get_option('home');
        $host = (string) preg_replace('~^https?://~', '', self::originOf($home));

        return $host . rtrim((string) wp_parse_url($home, PHP_URL_PATH), '/');
    }

    /** Why OhnPay would refuse to connect this site, or null when it can be connected. */
    public static function connectProblem(string $mode): ?string
    {
        $origin = self::origin();
        $host = (string) wp_parse_url($origin, PHP_URL_HOST);

        if ($host === '' || $host[0] === '[' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return __('OhnPay connects sites with a domain name. This one is opened by its IP address.', 'ohnpay-for-woocommerce');
        }
        if (strpos($origin, 'https://') === 0 || ($mode === Settings::TEST && $host === 'localhost')) {
            return null;
        }

        return __('OhnPay connects sites that open with https://. Set up a certificate, then change the Site Address in Settings > General.', 'ohnpay-for-woocommerce');
    }

    private static function asciiHost(string $host): string
    {
        $host = strtolower($host);

        try {
            return IdnaEncoder::encode($host);
        } catch (IdnException $error) { // @phpstan-ignore catch.neverThrown (WordPress's stubs do not say that it throws)
            return $host;
        }
    }
}
