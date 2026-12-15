<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\OhnPayException;
use OhnPay\Exception\SignatureException;
use OhnPay\Webhook;

/**
 * Receives OhnPay's webhooks, one URL per mode. A webhook only says that
 * something changed: after its signature checks out, the status is read from
 * the API.
 */
final class WebhookController
{
    private const NAMESPACE = 'ohnpay/v1';

    public static function register(): void
    {
        add_action('rest_api_init', static function (): void {
            register_rest_route(self::NAMESPACE, '/webhook/(?P<mode>live|test)', [
                'methods' => 'POST',
                'callback' => [self::class, 'receive'],
                // OhnPay has no WordPress user; the signature is the permission.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /**
     * Where OhnPay sends a mode's webhooks, or null when it cannot call this site.
     * It refuses an Order whose webhook goes to an address, a local name, another
     * port or, with a connected site's key, another origin.
     */
    public static function url(string $mode): ?string
    {
        $url = Site::asciiUrl(rest_url(self::NAMESPACE . '/webhook/' . $mode));
        $parts = wp_parse_url($url);
        $host = is_array($parts) ? (string) ($parts['host'] ?? '') : '';

        $canBeCalled = ($parts['scheme'] ?? '') === 'https'
            && ($parts['port'] ?? 443) === 443
            && strpos($host, '.') !== false
            && strpos($host, '[') === false
            && preg_match('/\.localhost$/i', $host) !== 1
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && Credentials::allowsUrl($mode, $url);

        return $canBeCalled ? $url : null;
    }

    public static function receive(\WP_REST_Request $request): \WP_REST_Response
    {
        // Not get_param(): a `mode` in the body would win over the one in the URL.
        $mode = (string) ($request->get_url_params()['mode'] ?? '');
        $secret = Credentials::get($mode, Credentials::WEBHOOK_SECRET);

        try {
            $event = Webhook::verify(
                $request->get_body(),
                $request->get_header('x_ohnpay_signature'),
                $secret,
                ['expectedMode' => $mode]
            );
        } catch (SignatureException $error) {
            Log::warning("Refused a {$mode} webhook: {$error->getMessage()}");
            // Without a secret every request is refused, which says nothing about it.
            if ($secret !== '') {
                WebhookHistory::refused($mode);
            }

            return self::answer(400);
        }

        WebhookHistory::received($mode);

        $orderId = $event['data']['order']['orderId'] ?? null;
        $wcOrderId = is_string($orderId) ? OrderId::wcOrderId($orderId) : null;
        // An Event type or Order this plugin does not know is not an error, or OhnPay would send it again for a day.
        if ($wcOrderId === null || !wc_get_order($wcOrderId) instanceof \WC_Order) {
            return self::answer(200);
        }

        try {
            self::handle($wcOrderId, $mode, (string) $orderId, $event);
        } catch (OhnPayException | \RuntimeException $error) {
            Log::failure("Could not update order {$wcOrderId} from a webhook", $error);

            // OhnPay tries again later; the scheduled check may be faster.
            return self::answer(503);
        }

        return self::answer(200);
    }

    /** @param array<string, mixed> $event */
    private static function handle(int $wcOrderId, string $mode, string $orderId, array $event): void
    {
        $remote = $event['data']['order'];

        $isOurs = OrderLock::run($wcOrderId, 2, static function (\WC_Order $order) use ($mode, $orderId, $event, $remote): bool {
            $attempts = Attempts::of($order);
            $attempt = $attempts->findByOrderId($orderId);
            if ($attempt === null || $attempt->mode !== $mode) {
                return false;
            }

            // OhnPay made the Order but its answer never reached us; the signed Event names it.
            if ($attempt->transactionId === null) {
                $attempt->transactionId = (string) $remote['transactionId'];
                $attempts->save();
            }

            if ($event['type'] === 'order.refunded' && $attempt->transactionId === $remote['transactionId']) {
                OrderSync::noteRefund($order, $attempt, (string) ($remote['refundedAmount'] ?? '0.00'));
                $attempts->save();
            }

            return true;
        });

        if ($isOurs) {
            OrderSync::run($wcOrderId, true);
        }
    }

    /** @param 200|400|503 $status */
    private static function answer(int $status): \WP_REST_Response
    {
        return new \WP_REST_Response(['received' => $status === 200], $status);
    }
}
