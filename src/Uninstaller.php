<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * Deleting the plugin also disconnects the site, by the same rules as the
 * button: a key OhnPay could not be told about stays saved, so installing the
 * plugin again can still end it. Orders keep their OhnPay references, which the
 * store may need for its books.
 */
final class Uninstaller
{
    public static function run(): void
    {
        if (!is_multisite()) {
            self::cleanSite();

            return;
        }

        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            self::cleanSite();
            restore_current_blog();
        }
    }

    private static function cleanSite(): void
    {
        foreach ([Settings::LIVE, Settings::TEST] as $mode) {
            if (Credentials::has($mode)) {
                Connection::disconnect($mode);
            }
            Api::forgetCheck($mode);
            WebhookHistory::forget($mode);
        }

        delete_option('woocommerce_' . Plugin::GATEWAY_ID . '_settings');
    }
}
