<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Credentials;
use OhnPay\WooCommerce\Settings;
use OhnPay\WooCommerce\SyncScheduler;
use OhnPay\WooCommerce\Uninstaller;

/** The connect and disconnect buttons, against a fake OhnPay that keeps the real one's rules. */
final class ConnectionTest extends ConnectTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Credentials::forget('test');
    }

    public function testOneVisitToOhnPayConnectsTheSite(): void
    {
        $dashboard = $this->press('connect');
        $pending = get_transient('ohnpay_connect_test_' . self::ADMIN);
        self::assertStringNotContainsString($pending['codeVerifier'], $dashboard);
        self::assertStringContainsString('siteUrl=' . rawurlencode('https://shop.example'), $dashboard);

        $next = $this->comeBack($this->ohnpay->allow($dashboard));

        // The code and the state are out of the address bar.
        self::assertSame('https://shop.example/wp-admin/admin.php?page=wc-settings&tab=checkout&section=ohnpay', $next);
        self::assertTrue(Credentials::isConnected('test'));
        self::assertFalse(get_transient('ohnpay_connect_test_' . self::ADMIN));
        self::assertStringContainsString('Connected to OhnPay (Sandbox).', $this->settingsPage());
        self::assertStringNotContainsString('Connected to OhnPay (Sandbox).', $this->settingsPage(), 'shown once');
        self::assertTrue($this->isOffered());

        $order = $this->createOrder();
        $this->pay($order);
        self::assertSame($this->key('test'), end($this->ohnpay->requests)['key']);
    }

    public function testLiveAndSandboxAreConnectedApart(): void
    {
        $this->connect('live');
        self::assertFalse(Credentials::canCall('test'));

        $this->connect('test');
        self::assertStringStartsWith('live_', $this->key('live'));
        self::assertStringStartsWith('test_', $this->key('test'));

        $this->press('disconnect', 'test');
        self::assertFalse(Credentials::canCall('test'));
        self::assertTrue(Credentials::canCall('live'));
        self::assertFalse($this->ohnpay->siteKeys[$this->key('live')]['isRevoked']);
    }

    public function testConnectingAgainUsesTheNewKey(): void
    {
        $this->connect();
        $old = $this->key('test');
        $order = $this->createOrder();
        $this->pay($order);

        $this->connect();

        $new = $this->key('test');
        self::assertNotSame($old, $new);
        self::assertTrue($this->ohnpay->siteKeys[$old]['isRevoked']);
        self::assertStringContainsString('Connected to OhnPay (Sandbox).', $this->settingsPage());

        // The payment opened with the old key is still this site's.
        $this->ohnpay->set((string) $this->latestAttempt($order)->transactionId, 'PAID');
        SyncScheduler::check($order->get_id());
        self::assertTrue($this->reload($order)->is_paid());
        self::assertSame($new, end($this->ohnpay->requests)['key']);
    }

    public function testConnectingToAnotherStoreGivesUpTheFirstKey(): void
    {
        $this->connect();
        $first = $this->key('test');

        $this->ohnpay->store = 'mer_2';
        $this->connect();

        self::assertTrue($this->ohnpay->siteKeys[$first]['isRevoked']);
        self::assertFalse($this->ohnpay->siteKeys[$this->key('test')]['isRevoked']);
    }

    public function testConnectingOverTypedKeysSaysTheyStillWork(): void
    {
        $this->typeKeys();
        $order = $this->createOrder();
        $this->pay($order);

        $this->connect();

        self::assertStringContainsString('The key this site used before may still work', $this->settingsPage());
        self::assertSame(0, $this->ohnpay->countOf('POST', '/site-connections/disconnect'));

        // The new key cannot read that payment; the customer can pay again all the same.
        $url = $this->pay($order);
        self::assertSame(2, $this->latestAttempt($order)->number);
        self::assertSame($this->latestAttempt($order)->paymentUrl, $url);
        self::assertSame(1, $this->countNotes($order, 'was opened with earlier keys'));
    }

    public function testTheScheduledCheckStopsForAPaymentItCannotRead(): void
    {
        $this->typeKeys();
        $order = $this->createOrder();
        $this->pay($order);
        as_unschedule_all_actions('', [], 'ohnpay');
        $this->connect();

        SyncScheduler::check($order->get_id());

        self::assertFalse(as_has_scheduled_action('ohnpay_sync_order', [$order->get_id()], 'ohnpay'));
        self::assertTrue($this->reload($order)->has_status('pending'));
    }

    public function testOnlyTheUserWhoPressedMayFinish(): void
    {
        $url = $this->ohnpay->allow($this->press('connect'));
        $other = $this->userWithRole('shop_manager');

        wp_set_current_user($other);
        $this->comeBack($url);

        self::assertSame(0, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
        self::assertFalse(Credentials::canCall('test'));
        self::assertStringContainsString('you did not start this connection', $this->settingsPage());

        // The admin who pressed is not disturbed.
        wp_set_current_user(self::ADMIN);
        $this->comeBack($url);
        self::assertTrue(Credentials::isConnected('test'));
    }

    public function testAnAnswerOfTheOtherModeOrStateIsRefused(): void
    {
        $url = $this->ohnpay->allow($this->press('connect'));

        $this->comeBack(str_replace('mode=test', 'mode=live', $url));
        self::assertFalse(Credentials::canCall('live'));

        $this->comeBack(add_query_arg('state', 'someone-elses-state', $url));
        self::assertFalse(Credentials::canCall('test'));
        self::assertSame(0, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
    }

    public function testTheAnswerIsTakenOnce(): void
    {
        $url = $this->ohnpay->allow($this->press('connect'));
        $this->comeBack($url);

        $this->comeBack($url);

        // A second exchange would have ended the connection.
        self::assertSame(1, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
        self::assertFalse($this->ohnpay->siteKeys[$this->key('test')]['isRevoked']);
    }

    public function testALateAnswerIsRefused(): void
    {
        $url = $this->ohnpay->allow($this->press('connect'));
        $key = 'ohnpay_connect_test_' . self::ADMIN;
        set_transient($key, ['expiresAt' => time() - 1] + get_transient($key), 60);

        $this->comeBack($url);

        self::assertFalse(Credentials::canCall('test'));
        self::assertStringContainsString('longer than 15 minutes', $this->settingsPage());
    }

    public function testRefusingOnTheDashboardChangesNothing(): void
    {
        $this->connect();
        $key = $this->key('test');

        $this->comeBack($this->ohnpay->refuse($this->press('connect')));

        self::assertSame($key, $this->key('test'));
        self::assertStringContainsString('it was not allowed', $this->settingsPage());
    }

    public function testALostAnswerIsNeverAskedForAgain(): void
    {
        $this->connect();
        self::assertStringContainsString('is-good', $this->row('connection'));
        $url = $this->ohnpay->allow($this->press('connect'));
        $this->ohnpay->losesNextExchange = true;

        $this->comeBack($url);

        self::assertSame(2, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
        $page = $this->settingsPage();
        self::assertStringContainsString('did not confirm it. Press Connect again', $page);
        // OhnPay did revoke the earlier key, and the panel does not hide it behind the last check.
        self::assertStringContainsString('is-bad | ConnectionKey refused', $this->row('connection'));

        $this->connect();
        self::assertStringContainsString('is-good', $this->row('connection'));
    }

    /** @return array<string, array{string}> */
    public function buttons(): array
    {
        return [
            'connect' => ['connect'],
            'disconnect' => ['disconnect'],
            'check' => ['check'],
        ];
    }

    /** @dataProvider buttons */
    public function testAButtonNeedsItsNonceAndThePermission(string $button): void
    {
        $this->connect();
        $before = count($this->ohnpay->requests);

        $this->press($button, 'test', 'forged');
        $this->press($button, 'test', wp_create_nonce('ohnpay_another'));
        wp_set_current_user($this->userWithRole('customer'));
        self::assertStringContainsString('You may not change', $this->press($button));

        self::assertCount($before, $this->ohnpay->requests);
        self::assertFalse(get_transient('ohnpay_connect_test_' . get_current_user_id()));
        self::assertTrue(Credentials::isConnected('test'));
    }

    public function testComingBackNeedsThePermission(): void
    {
        $customer = $this->userWithRole('customer');
        $url = $this->ohnpay->allow($this->press('connect'));
        wp_set_current_user($customer);
        set_transient("ohnpay_connect_test_{$customer}", get_transient('ohnpay_connect_test_' . self::ADMIN), 60);

        self::assertStringContainsString('You may not change', $this->comeBack($url));
        self::assertSame(0, $this->ohnpay->countOf('POST', '/site-connections/exchange'));
    }

    public function testDisconnectingRevokesTheKeyAtOhnPay(): void
    {
        $this->connect();
        $key = $this->key('test');

        $next = $this->press('disconnect');

        self::assertSame(Settings::url(), $next);
        self::assertTrue($this->ohnpay->siteKeys[$key]['isRevoked']);
        self::assertFalse(get_option('ohnpay_credentials'));
        self::assertFalse($this->isOffered());
        self::assertStringContainsString('Disconnected from OhnPay (Sandbox)', $this->settingsPage());
    }

    public function testAKeyOhnPayRefusesIsDeletedWithAWarning(): void
    {
        $this->connect();
        $this->ohnpay->refusesKeys = true;

        $this->press('disconnect');

        self::assertFalse(get_option('ohnpay_credentials'));
        self::assertStringContainsString('check in the OhnPay dashboard that this site is no longer connected', $this->settingsPage());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public function failures(): array
    {
        return [
            'no answer' => [['isDown' => true]],
            '500' => [['failsWith' => 500]],
            '503' => [['failsWith' => 503]],
            '429' => [['failsWith' => 429]],
        ];
    }

    /**
     * @dataProvider failures
     *
     * @param array<string, mixed> $failure
     */
    public function testAFailedDisconnectKeepsTheKeyAndSaysSo(array $failure): void
    {
        $this->connect();
        $key = $this->key('test');
        foreach ($failure as $property => $value) {
            $this->ohnpay->$property = $value;
        }

        $this->press('disconnect');

        self::assertSame($key, $this->key('test'));
        self::assertStringContainsString('Not disconnected: OhnPay did not confirm it. The key is still saved here.', $this->settingsPage());

        // It can be finished later.
        $this->ohnpay->isDown = false;
        $this->ohnpay->failsWith = null;
        $this->press('disconnect');
        self::assertTrue($this->ohnpay->siteKeys[$key]['isRevoked']);
        self::assertFalse(Credentials::canCall('test'));
    }

    public function testTypedKeysAreOnlyDeletedHere(): void
    {
        $this->typeKeys();

        $this->press('disconnect');

        self::assertFalse(get_option('ohnpay_credentials'));
        self::assertSame([], $this->ohnpay->requests);
        self::assertStringContainsString('revoke the API key in the OhnPay dashboard too', $this->settingsPage());
    }

    public function testHalfTypedKeysCanBeDeletedToo(): void
    {
        Credentials::paste('test', [Credentials::API_KEY => 'test_typed']);
        self::assertStringContainsString('Delete the keys (Sandbox)', $this->settingsPage());
        self::assertStringContainsString('Connect to OhnPay<', $this->settingsPage());

        Uninstaller::run();

        self::assertFalse(get_option('ohnpay_credentials'));
    }

    public function testWarnsAboutOrdersThatWaitForTheirPayment(): void
    {
        $this->connect();
        // Other tests left orders in this shop.
        foreach (wc_get_orders(['status' => ['pending', 'on-hold'], 'limit' => -1]) as $order) {
            $order->delete(true);
        }
        self::assertStringNotContainsString('waiting for', $this->settingsPage());

        $this->pay($this->createOrder());

        self::assertStringContainsString('1 order is waiting for its payment.', $this->settingsPage());
    }

    /** @return array<string, array{string, bool}> */
    public function copies(): array
    {
        return [
            'another domain' => ['https://staging.example', false],
            'a subdomain' => ['https://staging.shop.example', false],
            'a folder of the same domain' => ['https://shop.example/staging', true],
            'another port' => ['https://shop.example:8443', false],
        ];
    }

    /** @dataProvider copies */
    public function testACopyOfTheShopCannotTouchTheRealOne(string $address, bool $isSameDomain): void
    {
        $this->connect();
        $order = $this->createOrder();
        $this->pay($order);
        $key = $this->key('test');
        $before = count($this->ohnpay->requests);

        $this->moveTo($address);

        self::assertFalse($this->isOffered());
        $page = $this->settingsPage();
        self::assertStringContainsString('is-bad | ConnectionConnected for another address', $this->row('connection'));
        self::assertStringContainsString('The saved keys belong to shop.example,', $page);
        self::assertSame($isSameDomain, strpos($page, 'connecting here disconnects the other site') !== false);

        // Nothing the copy does by itself reaches OhnPay: not the scheduled check, nor cancelling the copied order.
        SyncScheduler::check($order->get_id());
        $this->reload($order)->update_status('cancelled');
        self::assertCount($before, $this->ohnpay->requests);

        $this->press('disconnect');
        self::assertCount($before, $this->ohnpay->requests);
        self::assertFalse($this->ohnpay->siteKeys[$key]['isRevoked']);
        self::assertFalse(get_option('ohnpay_credentials'));
        self::assertStringContainsString('The site they belong to was not touched.', $this->settingsPage());
    }

    public function testACopyWithTypedKeysIsClosedToo(): void
    {
        $this->typeKeys();
        self::assertTrue($this->isOffered());

        $this->moveTo('https://staging.example');
        self::assertFalse($this->isOffered());

        // Typing one key here must not bring the copied ones back.
        Credentials::paste('test', [Credentials::WEBHOOK_SECRET => 'whsec-new']);
        self::assertFalse(Credentials::canCall('test'));
    }

    public function testACopyGetsAKeyOfItsOwn(): void
    {
        $this->connect();
        $real = $this->key('test');

        $this->moveTo('https://staging.example');
        $this->connect();

        self::assertNotSame($real, $this->key('test'));
        self::assertTrue($this->isOffered());
        self::assertFalse($this->ohnpay->siteKeys[$real]['isRevoked']);
    }

    public function testTheSchemeOfACronRequestDoesNotCloseTheShop(): void
    {
        $this->connect();

        $this->moveTo('http://shop.example');

        self::assertTrue(Credentials::canCall('test'));
    }

    /** @return array<string, array{string, string, string}> Site Address, WordPress Address, origin. */
    public function addresses(): array
    {
        return [
            'the root' => ['https://shop.example', 'https://shop.example', 'https://shop.example'],
            'a folder' => ['https://shop.example/shop', 'https://shop.example/shop', 'https://shop.example'],
            'WordPress in a folder of its own' => ['https://shop.example', 'https://shop.example/wp', 'https://shop.example'],
            'wp-admin on another domain' => ['https://shop.example', 'https://admin.example/wp', 'https://shop.example'],
            'a Thai domain' => ['https://ร้าน.example', 'https://ร้าน.example', 'https://xn--q3ct9b5e.example'],
            'capitals and the default port' => ['https://Shop.Example:443', 'https://Shop.Example:443', 'https://shop.example'],
        ];
    }

    /** @dataProvider addresses */
    public function testEveryUrlIsOnTheConnectedOrigin(string $home, string $wordPress, string $origin): void
    {
        $this->moveTo($home, $wordPress);

        $dashboard = $this->press('connect');
        self::assertStringContainsString('siteUrl=' . rawurlencode($origin) . '&', $dashboard);
        $back = $this->ohnpay->allow($dashboard);
        self::assertStringStartsWith($origin . '/', $back);

        // When wp-admin is elsewhere, the site passes OhnPay's answer on to it.
        if (strpos($back, 'connected/test') !== false) {
            $back = $this->openRest($back);
            self::assertStringStartsWith($wordPress . '/wp-admin/admin-post.php?', $back);
        }
        $this->comeBack($back);
        self::assertTrue(Credentials::isConnected('test'));

        $order = $this->createOrder();
        $this->pay($order);
        $sent = end($this->ohnpay->requests)['body'];
        $folder = (string) wp_parse_url($home, PHP_URL_PATH);
        self::assertStringStartsWith("{$origin}{$folder}/", $sent['redirectUrl']);
        self::assertStringStartsWith("{$origin}{$folder}/", $sent['webhookUrl']);
    }

    public function testAUrlOnAnotherOriginIsLeftOut(): void
    {
        $this->connect();
        add_filter('woocommerce_get_checkout_order_received_url', $filter = static function (): string {
            return 'https://th.shop.example/thanks';
        });

        $this->pay($this->createOrder());
        remove_filter('woocommerce_get_checkout_order_received_url', $filter);

        $sent = end($this->ohnpay->requests)['body'];
        self::assertArrayNotHasKey('redirectUrl', $sent);
        self::assertStringStartsWith('https://shop.example/', $sent['webhookUrl']);
    }

    public function testOffersNoButtonWhereOhnPayWouldRefuse(): void
    {
        $this->moveTo('http://localhost:8099');
        $page = $this->settingsPage();
        self::assertStringContainsString('OhnPay connects sites that open with https://', $page);
        self::assertSame(Settings::url(), $this->press('connect', 'live'));
        self::assertStringContainsString('siteUrl=' . rawurlencode('http://localhost:8099'), $this->press('connect', 'test'));

        $this->moveTo('https://192.0.2.10');
        self::assertStringContainsString('This one is opened by its IP address', $this->settingsPage());
    }

    public function testDeletingThePluginDisconnectsBothModes(): void
    {
        $this->connect('live');
        $this->connect('test');

        Uninstaller::run();

        self::assertSame([true, true], array_column($this->ohnpay->siteKeys, 'isRevoked'));
        self::assertFalse(get_option('ohnpay_credentials'));
        self::assertFalse(get_option('woocommerce_ohnpay_settings'));
    }

    public function testDeletingThePluginFromACopyLeavesTheRealShop(): void
    {
        $this->connect('live');
        $key = $this->key('live');
        $this->moveTo('https://staging.example');

        Uninstaller::run();

        self::assertFalse($this->ohnpay->siteKeys[$key]['isRevoked']);
        self::assertFalse(get_option('ohnpay_credentials'));
    }

    public function testDeletingThePluginKeepsAKeyOhnPayDidNotHearAbout(): void
    {
        $this->connect('live');
        $this->ohnpay->isDown = true;

        Uninstaller::run();

        self::assertTrue(Credentials::isConnected('live'));
    }

    public function testDeactivatingDoesNotDisconnect(): void
    {
        $this->connect();
        $before = count($this->ohnpay->requests);

        do_action('deactivate_ohnpay-for-woocommerce/ohnpay-for-woocommerce.php', false);

        self::assertCount($before, $this->ohnpay->requests);
        self::assertTrue(Credentials::isConnected('test'));
    }

    public function testNoSecretReachesAPageAUrlOrTheLog(): void
    {
        $dashboard = $this->press('connect', 'live');
        $secrets = [get_transient('ohnpay_connect_live_' . self::ADMIN)['codeVerifier']];
        $this->useMode('live');
        $next = $this->comeBack($this->ohnpay->allow($dashboard));
        $secrets[] = Credentials::get('live', Credentials::API_KEY);
        $secrets[] = Credentials::get('live', Credentials::SECRET_KEY);
        $secrets[] = Credentials::get('live', Credentials::WEBHOOK_SECRET);
        $seen = [$dashboard, $next, $this->settingsPage()];

        // Every failure that is logged: at checkout, on the panel, for a webhook, connecting and disconnecting.
        $order = $this->createOrder();
        $this->pay($order);
        foreach (['isDown' => true, 'failsWith' => 500, 'refusesKeys' => true] as $property => $value) {
            $before = $this->ohnpay->$property;
            $this->ohnpay->$property = $value;
            $this->press('check', 'live');
            $seen[] = $this->settingsPage();
            SyncScheduler::check($order->get_id());
            $this->comeBack($this->ohnpay->allow($this->press('connect', 'live')));
            $seen[] = $this->settingsPage();
            if ($property !== 'refusesKeys') {
                $this->press('disconnect', 'live');
            }
            $seen[] = $this->settingsPage();
            $this->ohnpay->$property = $before;
        }
        $this->webhook((string) $this->latestAttempt($order)->transactionId, ['url' => 'live', 'secret' => 'guess']);
        $seen[] = $this->settingsPage();
        $secrets[] = Credentials::get('live', Credentials::SECRET_KEY);

        self::assertNotSame([], $this->log);
        self::assertCount(5, array_filter($secrets));
        $everything = implode("\n", array_merge($seen, $this->log)) . wp_json_encode(get_option('woocommerce_ohnpay_settings'));
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $everything);
        }

        global $wpdb;
        self::assertContains($wpdb->get_var("SELECT autoload FROM {$wpdb->options} WHERE option_name = 'ohnpay_credentials'"), ['no', 'off']);
    }

    private function key(string $mode): string
    {
        return Credentials::get($mode, Credentials::API_KEY);
    }

    private function typeKeys(): void
    {
        Credentials::paste('test', [
            Credentials::API_KEY => 'test_typed',
            Credentials::SECRET_KEY => 'secret',
            Credentials::WEBHOOK_SECRET => self::WEBHOOK_SECRET,
        ]);
    }

    private function userWithRole(string $role): int
    {
        $name = "ohnpay-{$role}";
        $user = get_user_by('login', $name);

        return $user !== false ? $user->ID : wp_insert_user([
            'user_login' => $name,
            'user_pass' => wp_generate_password(),
            'role' => $role,
        ]);
    }

    /** Open a public REST URL of the site; returns where it sends the browser. */
    private function openRest(string $url): string
    {
        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        wp_parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $request = new \WP_REST_Request('GET', $query['rest_route'] ?? substr($path, (int) strpos($path, '/ohnpay/')));
        $request->set_query_params($query);
        $response = rest_do_request($request);
        self::assertSame(302, $response->get_status());

        return $response->get_headers()['Location'];
    }
}
