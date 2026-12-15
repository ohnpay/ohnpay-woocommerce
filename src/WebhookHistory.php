<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * When webhooks of a mode last arrived, for the status panel only. Anyone can
 * call the webhook URL, so a refused request leaves nothing but its time and a
 * count, in an option apart from the one that says webhooks work.
 */
final class WebhookHistory
{
    private const RECEIVED = 'ohnpay_webhook_received_';
    private const REFUSED = 'ohnpay_webhook_refused_';

    /** A webhook whose signature checked out. */
    public static function received(string $mode): void
    {
        update_option(self::RECEIVED . $mode, time(), false);
        delete_option(self::REFUSED . $mode);
    }

    /** A request that did not prove it came from OhnPay. */
    public static function refused(string $mode): void
    {
        update_option(self::REFUSED . $mode, [
            'at' => time(),
            'count' => self::refusals($mode)['count'] + 1,
        ], false);
    }

    /** Unix time of the last webhook that checked out, or null. */
    public static function lastReceived(string $mode): ?int
    {
        $time = (int) get_option(self::RECEIVED . $mode, 0);

        return $time > 0 ? $time : null;
    }

    /**
     * The requests refused since the last webhook that checked out.
     *
     * @return array{at: int, count: int}
     */
    public static function refusals(string $mode): array
    {
        $saved = get_option(self::REFUSED . $mode, []);

        return [
            'at' => is_array($saved) ? (int) ($saved['at'] ?? 0) : 0,
            'count' => is_array($saved) ? (int) ($saved['count'] ?? 0) : 0,
        ];
    }

    public static function forget(string $mode): void
    {
        delete_option(self::RECEIVED . $mode);
        delete_option(self::REFUSED . $mode);
    }
}
