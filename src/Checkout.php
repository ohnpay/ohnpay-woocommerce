<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\ApiException;
use OhnPay\Exception\ConflictException;
use OhnPay\Exception\OhnPayException;

/** Starts a payment: finds the OhnPay Order the customer can still pay, or makes a new one. */
final class Checkout
{
    /** A payment page with less time left than this is not worth sending a customer to. */
    private const MIN_SECONDS_LEFT = 120;

    private const MAX_DESCRIPTION_LENGTH = 255;

    /**
     * The URL to send the customer to: OhnPay's payment page, or the order's own
     * page when it turns out to be paid already.
     *
     * @throws PaymentException with a message for the customer.
     */
    public static function start(int $orderId): string
    {
        try {
            $url = OrderLock::run($orderId, 10, static function (\WC_Order $order): string {
                return self::startLocked($order);
            });
        } catch (OrderBusyException $error) {
            throw new PaymentException(
                __('We are still updating this order. Please try again in a moment.', 'ohnpay-for-woocommerce')
            );
        } catch (OhnPayException $error) {
            Log::failure("Could not start a payment for order {$orderId}", $error);

            throw new PaymentException(self::messageFor($error));
        }

        SyncScheduler::watch($orderId);

        return $url;
    }

    private static function startLocked(\WC_Order $order): string
    {
        $mode = Settings::mode();
        $amount = self::amountOf($order);
        $attempts = Attempts::of($order);

        $latest = $attempts->latest();
        if ($latest !== null && $latest->transactionId !== null) {
            $url = self::reuse($order, $attempts, $latest, $mode, $amount);
            if ($url !== null) {
                return $url;
            }
        }

        if ($order->is_paid()) {
            return $order->get_checkout_order_received_url();
        }

        // Paid at OhnPay but held here, such as for an amount that does not match: never charge again.
        foreach ($attempts->all() as $attempt) {
            if ($attempt->status === 'PAID') {
                throw new PaymentException(
                    __('We received your payment and the shop is checking it. Please do not pay again.', 'ohnpay-for-woocommerce')
                );
            }
        }

        // A failed order that is paid again waits for payment like a new one.
        if (!$order->has_status('pending')) {
            $order->update_status('pending');
        }

        return self::create($order, $attempts, $mode, $amount);
    }

    /** The URL of an earlier attempt that still serves, or null when a new one is needed. */
    private static function reuse(
        \WC_Order $order,
        Attempts $attempts,
        Attempt $attempt,
        string $mode,
        string $amount
    ): ?string {
        // The store switched modes or removed that mode's keys; the old attempt is still watched.
        if ($attempt->mode !== $mode || !$attempt->isOpen()) {
            return null;
        }

        $client = Api::client($mode);
        $remote = $client->orders->retrieve((string) $attempt->transactionId);

        // Ended: a new attempt follows at once, so the order does not pass through "failed".
        if (in_array($remote['status'], ['EXPIRED', 'CANCELLED'], true)) {
            $attempt->status = $remote['status'];
            $attempts->save();

            return null;
        }

        OrderSync::apply($order, $attempts, $attempt, $remote);
        $attempts->save();

        switch ($attempt->status) {
            case 'PAID':
                return $order->get_checkout_order_received_url();
            case 'REVIEW':
                throw new PaymentException(
                    __('We received your transfer and the shop is checking it. Please do not pay again.', 'ohnpay-for-woocommerce')
                );
            case 'VERIFYING':
                return (string) $attempt->paymentUrl;
        }

        $hasTime = $attempt->expiresAt - time() >= self::MIN_SECONDS_LEFT;
        if ($attempt->amount === $amount && $hasTime && $attempt->paymentUrl !== null) {
            return $attempt->paymentUrl;
        }

        // The old page must stop taking money before another one opens. If the customer
        // just attached a slip, OhnPay refuses to cancel and they are asked to wait.
        $client->orders->cancel((string) $attempt->transactionId);
        $attempt->status = 'CANCELLED';
        $attempts->save();

        return null;
    }

    private static function create(\WC_Order $order, Attempts $attempts, string $mode, string $amount): string
    {
        $client = Api::client($mode);
        $params = self::params($order, $amount, $client->payOptions->list());

        $attempt = $attempts->latest();
        // An attempt whose answer never came is sent again under the same `orderId`.
        if ($attempt === null || $attempt->status !== Attempt::UNSENT || $attempt->mode !== $mode) {
            $attempt = $attempts->add($mode, $amount);
        }

        $attempt->amount = $amount;
        $attempts->save();

        try {
            $created = $client->orders->create(['orderId' => $attempt->orderId] + $params);
        } catch (ConflictException $error) {
            if ($error->getErrorCode() !== 'ORDER_ID_CONFLICT') {
                throw $error;
            }

            // OhnPay did get the lost request, and the order changed since. Close that one and make another.
            $lost = $client->orders->retrieveByOrderId($attempt->orderId);
            $client->orders->cancel((string) $lost['transactionId']);
            $attempt->transactionId = (string) $lost['transactionId'];
            $attempt->status = 'CANCELLED';

            $attempt = $attempts->add($mode, $amount);
            $attempts->save();
            $created = $client->orders->create(['orderId' => $attempt->orderId] + $params);
        }

        $attempt->accept($created);
        $attempts->save();

        $order->add_order_note(sprintf(
            /* translators: 1: OhnPay Transaction ID, 2: Live or Sandbox */
            __('OhnPay payment page opened: %1$s (%2$s).', 'ohnpay-for-woocommerce'),
            $attempt->transactionId,
            $mode === Settings::LIVE ? 'Live' : 'Sandbox'
        ));

        return (string) $attempt->paymentUrl;
    }

    /**
     * @param array<string, mixed> $payOptions
     *
     * @return array<string, mixed>
     */
    private static function params(\WC_Order $order, string $amount, array $payOptions): array
    {
        $params = [
            'amount' => $amount,
            'description' => self::description($order),
            'customer' => self::customer($order),
            'metadata' => ['wooCommerceOrderId' => $order->get_id()],
            'expiresIn' => Settings::paymentSeconds(),
            // Left out, OhnPay would offer a bank transfer only.
            'paymentMethods' => array_column($payOptions['payOptions'] ?? [], 'option'),
        ];

        // OhnPay takes https only, and its webhook needs a public domain name. A local
        // shop does without both: the scheduled check reads the status instead.
        $returnUrl = $order->get_checkout_order_received_url();
        if (wp_parse_url($returnUrl, PHP_URL_SCHEME) === 'https') {
            $params['redirectUrl'] = $returnUrl;
        }

        $webhookUrl = WebhookController::url(Settings::mode());
        if (self::canReceiveWebhooks($webhookUrl)) {
            $params['webhookUrl'] = $webhookUrl;
        }

        /**
         * What is sent to OhnPay for a new payment, except `orderId`.
         *
         * @param array<string, mixed> $params
         * @param \WC_Order $order
         */
        return apply_filters('ohnpay_order_params', $params, $order);
    }

    private static function description(\WC_Order $order): string
    {
        $description = sprintf(
            /* translators: 1: order number, 2: shop name */
            __('Order #%1$s, %2$s', 'ohnpay-for-woocommerce'),
            $order->get_order_number(),
            wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES)
        );

        return mb_substr($description, 0, self::MAX_DESCRIPTION_LENGTH);
    }

    /**
     * Only details in the form OhnPay takes: a foreign phone number must not stop a payment.
     *
     * @return array<string, string>
     */
    private static function customer(\WC_Order $order): array
    {
        $phone = (string) preg_replace('/[\s().-]+/', '', $order->get_billing_phone());
        $phone = (string) preg_replace('/^\+66/', '0', $phone);

        return array_filter([
            'name' => trim($order->get_formatted_billing_full_name()),
            'email' => is_email($order->get_billing_email()) ? $order->get_billing_email() : '',
            'phone' => preg_match('/^0\d{8,9}$/D', $phone) === 1 ? $phone : '',
        ]);
    }

    /** OhnPay refuses an Order whose webhook goes to an address, a local name or another port. */
    private static function canReceiveWebhooks(string $url): bool
    {
        $parts = wp_parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';

        return ($parts['scheme'] ?? '') === 'https'
            && !isset($parts['port'])
            && strpos($host, '.') !== false
            && strpos($host, '[') === false
            && preg_match('/\.localhost$/i', $host) !== 1
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    /** The order's total as OhnPay writes amounts: `1500.00`. */
    public static function amountOf(\WC_Order $order): string
    {
        return number_format((float) $order->get_total('edit'), 2, '.', '');
    }

    private static function messageFor(OhnPayException $error): string
    {
        $code = $error instanceof ApiException ? $error->getErrorCode() : '';

        switch ($code) {
            case 'INVALID_STATE':
                return __('Your last payment is still being checked. Please wait a moment and try again.', 'ohnpay-for-woocommerce');
            case 'MERCHANT_CLOSED':
            case 'INSUFFICIENT_CREDIT':
            case 'INVALID_SIGNATURE':
                return __('This shop cannot take this payment method right now. Please choose another one or contact the shop.', 'ohnpay-for-woocommerce');
            default:
                return __('We could not open the payment page. You have not been charged. Please try again.', 'ohnpay-for-woocommerce');
        }
    }
}
