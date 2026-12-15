<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Attempts;
use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\OrderHooks;
use OhnPay\WooCommerce\SyncScheduler;

final class StatusTest extends ShopTestCase
{
    public function testAPaidWebhookCompletesTheOrderOnce(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $completed = 0;
        add_action('woocommerce_payment_complete', $count = static function () use (&$completed): void {
            $completed++;
        });
        $this->ohnpay->set($transactionId, 'PAID');

        self::assertSame(200, $this->webhook($transactionId));
        self::assertSame(200, $this->webhook($transactionId));
        SyncScheduler::check($order->get_id());
        remove_action('woocommerce_payment_complete', $count);

        $order = $this->reload($order);
        self::assertTrue($order->is_paid());
        self::assertSame($transactionId, $order->get_transaction_id());
        self::assertSame(1, $completed);
        self::assertSame(0, $this->countNotes($order, 'again'));
    }

    public function testTheApiNotTheWebhookBodyDecides(): void
    {
        [$order, $transactionId] = $this->payingOrder();

        // A genuine but early Event: the body says PAID, the API still says PENDING.
        $this->ohnpay->set($transactionId, 'PAID');
        $real = $this->ohnpay->orders;
        $api = static function ($answer) use ($transactionId) {
            if (!is_array($answer)) {
                return $answer;
            }
            $answer['body'] = str_replace('"status":"PAID"', '"status":"PENDING"', $answer['body']);

            return $answer;
        };
        add_filter('pre_http_request', $api, 20);
        $this->webhook($transactionId);
        remove_filter('pre_http_request', $api, 20);

        self::assertSame($real, $this->ohnpay->orders);
        self::assertFalse($this->reload($order)->is_paid());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function forgeries(): array
    {
        return [
            'wrong secret' => [['secret' => 'guess']],
            'old' => [['timestamp' => time() - 301]],
            'Live body on the test URL' => [['mode' => 'live']],
            'test body on the Live URL' => [['url' => 'live']],
        ];
    }

    /**
     * @dataProvider forgeries
     *
     * @param array<string, mixed> $options
     */
    public function testRefusesAForgedWebhookWithoutAskingOhnPay(array $options): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'PAID');
        $before = count($this->ohnpay->requests);

        self::assertSame(400, $this->webhook($transactionId, $options));

        self::assertCount($before, $this->ohnpay->requests);
        self::assertFalse($this->reload($order)->is_paid());
    }

    public function testNoWebhookSecretRefusesEveryWebhook(): void
    {
        [, $transactionId] = $this->payingOrder();
        Credentials::paste('test', [Credentials::WEBHOOK_SECRET => '']);

        self::assertSame(400, $this->webhook($transactionId, ['secret' => '']));
    }

    public function testAcceptsEventsItDoesNotKnow(): void
    {
        [$order, $transactionId] = $this->payingOrder();

        self::assertSame(200, $this->webhook($transactionId, ['type' => 'order.something_new']));
        $this->ohnpay->orders['txn_other'] = ['orderId' => 'POS-1', 'status' => 'PAID'] + $this->ohnpay->orders[$transactionId];
        self::assertSame(200, $this->webhook('txn_other'));
        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testAsksForTheWebhookAgainWhenOhnPayCannotBeRead(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'PAID');
        $this->ohnpay->isDown = true;
        self::assertSame(503, $this->webhook($transactionId));

        $this->ohnpay->isDown = false;
        self::assertSame(200, $this->webhook($transactionId));
        self::assertTrue($this->reload($order)->is_paid());
    }

    public function testReviewHoldsAndTheDecisionFollows(): void
    {
        [$order, $transactionId] = $this->payingOrder();

        $this->ohnpay->set($transactionId, 'REVIEW');
        $this->webhook($transactionId);
        self::assertTrue($this->reload($order)->has_status('on-hold'));

        // Rejected: the customer may attach another slip. OhnPay sends no webhook for it.
        $this->ohnpay->set($transactionId, 'PENDING');
        SyncScheduler::check($order->get_id());
        self::assertTrue($this->reload($order)->has_status('pending'));

        $this->ohnpay->set($transactionId, 'REVIEW');
        $this->webhook($transactionId);
        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);
        self::assertTrue($this->reload($order)->is_paid());
    }

    public function testExpiredFailsTheOrder(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'EXPIRED');

        $this->webhook($transactionId);

        self::assertTrue($this->reload($order)->has_status('failed'));
    }

    public function testCancelledInOhnPayCancelsTheOrderWithoutCallingBack(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'CANCELLED');

        $this->webhook($transactionId);

        self::assertTrue($this->reload($order)->has_status('cancelled'));
        self::assertSame(0, $this->ohnpay->countOf('POST', "/orders/{$transactionId}/cancel"));
    }

    public function testAnOldAttemptPaidLateStillPays(): void
    {
        [$order, $old] = $this->payingOrder();
        // The new attempt opens while the old one is, after a mode switch or an answer lost on cancel.
        $attempts = Attempts::of($order = $this->reload($order));
        $attempts->add('test', '500.00');
        $attempts->save();
        $this->pay($order);
        $new = $this->latestAttempt($order)->transactionId;

        $this->ohnpay->set($old, 'PAID');
        $this->webhook($old);
        self::assertTrue($this->reload($order)->is_paid());
        self::assertSame($old, $this->reload($order)->get_transaction_id());

        // The other page expires later: the paid order stays paid.
        $this->ohnpay->set($new, 'EXPIRED');
        $this->webhook($new);
        self::assertTrue($this->reload($order)->is_paid());
    }

    public function testAnOldAttemptThatExpiresDoesNotFailTheNewOne(): void
    {
        [$order, $old] = $this->payingOrder();
        $attempts = Attempts::of($order = $this->reload($order));
        $attempts->add('test', '500.00');
        $attempts->save();
        $this->pay($order);

        $this->ohnpay->set($old, 'EXPIRED');
        $this->webhook($old);

        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testASecondPaymentIsNotedOnce(): void
    {
        [$order, $old] = $this->payingOrder();
        $attempts = Attempts::of($order = $this->reload($order));
        $attempts->add('test', '500.00');
        $attempts->save();
        $this->pay($order);
        $new = $this->latestAttempt($order)->transactionId;

        foreach ([$new, $old, $old] as $transactionId) {
            $this->ohnpay->set($transactionId, 'PAID');
            $this->webhook($transactionId);
        }

        self::assertSame($new, $this->reload($order)->get_transaction_id());
        self::assertSame(1, $this->countNotes($order, $old . '. Refund the second payment'));
    }

    public function testMoneyForACancelledOrderIsHeldNotShipped(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'VERIFYING');
        $this->webhook($transactionId, ['type' => 'order.verifying']);
        $this->reload($order)->update_status('cancelled');

        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);

        $order = $this->reload($order);
        self::assertTrue($order->has_status('on-hold'));
        self::assertNull($order->get_date_paid());
        self::assertSame($transactionId, $order->get_transaction_id());
    }

    public function testMoneyForAnotherTotalIsHeldAndNeverAskedForAgain(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $changed = $this->reload($order);
        $changed->set_total('900.00');
        $changed->save();

        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);

        self::assertTrue($this->reload($order)->has_status('on-hold'));
        $this->expectExceptionMessage('do not pay again');
        $this->pay($order);
    }

    /** @return array<string, array{string, string}> */
    public function mismatches(): array
    {
        return [
            'amount' => ['totalAmount', '5.00'],
            'currency' => ['currency', 'USD'],
            'order ID' => ['orderId', 'WC-000000-1-1'],
        ];
    }

    /** @dataProvider mismatches */
    public function testAPaymentThatDoesNotMatchIsHeld(string $field, string $value): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'PAID');
        $this->ohnpay->orders[$transactionId][$field] = $value;

        SyncScheduler::check($order->get_id());

        $order = $this->reload($order);
        self::assertTrue($order->has_status('on-hold'));
        self::assertNull($order->get_date_paid());
    }

    public function testCancellingTheOrderClosesThePaymentPage(): void
    {
        [$order, $transactionId] = $this->payingOrder();

        $this->reload($order)->update_status('cancelled');

        self::assertSame('CANCELLED', $this->ohnpay->orders[$transactionId]['status']);
        self::assertSame(0, $this->countNotes($order, 'could not be cancelled'));
    }

    public function testWooCommerceKeepsAnUnpaidOrderUntilThePaymentEnds(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->endsIn($order, -60);
        self::assertFalse(OrderHooks::keepWhilePayable(true, $this->reload($order)));

        // OhnPay cannot be read for a day: let the stock go.
        $this->endsIn($order, -DAY_IN_SECONDS - 60);
        self::assertTrue(OrderHooks::keepWhilePayable(true, $this->reload($order)));

        $this->endsIn($order, -60);
        $this->ohnpay->set($transactionId, 'EXPIRED');
        $this->webhook($transactionId);
        self::assertTrue(OrderHooks::keepWhilePayable(true, $this->reload($order)));

        $other = wc_create_order();
        self::assertTrue(OrderHooks::keepWhilePayable(true, $other));
    }

    public function testTheScheduledCheckWorksWithoutWebhooksAndStops(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $id = $order->get_id();
        self::assertTrue(as_has_scheduled_action('ohnpay_sync_order', [$id], 'ohnpay'));
        as_unschedule_all_actions('ohnpay_sync_order', [$id], 'ohnpay');

        $this->ohnpay->isDown = true;
        SyncScheduler::check($id);
        self::assertTrue(as_has_scheduled_action('ohnpay_sync_order', [$id], 'ohnpay'), 'tries again');
        as_unschedule_all_actions('ohnpay_sync_order', [$id], 'ohnpay');

        $this->ohnpay->isDown = false;
        $this->ohnpay->set($transactionId, 'PAID');
        SyncScheduler::check($id);
        self::assertTrue($this->reload($order)->is_paid());
        self::assertFalse(as_has_scheduled_action('ohnpay_sync_order', [$id], 'ohnpay'), 'stops');
    }

    public function testARefundIsNotedOnce(): void
    {
        [$order, $transactionId] = $this->payingOrder();
        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);
        $this->ohnpay->orders[$transactionId]['refundedAmount'] = '200.00';

        $this->webhook($transactionId, ['type' => 'order.refunded']);
        $this->webhook($transactionId, ['type' => 'order.refunded']);

        self::assertSame(1, $this->countNotes($order, '200.00 baht refunded'));
        self::assertTrue($this->reload($order)->is_paid());
    }

    public function testAWebhookForALostAnswerStillPays(): void
    {
        $order = $this->createOrder();
        $this->ohnpay->losesNextCreate = true;
        try {
            $this->pay($order);
        } catch (\Exception $error) {
            $this->ohnpay->isDown = false;
        }
        $transactionId = (string) array_key_first($this->ohnpay->orders);

        $this->ohnpay->set($transactionId, 'PAID');
        $this->webhook($transactionId);

        self::assertTrue($this->reload($order)->is_paid());
    }

    /** @return array{\WC_Order, string} */
    private function payingOrder(): array
    {
        $order = $this->createOrder();
        $this->pay($order);

        return [$order, (string) $this->latestAttempt($order)->transactionId];
    }
}
