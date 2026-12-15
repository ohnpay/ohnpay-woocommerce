<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\OhnPayException;

/**
 * Checks an unfinished payment from time to time with WooCommerce's Action
 * Scheduler, for a webhook that never arrives. Each order has its own action,
 * which schedules the next one while a payment is open.
 */
final class SyncScheduler
{
    private const HOOK = 'ohnpay_sync_order';
    private const GROUP = 'ohnpay';

    /** The Transfer deadline plus OhnPay's 10-minute Grace period, and a little for its worker. */
    private const ENDS_AFTER_DEADLINE = 15 * MINUTE_IN_SECONDS;

    /** A slip may wait in REVIEW for the shop for days; after this the order is the shop's to settle. */
    private const GIVE_UP_AFTER = 30 * DAY_IN_SECONDS;

    public static function register(): void
    {
        add_action(self::HOOK, [self::class, 'check']);
    }

    /** Start checking an order, unless a check is already planned. */
    public static function watch(int $orderId): void
    {
        if (!as_has_scheduled_action(self::HOOK, [$orderId], self::GROUP)) {
            as_schedule_single_action(time() + 5 * MINUTE_IN_SECONDS, self::HOOK, [$orderId], self::GROUP);
        }
    }

    /** @param int|string $orderId */
    public static function check($orderId): void
    {
        $orderId = (int) $orderId;
        if (!wc_get_order($orderId) instanceof \WC_Order) {
            return;
        }

        try {
            OrderSync::run($orderId, false);
        } catch (OhnPayException | \RuntimeException $error) {
            Log::failure("Could not check order {$orderId}", $error);
        }

        $delay = self::nextDelay($orderId);
        if ($delay !== null) {
            as_schedule_single_action(time() + $delay, self::HOOK, [$orderId], self::GROUP);
        }
    }

    /** Seconds until the next check, or null when no payment is open any more. */
    private static function nextDelay(int $orderId): ?int
    {
        $order = wc_get_order($orderId);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        $delay = null;

        foreach (Attempts::of($order)->all() as $attempt) {
            $sinceDeadline = time() - $attempt->expiresAt;
            if (!$attempt->isOpen() || $sinceDeadline > self::GIVE_UP_AFTER) {
                continue;
            }

            $next = $sinceDeadline < self::ENDS_AFTER_DEADLINE ? 5 * MINUTE_IN_SECONDS : HOUR_IN_SECONDS;
            $delay = $delay === null ? $next : min($delay, $next);
        }

        return $delay;
    }
}
