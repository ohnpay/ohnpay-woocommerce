<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

/** Connects the plugin's parts to WordPress and WooCommerce. */
final class Plugin
{
    public const VERSION = '0.1.0';

    public const GATEWAY_ID = 'ohnpay';

    private static string $file;

    public static function boot(string $file): void
    {
        self::$file = $file;

        add_action('before_woocommerce_init', [self::class, 'declareCompatibility']);
        add_action('init', [self::class, 'loadTranslations']);
        add_action('plugins_loaded', [self::class, 'start']);
    }

    /** Path of a file of the plugin, from its root. */
    public static function path(string $relative = ''): string
    {
        return plugin_dir_path(self::$file) . $relative;
    }

    /** URL of a file of the plugin, from its root. */
    public static function url(string $relative): string
    {
        return plugins_url($relative, self::$file);
    }

    /** Orders are read and written through WooCommerce only, so both order storages work. */
    public static function declareCompatibility(): void
    {
        if (!class_exists(FeaturesUtil::class)) {
            return;
        }

        FeaturesUtil::declare_compatibility('custom_order_tables', self::$file, true);
        FeaturesUtil::declare_compatibility('cart_checkout_blocks', self::$file, true);
    }

    public static function loadTranslations(): void
    {
        // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- The Thai text ships with the plugin.
        load_plugin_textdomain('ohnpay-for-woocommerce', false, dirname(plugin_basename(self::$file)) . '/languages');
    }

    public static function start(): void
    {
        if (!class_exists('WooCommerce')) {
            return;
        }

        add_filter('woocommerce_payment_gateways', static function (array $gateways): array {
            $gateways[] = Gateway::class;

            return $gateways;
        });
        add_action('woocommerce_blocks_payment_method_type_registration', static function (PaymentMethodRegistry $registry): void {
            $registry->register(new BlocksSupport());
        });

        add_filter('plugin_action_links_' . plugin_basename(self::$file), static function (array $links): array {
            $link = '<a href="' . esc_url(Settings::url()) . '">' . esc_html__('Settings', 'ohnpay-for-woocommerce') . '</a>';

            return ['settings' => $link] + $links;
        });

        ConnectionController::register();
        StatusPanel::register();
        TestModeNotice::register();
        WebhookController::register();
        SyncScheduler::register();
        OrderHooks::register();
        PaymentPage::register();
    }
}
