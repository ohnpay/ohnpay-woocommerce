<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Api;
use OhnPay\WooCommerce\Attempts;
use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\OrderId;

final class CheckoutTest extends ShopTestCase
{
    public function testSendsTheCustomerToThePaymentPage(): void
    {
        $order = $this->createOrder();

        $url = $this->pay($order);

        $attempt = $this->latestAttempt($order);
        $sent = $this->ohnpay->orders[$attempt->transactionId]['request'];
        self::assertSame($attempt->paymentUrl, $url);
        self::assertSame(OrderId::make($order->get_id(), 1), $sent['orderId']);
        self::assertSame($order->get_id(), OrderId::wcOrderId($sent['orderId']));
        self::assertSame('500.00', $sent['amount']);
        self::assertSame(900, $sent['expiresIn']);
        self::assertSame(['SLIP', 'CARD'], $sent['paymentMethods']);
        self::assertSame(['name' => 'สมชาย', 'email' => 'somchai@example.com', 'phone' => '0812345678'], $sent['customer']);
        // http://localhost: OhnPay would refuse both.
        self::assertArrayNotHasKey('redirectUrl', $sent);
        self::assertArrayNotHasKey('webhookUrl', $sent);
        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testAnHttpsShopGetsTheCustomerAndTheWebhookBack(): void
    {
        $https = static function (string $url): string {
            return str_replace('http://localhost:8099', 'https://shop.example', $url);
        };
        add_filter('woocommerce_get_checkout_order_received_url', $https);
        add_filter('rest_url', $https);

        try {
            $order = $this->createOrder();
            $this->pay($order);
        } finally {
            remove_filter('woocommerce_get_checkout_order_received_url', $https);
            remove_filter('rest_url', $https);
        }

        $sent = end($this->ohnpay->orders)['request'];
        self::assertStringStartsWith('https://shop.example/', $sent['redirectUrl']);
        self::assertStringContainsString('key=' . $order->get_order_key(), $sent['redirectUrl']);
        self::assertStringStartsWith('https://shop.example/', $sent['webhookUrl']);
        self::assertStringContainsString('ohnpay/v1/webhook/test', $sent['webhookUrl']);
    }

    public function testAForeignPhoneNumberDoesNotStopThePayment(): void
    {
        $this->pay($this->createOrder('500.00', '+1 415 555 0172'));

        self::assertArrayNotHasKey('phone', end($this->ohnpay->orders)['request']['customer']);
    }

    public function testPayingAgainReturnsToTheSamePage(): void
    {
        $order = $this->createOrder();

        self::assertSame($this->pay($order), $this->pay($order));
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testPayingAfterItExpiredMakesTheNextAttempt(): void
    {
        $order = $this->createOrder();
        $first = $this->pay($order);
        $this->ohnpay->set($this->latestAttempt($order)->transactionId, 'EXPIRED');

        $second = $this->pay($order);

        self::assertNotSame($first, $second);
        self::assertSame(OrderId::make($order->get_id(), 2), $this->latestAttempt($order)->orderId);
        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testAFailedOrderCanBePaidAgain(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $this->ohnpay->set($this->latestAttempt($order)->transactionId, 'EXPIRED');
        $this->webhook($this->latestAttempt($order)->transactionId);
        self::assertTrue($this->reload($order)->has_status('failed'));

        $this->pay($order);

        self::assertTrue($this->reload($order)->has_status('pending'));
        self::assertSame(2, $this->latestAttempt($order)->number);
    }

    public function testAChangedTotalClosesTheOldPageFirst(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $old = $this->latestAttempt($order)->transactionId;
        $order = $this->reload($order);
        $order->set_total('750.00');
        $order->save();

        $this->pay($order);

        self::assertSame('CANCELLED', $this->ohnpay->orders[$old]['status']);
        self::assertSame('750.00', $this->latestAttempt($order)->amount);
    }

    public function testAlmostOutOfTimeGetsANewPage(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $this->endsIn($order, 30);

        $this->pay($order);

        self::assertSame(2, $this->latestAttempt($order)->number);
    }

    public function testNeverOpensASecondPageWhileASlipIsChecked(): void
    {
        $order = $this->createOrder();
        $url = $this->pay($order);
        $this->endsIn($order, 30);

        $this->ohnpay->set($this->latestAttempt($order)->transactionId, 'VERIFYING');
        self::assertSame($url, $this->pay($order));

        $this->ohnpay->set($this->latestAttempt($order)->transactionId, 'REVIEW');
        $this->assertPayFails($order, 'do not pay again');
        self::assertTrue($this->reload($order)->has_status('on-hold'));
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testAnOrderPaidMeanwhileGoesToItsOwnPage(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        $this->ohnpay->set($this->latestAttempt($order)->transactionId, 'PAID');

        self::assertSame($order->get_checkout_order_received_url(), $this->pay($order));
        self::assertTrue($this->reload($order)->is_paid());
        self::assertCount(1, $this->ohnpay->orders);
    }

    public function testALostAnswerFindsTheSameOhnPayOrder(): void
    {
        $order = $this->createOrder();
        $this->ohnpay->losesNextCreate = true;
        $this->assertPayFails($order, 'not been charged');

        $this->ohnpay->isDown = false;
        $this->pay($order);

        self::assertCount(1, $this->ohnpay->orders);
        self::assertSame(array_key_first($this->ohnpay->orders), $this->latestAttempt($order)->transactionId);
    }

    public function testALostAnswerOfAChangedOrderIsClosedAndReplaced(): void
    {
        $order = $this->createOrder();
        $this->ohnpay->losesNextCreate = true;
        $this->assertPayFails($order, 'not been charged');
        $this->ohnpay->isDown = false;
        $order = $this->reload($order);
        $order->set_total('600.00');
        $order->save();

        $this->pay($order);

        self::assertSame(['CANCELLED', 'PENDING'], array_column($this->ohnpay->orders, 'status'));
        self::assertSame('600.00', $this->latestAttempt($order)->amount);
    }

    public function testOhnPayBeingDownChargesNothingAndSaysSo(): void
    {
        $order = $this->createOrder();
        $this->ohnpay->isDown = true;

        $this->assertPayFails($order, 'not been charged');
        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testShowsOnlyWhenAPaymentCanStart(): void
    {
        $gateway = WC()->payment_gateways()->payment_gateways()['ohnpay'];
        $gateway->enabled = 'yes';
        wc_load_cart();
        WC()->cart->empty_cart();
        $product = wc_get_products(['limit' => 1])[0];
        WC()->cart->add_to_cart($product->get_id());
        WC()->cart->calculate_totals();

        $isShown = function (?callable $change = null) use ($gateway): bool {
            Api::forgetCheck('test');
            $before = [$this->ohnpay->payOptions, $this->ohnpay->isDown, $this->ohnpay->refusesKeys];
            if ($change !== null) {
                $change();
            }
            $shown = $gateway->is_available();
            [$this->ohnpay->payOptions, $this->ohnpay->isDown, $this->ohnpay->refusesKeys] = $before;

            return $shown;
        };

        self::assertTrue($isShown());
        self::assertFalse($isShown(function (): void {
            $this->ohnpay->payOptions['acceptingOrders'] = false;
        }), 'closed store');
        self::assertFalse($isShown(function (): void {
            $this->ohnpay->payOptions['payOptions'] = [];
        }), 'no pay option');
        self::assertFalse($isShown(function (): void {
            $this->ohnpay->payOptions['limits']['maxTotalAmount'] = '249.99';
        }), 'over the limit');
        self::assertFalse($isShown(function (): void {
            $this->ohnpay->refusesKeys = true;
        }), 'revoked key');
        self::assertTrue($isShown(function (): void {
            $this->ohnpay->isDown = true;
        }), 'OhnPay down');

        add_filter('woocommerce_currency', $usd = static function (): string {
            return 'USD';
        });
        self::assertFalse($isShown(), 'not baht');
        remove_filter('woocommerce_currency', $usd);

        Credentials::forget('test');
        self::assertFalse($isShown(), 'no keys');
    }

    public function testAsksForPayOptionsOnceInAWhile(): void
    {
        $gateway = WC()->payment_gateways()->payment_gateways()['ohnpay'];
        $gateway->enabled = 'yes';

        $gateway->is_available();
        $gateway->is_available();

        self::assertSame(1, $this->ohnpay->countOf('GET', '/pay-options'));
    }

    public function testAnAttemptOfTheOtherModeIsLeftAlone(): void
    {
        $order = $this->createOrder();
        $this->pay($order);
        Credentials::paste('live', [
            Credentials::API_KEY => 'live_key',
            Credentials::SECRET_KEY => 'secret',
        ]);
        update_option('woocommerce_ohnpay_settings', ['enabled' => 'yes', 'testmode' => 'no']);

        $this->pay($order);

        $modes = array_column(array_map('get_object_vars', Attempts::of($this->reload($order))->all()), 'mode');
        self::assertSame(['test', 'live'], $modes);
    }

    private function assertPayFails(\WC_Order $order, string $message): void
    {
        try {
            $this->pay($order);
        } catch (\Exception $error) {
            self::assertStringContainsString($message, $error->getMessage());

            return;
        }

        self::fail('The payment started');
    }
}
