<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Settings;

final class PaymentPageTest extends ShopTestCase
{
    protected function tearDown(): void
    {
        wp_dequeue_script('ohnpay-checkout');
        wp_dequeue_script('ohnpay-js');
        parent::tearDown();
    }

    private function choose(string $style): void
    {
        update_option('woocommerce_ohnpay_settings', ['checkout_style' => $style] + get_option('woocommerce_ohnpay_settings'));
    }

    private function show(\WC_Order $order): string
    {
        ob_start();
        do_action('woocommerce_receipt_ohnpay', $order->get_id());

        return (string) ob_get_clean();
    }

    public function testRedirectsUnlessAnotherStyleWasChosen(): void
    {
        foreach (['', 'redirect', 'popup'] as $style) {
            $this->choose($style);
            $order = $this->createOrder();

            self::assertSame($this->latestUrl($order), $this->pay($order));
            self::assertSame(Settings::REDIRECT, Settings::checkoutStyle());
        }
    }

    /** The payment page of the attempt the next press of "pay" uses. */
    private function latestUrl(\WC_Order $order): string
    {
        $this->pay($order);

        return (string) $this->latestAttempt($order)->paymentUrl;
    }

    /** @dataProvider embedded */
    public function testOpensOnTheOrdersPaymentPage(string $style): void
    {
        $this->choose($style);
        $order = $this->createOrder();

        self::assertSame($order->get_checkout_payment_url(true), $this->pay($order));
        $html = $this->show($order);

        $paymentUrl = esc_url((string) $this->latestAttempt($order)->paymentUrl);
        self::assertStringContainsString('data-mode="' . $style . '"', $html);
        self::assertStringContainsString('data-payment-url="' . $paymentUrl . '"', $html);
        self::assertStringContainsString('data-return-url="' . esc_url($order->get_checkout_order_received_url()) . '"', $html);
        // Works without scripts too.
        self::assertStringContainsString('<a href="' . $paymentUrl . '"', $html);
        self::assertTrue(wp_script_is('ohnpay-checkout', 'enqueued'));
        self::assertSame('https://js.ohnpay.com/v1/ohnpay.js', wp_scripts()->registered['ohnpay-js']->src);
        self::assertCount(1, $this->ohnpay->orders);
    }

    /** @return list<array{string}> */
    public function embedded(): array
    {
        return [['modal'], ['inline']];
    }

    public function testAnOrderPaidMeanwhileIsNotPaidAgain(): void
    {
        $this->choose('modal');
        $order = $this->createOrder();
        $this->pay($order);
        $this->ohnpay->set((string) $this->latestAttempt($order)->transactionId, 'PAID');

        $html = $this->show($order);
        self::assertStringNotContainsString('ohnpay-checkout', $html);
        self::assertStringContainsString('This order is paid', $html);
        self::assertTrue($this->reload($order)->is_paid());
        self::assertSame($order->get_checkout_order_received_url(), $this->pay($order));
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testSaysWhyItCannotOpen(): void
    {
        $this->choose('inline');
        $order = $this->createOrder();
        $this->pay($order);
        $this->ohnpay->set((string) $this->latestAttempt($order)->transactionId, 'REVIEW');
        $html = $this->show($order);

        self::assertStringContainsString('do not pay again', $html);
        self::assertStringNotContainsString('ohnpay-checkout', $html);
    }

    public function testAShopBackOnRedirectStillOffersTheLink(): void
    {
        $this->choose('modal');
        $order = $this->createOrder();
        $this->pay($order);
        $this->choose('redirect');

        self::assertStringContainsString('<a href="' . esc_url((string) $this->latestAttempt($order)->paymentUrl) . '"', $this->show($order));
        self::assertFalse(wp_script_is('ohnpay-checkout', 'enqueued'));
    }
}
