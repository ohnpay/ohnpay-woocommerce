<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\Gateway;

final class SettingsTest extends ShopTestCase
{
    private const FIELD = 'woocommerce_ohnpay_';

    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    public function testSavesKeysApartFromTheSettingsAndNeverPrintsThem(): void
    {
        $gateway = $this->save(['test_api_key' => ' test_new ', 'test_secret_key' => 'sk-new-secret']);

        self::assertSame('test_new', Credentials::get('test', Credentials::API_KEY));
        self::assertSame('sk-new-secret', Credentials::get('test', Credentials::SECRET_KEY));
        self::assertStringNotContainsString('new', (string) wp_json_encode(get_option('woocommerce_ohnpay_settings')));

        ob_start();
        $gateway->admin_options();
        $html = (string) ob_get_clean();
        self::assertStringNotContainsString('test_new', $html);
        self::assertStringNotContainsString('sk-new-secret', $html);
        self::assertStringNotContainsString(self::WEBHOOK_SECRET, $html);

        global $wpdb;
        $autoload = $wpdb->get_var("SELECT autoload FROM {$wpdb->options} WHERE option_name = 'ohnpay_credentials'");
        self::assertContains($autoload, ['no', 'off']);
    }

    public function testAnEmptyFieldKeepsTheSavedKey(): void
    {
        $this->save(['test_api_key' => '']);

        self::assertSame('test_key', Credentials::get('test', Credentials::API_KEY));
    }

    public function testRefusesAKeyOfTheOtherMode(): void
    {
        $gateway = $this->save(['test_api_key' => 'live_real', 'live_api_key' => 'test_key']);

        self::assertSame('test_key', Credentials::get('test', Credentials::API_KEY));
        self::assertSame('', Credentials::get('live', Credentials::API_KEY));
        self::assertCount(2, $gateway->get_errors());
    }

    public function testForgetsTheKeysOfOneMode(): void
    {
        Credentials::set('live', Credentials::API_KEY, 'live_key');

        $this->save(['test_forget' => '1']);

        self::assertFalse(Credentials::canCall('test'));
        self::assertSame('live_key', Credentials::get('live', Credentials::API_KEY));
    }

    /** @param array<string, string> $fields */
    private function save(array $fields): Gateway
    {
        $_POST = [];
        foreach ($fields + ['enabled' => '1', 'testmode' => '1', 'payment_minutes' => '15'] as $name => $value) {
            $_POST[self::FIELD . $name] = $value;
        }

        $gateway = new Gateway();
        ob_start();
        $gateway->process_admin_options();
        ob_end_clean();

        return $gateway;
    }
}
