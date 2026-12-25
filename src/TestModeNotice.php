<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** Reminds the shop, on WooCommerce's own admin pages, that customers cannot pay with OhnPay yet. */
final class TestModeNotice
{
    public static function register(): void
    {
        add_action('admin_notices', [self::class, 'show']);
    }

    public static function show(): void
    {
        $screen = get_current_screen();
        if ($screen === null || !in_array($screen->id, wc_get_screen_ids(), true) || !current_user_can('manage_woocommerce')) {
            return;
        }
        // Without keys nobody sees OhnPay at all, and the settings page says so.
        if (!Settings::isEnabled() || Settings::mode() !== Settings::TEST || !Credentials::canCall(Settings::TEST)) {
            return;
        }

        echo '<div class="notice notice-warning"><p>'
            . esc_html__('OhnPay is in test mode: customers do not see it at checkout, and no real money moves.', 'ohnpay-for-woocommerce')
            . ' <a href="' . esc_url(Settings::url()) . '">' . esc_html__('OhnPay settings', 'ohnpay-for-woocommerce') . '</a></p></div>';
    }
}
