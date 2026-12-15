<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use OhnPay\WooCommerce\Gateway;
use OhnPay\WooCommerce\StatusPanel;

/** A shop at https://shop.example, and an admin who presses the buttons of its settings page. */
abstract class ConnectTestCase extends ShopTestCase
{
    protected const ADMIN = 1;

    /** @var array{home: string, siteurl: string} */
    private array $address;

    /** @var list<string> Everything written to WooCommerce's log. */
    protected array $log = [];

    /** @var array<string, callable> */
    private array $filters;

    protected function setUp(): void
    {
        $this->moveTo('https://shop.example');
        $this->filters = [
            'pre_option_home' => function (): string {
                return $this->address['home'];
            },
            'pre_option_siteurl' => function (): string {
                return $this->address['siteurl'];
            },
            'wp_redirect' => static function (string $url): void {
                throw new Stopped($url, 302);
            },
            'wp_die_handler' => static function (): callable {
                return static function ($message, $title, $args): void {
                    throw new Stopped(is_string($message) ? $message : '', (int) ($args['response'] ?? 500));
                };
            },
            'woocommerce_logger_log_message' => function ($message) {
                $this->log[] = (string) $message;

                return $message;
            },
        ];
        foreach ($this->filters as $hook => $filter) {
            add_filter($hook, $filter);
        }

        parent::setUp();
        // What an earlier run left behind when it failed halfway.
        foreach (get_users(['fields' => 'ID']) as $user) {
            delete_transient("ohnpay_connect_live_{$user}");
            delete_transient("ohnpay_connect_test_{$user}");
            delete_transient("ohnpay_notice_{$user}");
        }
        wp_set_current_user(self::ADMIN);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        foreach ($this->filters as $hook => $filter) {
            remove_filter($hook, $filter);
        }
        $_GET = $_POST = $_REQUEST = [];
        unset($_SERVER['HTTPS']);
        wp_set_current_user(0);
    }

    /** Give the site another address, as copying or moving it does. */
    protected function moveTo(string $home, ?string $wordPress = null): void
    {
        $this->address = [
            'home' => $home,
            'siteurl' => $wordPress ?? $home,
        ];
        $_SERVER['HTTPS'] = strpos($home, 'https://') === 0 ? 'on' : 'off';
    }

    /** Press a button of the status panel; returns where the browser goes. */
    protected function press(string $button, string $mode = 'test', ?string $nonce = null): string
    {
        $_POST = [
            'action' => "ohnpay_{$button}",
            'mode' => $mode,
            '_wpnonce' => $nonce ?? wp_create_nonce("ohnpay_{$button}"),
        ];
        $_REQUEST = $_POST;

        return $this->request("admin_post_ohnpay_{$button}")->getMessage();
    }

    /** Open the URL OhnPay sent the browser to; returns where it goes next. */
    protected function comeBack(string $url): string
    {
        wp_parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        $_GET = wp_slash($query);
        $_REQUEST = $_GET;

        return $this->request('admin_post_' . $query['action'])->getMessage();
    }

    /** The whole visit: press the button, the Owner allows it, come back. */
    protected function connect(string $mode = 'test'): void
    {
        $this->comeBack($this->ohnpay->allow($this->press('connect', $mode)));
    }

    /** Run a request that ends in a redirect or in `wp_die`. */
    protected function request(string $hook): Stopped
    {
        try {
            do_action($hook);
        } catch (Stopped $end) {
            return $end;
        }

        self::fail("{$hook} did not end the request");
    }

    /** The settings page as the admin sees it, with the forms in its footer. */
    protected function settingsPage(): string
    {
        ob_start();
        (new Gateway())->admin_options();
        StatusPanel::printForms();

        return (string) ob_get_clean();
    }

    /** The text of one row of the status panel, such as `Connection Working …`. */
    protected function row(string $row, string $mode = 'test'): string
    {
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8">' . $this->settingsPage(), LIBXML_NOERROR);
        $nodes = (new \DOMXPath($document))->query("//section[@data-mode='{$mode}']//tr[@data-row='{$row}']");
        self::assertSame(1, $nodes->length, "row {$row} of {$mode}");
        $cell = $nodes->item(0);

        return $cell->getAttribute('class') . ' | ' . $cell->textContent;
    }

    /** Whether a customer sees OhnPay when paying for an order. */
    protected function isOffered(): bool
    {
        set_query_var('order-pay', $this->createOrder()->get_id());
        try {
            return (new Gateway())->is_available();
        } finally {
            set_query_var('order-pay', '');
        }
    }

    protected function useMode(string $mode): void
    {
        $settings = get_option('woocommerce_ohnpay_settings');
        $settings['testmode'] = $mode === 'live' ? 'no' : 'yes';
        update_option('woocommerce_ohnpay_settings', $settings);
    }
}
