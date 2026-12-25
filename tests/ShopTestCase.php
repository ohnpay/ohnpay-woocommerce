<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Attempt;
use OhnPay\WooCommerce\Attempts;
use OhnPay\WooCommerce\Credentials;
use PHPUnit\Framework\TestCase;

/** A shop in test mode with OhnPay on, and the fake OhnPay behind it. */
abstract class ShopTestCase extends TestCase
{
    protected const WEBHOOK_SECRET = 'whsec-for-tests';

    /** Who runs the shop: in test mode nobody else can pay. */
    protected const ADMIN = 1;

    protected FakeOhnPay $ohnpay;

    /** @var callable */
    private $http;

    protected function setUp(): void
    {
        wp_set_current_user(self::ADMIN);
        update_option('woocommerce_ohnpay_settings', [
            'enabled' => 'yes',
            'testmode' => 'yes',
            'title' => 'OhnPay',
            'description' => '',
            'payment_minutes' => '15',
        ]);
        Credentials::forget('live');
        Credentials::forget('test');
        Credentials::paste('test', [
            Credentials::API_KEY => 'test_key',
            Credentials::SECRET_KEY => 'secret',
            Credentials::WEBHOOK_SECRET => self::WEBHOOK_SECRET,
        ]);

        $this->ohnpay = new FakeOhnPay();
        $this->http = [$this->ohnpay, 'answer'];
        add_filter('pre_http_request', $this->http, 10, 3);
        add_filter('pre_wp_mail', '__return_true');
    }

    protected function tearDown(): void
    {
        remove_filter('pre_http_request', $this->http);
        as_unschedule_all_actions('', [], 'ohnpay');
        wp_set_current_user(0);
    }

    protected function createOrder(string $total = '500.00', string $phone = '081-234 5678'): \WC_Order
    {
        $order = wc_create_order(['status' => 'pending', 'created_via' => 'checkout']);
        $order->set_payment_method('ohnpay');
        $order->set_billing_first_name('สมชาย');
        $order->set_billing_email('somchai@example.com');
        $order->set_billing_phone($phone);
        $order->set_total($total);
        $order->save();

        return $order;
    }

    protected function reload(\WC_Order $order): \WC_Order
    {
        return wc_get_order($order->get_id());
    }

    /** Press "pay": what WooCommerce's checkout does with the payment method. */
    protected function pay(\WC_Order $order): string
    {
        $gateway = WC()->payment_gateways()->payment_gateways()['ohnpay'];

        return $gateway->process_payment($order->get_id())['redirect'];
    }

    protected function latestAttempt(\WC_Order $order): Attempt
    {
        $attempt = Attempts::of($this->reload($order))->latest();
        self::assertNotNull($attempt);

        return $attempt;
    }

    /** Change the saved deadline of the newest attempt, as if time had passed. */
    protected function endsIn(\WC_Order $order, int $seconds): void
    {
        $order = $this->reload($order);
        $attempts = Attempts::of($order);
        $attempts->latest()->expiresAt = time() + $seconds;
        $attempts->save();
    }

    /**
     * Send the webhook OhnPay would send for an Order as it is now.
     *
     * @param array{type?: string, mode?: string, url?: string, secret?: string, timestamp?: int} $options
     */
    protected function webhook(string $transactionId, array $options = []): int
    {
        $order = $this->ohnpay->orders[$transactionId];
        $body = (string) wp_json_encode([
            'eventId' => 'evt_' . wp_generate_password(8, false),
            'type' => $options['type'] ?? 'order.' . strtolower($order['status']),
            'mode' => $options['mode'] ?? 'test',
            'createdAt' => gmdate('c'),
            'data' => ['order' => $order],
        ]);
        $timestamp = $options['timestamp'] ?? time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $options['secret'] ?? self::WEBHOOK_SECRET);

        $request = new \WP_REST_Request('POST', '/ohnpay/v1/webhook/' . ($options['url'] ?? 'test'));
        $request->set_header('X-Ohnpay-Signature', "t={$timestamp},v1={$signature}");
        $request->set_header('Content-Type', 'application/json');
        $request->set_body($body);

        return rest_do_request($request)->get_status();
    }

    /** @return list<string> */
    protected function notes(\WC_Order $order): array
    {
        return array_map(static function ($note): string {
            return $note->content;
        }, wc_get_order_notes(['order_id' => $order->get_id()]));
    }

    protected function countNotes(\WC_Order $order, string $part): int
    {
        return count(array_filter($this->notes($order), static function (string $note) use ($part): bool {
            return strpos($note, $part) !== false;
        }));
    }
}
