<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\Gateway;

/** A Sandbox payment completes an order without money, so customers must never reach one. */
final class TestModeTest extends ShopTestCase
{
    protected function tearDown(): void
    {
        set_query_var('order-pay', '');
        unset($GLOBALS['current_screen']);
        parent::tearDown();
    }

    public function testOnlyTheShopSeesItInTestMode(): void
    {
        self::assertTrue($this->isOffered());

        wp_set_current_user(0);
        self::assertFalse($this->isOffered());
    }

    public function testCustomersSeeItInLiveMode(): void
    {
        $this->goLive();
        wp_set_current_user(0);

        self::assertTrue($this->isOffered());
        self::assertStringNotContainsString('Test mode', (new Gateway())->get_description());
    }

    public function testACustomerCannotStartASandboxPaymentByAnyWay(): void
    {
        $order = $this->createOrder();
        wp_set_current_user(0);

        try {
            $this->pay($order);
            self::fail('A customer opened a Sandbox payment');
        } catch (\Exception $error) {
            self::assertStringContainsString('cannot take this payment method', $error->getMessage());
        }

        ob_start();
        do_action('woocommerce_receipt_ohnpay', $order->get_id());
        self::assertStringContainsString('cannot take this payment method', (string) ob_get_clean());
        self::assertCount(0, $this->ohnpay->orders);
    }

    public function testACustomerCannotOpenASandboxPaymentOfTheShop(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $paymentUrl = (string) $this->latestAttempt($order)->paymentUrl;
        wp_set_current_user(0);

        ob_start();
        do_action('woocommerce_receipt_ohnpay', $order->get_id());
        self::assertStringNotContainsString(esc_url($paymentUrl), (string) ob_get_clean());
    }

    public function testTheShopIsToldAtCheckoutAndInTheAdmin(): void
    {
        self::assertStringContainsString('Test mode', (new Gateway())->get_description());
        self::assertStringContainsString('test mode', $this->adminNotice('woocommerce_page_wc-settings'));
        self::assertSame('', $this->adminNotice('edit-post'));

        $this->goLive();
        self::assertSame('', $this->adminNotice('woocommerce_page_wc-settings'));
    }

    private function goLive(): void
    {
        Credentials::paste('live', [
            Credentials::API_KEY => 'live_key',
            Credentials::SECRET_KEY => 'secret',
        ]);
        update_option('woocommerce_ohnpay_settings', ['testmode' => 'no'] + get_option('woocommerce_ohnpay_settings'));
    }

    private function isOffered(): bool
    {
        set_query_var('order-pay', $this->createOrder()->get_id());

        return (new Gateway())->is_available();
    }

    private function adminNotice(string $screen): string
    {
        require_once ABSPATH . 'wp-admin/includes/admin.php';
        require_once WC_ABSPATH . 'includes/admin/wc-admin-functions.php';
        set_current_screen($screen);
        ob_start();
        \OhnPay\WooCommerce\TestModeNotice::show();

        return (string) ob_get_clean();
    }
}
