<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Client;
use OhnPay\Exception\ApiException;

/**
 * Brings a WooCommerce order in line with what OhnPay says. The status always
 * comes from reading the OhnPay Order with the store's key, never from a webhook
 * body or a URL. Running it twice changes nothing the second time.
 */
final class OrderSync
{
    private static bool $isApplying = false;

    /** Whether a status change of an order comes from OhnPay, and so needs no answer to OhnPay. */
    public static function isApplying(): bool
    {
        return self::$isApplying;
    }

    /**
     * Read every open attempt of the order and apply what changed.
     *
     * @param bool $quick One short attempt per read, when a visitor or the webhook waits.
     *
     * @return Attempts The attempts after the sync.
     *
     * @throws \OhnPay\Exception\OhnPayException when OhnPay could not be read; try again later.
     * @throws OrderBusyException
     */
    public static function run(int $orderId, bool $quick): Attempts
    {
        return OrderLock::run($orderId, $quick ? 2 : 10, static function (\WC_Order $order) use ($quick): Attempts {
            $attempts = Attempts::of($order);

            foreach ($attempts->all() as $attempt) {
                // Without its keys an attempt of the other mode cannot be read; keep it for when they are back.
                if (!$attempt->isOpen() || !Credentials::canCall($attempt->mode)) {
                    continue;
                }

                $client = $quick ? Api::quickClient($attempt->mode) : Api::client($attempt->mode);
                $remote = self::read($order, $attempt, $client);
                if ($remote !== null) {
                    self::apply($order, $attempts, $attempt, $remote);
                }
                $attempts->save();
            }

            return $attempts;
        });
    }

    /**
     * The OhnPay Order of an attempt, or null when the key saved now cannot see it:
     * the site connected to another store since, or with the button instead of keys
     * typed by hand. The attempt is then closed here, with a note for the shop, or
     * the customer could never pay again. The caller saves the attempts.
     *
     * @return array<string, mixed>|null
     *
     * @throws \OhnPay\Exception\OhnPayException when OhnPay could not be read.
     */
    public static function read(\WC_Order $order, Attempt $attempt, Client $client): ?array
    {
        try {
            return $client->orders->retrieve((string) $attempt->transactionId);
        } catch (ApiException $error) {
            if ($error->getErrorCode() !== 'ORDER_NOT_FOUND') {
                throw $error;
            }
        }

        $attempt->status = Attempt::OUT_OF_REACH;
        $order->add_order_note(sprintf(
            /* translators: %s: OhnPay Transaction ID */
            __('The OhnPay payment %s was opened with earlier keys, so this site can no longer follow it. Check in the OhnPay dashboard whether it was paid.', 'ohnpay-for-woocommerce'),
            $attempt->transactionId
        ));

        return null;
    }

    /**
     * Apply one OhnPay Order to the WooCommerce order. The caller holds the
     * order's lock and saves the attempts.
     *
     * @param array<string, mixed> $remote
     */
    public static function apply(\WC_Order $order, Attempts $attempts, Attempt $attempt, array $remote): void
    {
        $status = (string) $remote['status'];
        $before = $attempt->status;
        if ($status === $before) {
            return;
        }

        if (!self::isSamePayment($attempt, $remote)) {
            self::hold($order, sprintf(
                /* translators: %s: OhnPay Transaction ID */
                __('OhnPay payment %s does not match this order. Check it in the OhnPay dashboard before you ship.', 'ohnpay-for-woocommerce'),
                $attempt->transactionId
            ));
            $attempt->status = $status;

            return;
        }

        switch ($status) {
            case 'PAID':
                self::paid($order, $attempt);
                break;

            case 'REVIEW':
                self::hold($order, sprintf(
                    /* translators: %s: OhnPay Transaction ID */
                    __('The customer transferred a different amount (%s). Approve or reject it in the OhnPay dashboard.', 'ohnpay-for-woocommerce'),
                    $attempt->transactionId
                ));
                break;

            case 'PENDING':
                // The shop rejected the slip, so the customer may attach another.
                if ($before === 'REVIEW' && $order->has_status('on-hold')) {
                    $order->update_status('pending', __('The slip was rejected in OhnPay.', 'ohnpay-for-woocommerce'));
                }
                break;

            case 'EXPIRED':
                self::end($order, $attempts, $attempt, 'failed', __('The OhnPay payment expired without a payment.', 'ohnpay-for-woocommerce'));
                break;

            case 'CANCELLED':
                self::end($order, $attempts, $attempt, 'cancelled', __('The OhnPay payment was cancelled.', 'ohnpay-for-woocommerce'));
                break;
        }

        // Last, so a change that throws is tried again by the next webhook or check.
        $attempt->status = $status;
    }

    /** Note money the store gave back through OhnPay. WooCommerce's own refund stays the shop's decision. */
    public static function noteRefund(\WC_Order $order, Attempt $attempt, string $refundedAmount): void
    {
        if ($refundedAmount === $attempt->refunded || $refundedAmount === '0.00') {
            return;
        }

        $attempt->refunded = $refundedAmount;
        $order->add_order_note(sprintf(
            /* translators: 1: amount in baht, 2: OhnPay Transaction ID */
            __('OhnPay reports %1$s baht refunded in total for %2$s. Record the refund here too if you have not.', 'ohnpay-for-woocommerce'),
            $refundedAmount,
            $attempt->transactionId
        ));
    }

    /**
     * Whether OhnPay's Order is the one this attempt asked for.
     *
     * @param array<string, mixed> $remote
     */
    private static function isSamePayment(Attempt $attempt, array $remote): bool
    {
        return $remote['orderId'] === $attempt->orderId
            && $remote['transactionId'] === $attempt->transactionId
            && $remote['totalAmount'] === $attempt->amount
            && $remote['currency'] === 'THB';
    }

    private static function paid(\WC_Order $order, Attempt $attempt): void
    {
        $transactionId = (string) $attempt->transactionId;

        if ($order->get_transaction_id() === $transactionId && $order->get_date_paid() !== null) {
            return;
        }

        if ($order->get_date_paid() !== null || $order->has_status('refunded')) {
            $order->add_order_note(sprintf(
                /* translators: 1: amount in baht, 2: OhnPay Transaction ID */
                __('The customer paid this order again: %1$s baht, OhnPay %2$s. Refund the second payment.', 'ohnpay-for-woocommerce'),
                $attempt->amount,
                $transactionId
            ));

            return;
        }

        // The money arrived, but the shop must decide: the goods may be gone, or the total is another one now.
        $amountNow = Checkout::amountOf($order);
        if ($order->has_status('cancelled') || $amountNow !== $attempt->amount) {
            $order->set_transaction_id($transactionId);
            self::hold($order, sprintf(
                /* translators: 1: amount in baht, 2: OhnPay Transaction ID */
                __('OhnPay received %1$s baht (%2$s) after this order was cancelled or its total changed. Ship it or refund the customer.', 'ohnpay-for-woocommerce'),
                $attempt->amount,
                $transactionId
            ), true);

            return;
        }

        if (!$order->payment_complete($transactionId)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Goes to the log, never to a page.
            throw new \RuntimeException("WooCommerce could not complete order {$order->get_id()}");
        }
    }

    /**
     * Put the order on hold with a note. An order that is paid, shipped or
     * cancelled keeps its status and only gets the note, unless `$reopen`.
     */
    private static function hold(\WC_Order $order, string $note, bool $reopen = false): void
    {
        if ($reopen || $order->has_status(['pending', 'failed'])) {
            $order->update_status('on-hold', $note);

            return;
        }

        $order->add_order_note($note);
    }

    /** The payment ended without money. Only the newest attempt speaks for the order. */
    private static function end(\WC_Order $order, Attempts $attempts, Attempt $attempt, string $status, string $note): void
    {
        if (!$attempts->isLatest($attempt) || !$order->has_status(['pending', 'on-hold'])) {
            return;
        }

        self::$isApplying = true;
        try {
            $order->update_status($status, $note);
        } finally {
            self::$isApplying = false;
        }
    }
}
