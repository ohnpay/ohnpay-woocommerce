<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\WebhookHistory;

/** What the top of the settings page says in each situation. */
final class StatusPanelTest extends ConnectTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Credentials::forget('test');
        $this->connect();
    }

    public function testEverythingWorks(): void
    {
        WebhookHistory::received('test');

        self::assertStringContainsString('is-good | ConnectionWorkingThis site has its own Sandbox key. Checked ', $this->row('connection'));
        self::assertStringContainsString('is-good | Taking paymentsOpenBank transfer with a slip, Card. From 1.00 to 49,999.99 baht', $this->row('payments'));
        self::assertStringContainsString('is-good | WebhookWorkingLast received ', $this->row('webhook'));
        self::assertStringContainsString('is-unknown | ConnectionNot connected', $this->row('connection', 'live'));
        self::assertSame(1, substr_count($this->settingsPage(), 'In use at checkout'));
    }

    public function testTheKeyWasRevoked(): void
    {
        $this->ohnpay->refusesKeys = true;
        $this->press('check');

        self::assertStringContainsString('is-bad | ConnectionKey refused', $this->row('connection'));
        self::assertStringContainsString('clock is more than 5 minutes off. Connect again.', $this->row('connection'));
        self::assertStringContainsString('is-unknown | Taking payments', $this->row('payments'));
        self::assertFalse($this->isOffered());
    }

    public function testTheStoreIsClosed(): void
    {
        $this->ohnpay->payOptions['acceptingOrders'] = false;
        $this->press('check');

        self::assertStringContainsString('is-good', $this->row('connection'));
        self::assertStringContainsString('is-bad | Taking paymentsStore closed', $this->row('payments'));
    }

    public function testTheStoreHasNoWayToPay(): void
    {
        $this->ohnpay->payOptions['payOptions'] = [];
        $this->press('check');

        self::assertStringContainsString('is-good', $this->row('connection'));
        self::assertStringContainsString('is-bad | Taking paymentsNo way to pay', $this->row('payments'));
    }

    public function testOhnPayDoesNotAnswer(): void
    {
        foreach (['isDown' => true, 'failsWith' => 502] as $property => $value) {
            $this->ohnpay->$property = $value;
            $this->press('check');

            self::assertStringContainsString('is-unknown | ConnectionCannot check right now', $this->row('connection'));
            self::assertStringContainsString('does not mean the site is disconnected', $this->row('connection'));
            self::assertStringContainsString('is-unknown', $this->row('payments'));
            // The customer may still pay once it is back.
            self::assertTrue($this->isOffered());
        }
    }

    public function testCheckAgainDoesNotUseTheCache(): void
    {
        $this->settingsPage();
        $this->settingsPage();
        self::assertSame(1, $this->ohnpay->countOf('GET', '/pay-options'));

        $this->press('check');
        $this->settingsPage();
        self::assertSame(2, $this->ohnpay->countOf('GET', '/pay-options'));
    }

    public function testAWebhookNeverReceivedIsNotCalledWorking(): void
    {
        self::assertStringContainsString('is-unknown | WebhookNot received yet', $this->row('webhook'));
    }

    public function testAForgedWebhookNeitherLooksHealthyNorClosesTheShop(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $transactionId = (string) $this->latestAttempt($order)->transactionId;
        $secret = Credentials::get('test', Credentials::WEBHOOK_SECRET);

        // Before any real one.
        self::assertSame(400, $this->webhook($transactionId, ['secret' => 'guess']));
        self::assertSame(400, $this->unsignedWebhook());
        self::assertStringContainsString('is-bad | WebhookSignature refusedNo webhook received yet. 2 requests', $this->row('webhook'));
        self::assertNull(WebhookHistory::lastReceived('test'));
        self::assertTrue($this->isOffered());

        // A real one heals it, and the next forged one is told apart from it.
        self::assertSame(200, $this->webhook($transactionId, ['secret' => $secret]));
        self::assertStringContainsString('is-good | WebhookWorking', $this->row('webhook'));
        $received = WebhookHistory::lastReceived('test');
        $this->webhook($transactionId, ['secret' => 'guess']);
        self::assertStringContainsString('is-bad | WebhookSignature refusedLast received ', $this->row('webhook'));
        self::assertStringContainsString('1 request without a valid signature since then', $this->row('webhook'));
        self::assertSame($received, WebhookHistory::lastReceived('test'));
        self::assertTrue($this->isOffered());

        // Only the time and the number are kept.
        self::assertSame(['at', 'count'], array_keys((array) get_option('ohnpay_webhook_refused_test')));
    }

    public function testNewKeysStartANewHistory(): void
    {
        WebhookHistory::received('test');

        $this->connect();

        self::assertStringContainsString('Not received yet', $this->row('webhook'));
    }

    public function testALocalShopCannotReceiveWebhooks(): void
    {
        $this->moveTo('http://localhost:8099');
        $this->connect();

        self::assertStringContainsString('is-unknown | WebhookCannot reach this site', $this->row('webhook'));
        self::assertStringContainsString('checked with OhnPay every 5 minutes instead', $this->row('webhook'));
    }

    public function testTypedKeysAreToldApart(): void
    {
        $this->press('disconnect');
        Credentials::paste('test', [
            Credentials::API_KEY => 'test_typed',
            Credentials::SECRET_KEY => 'secret',
        ]);

        self::assertStringContainsString('is-good | ConnectionWorkingUses the Sandbox keys you typed.', $this->row('connection'));
        self::assertStringContainsString('is-bad | WebhookNo webhook secret', $this->row('webhook'));
        self::assertStringContainsString('Connect to OhnPay instead', $this->settingsPage());
    }

    private function unsignedWebhook(): int
    {
        $request = new \WP_REST_Request('POST', '/ohnpay/v1/webhook/test');
        $request->set_body('{"mode":"test","type":"order.paid"}');

        return rest_do_request($request)->get_status();
    }
}
