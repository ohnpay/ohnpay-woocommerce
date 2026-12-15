<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** What one press of a button came to, shown once to the user who pressed it. */
final class Notice
{
    public const CONNECTED = 'connected';
    /** Connected, but a key this site used before may still work. */
    public const CONNECTED_OLD_KEY_LEFT = 'connected_old_key_left';
    public const CONNECT_DENIED = 'connect_denied';
    public const CONNECT_STALE = 'connect_stale';
    public const CONNECT_FAILED = 'connect_failed';
    public const NOT_SAVED = 'not_saved';
    public const DISCONNECTED = 'disconnected';
    /** OhnPay refused the key before it could be disconnected. */
    public const KEY_REFUSED = 'key_refused';
    public const STILL_CONNECTED = 'still_connected';
    public const COPY_REMOVED = 'copy_removed';
    /** Keys typed by hand: deleted here, which does not revoke them. */
    public const KEYS_REMOVED = 'keys_removed';

    /** Keep a notice for the next page this user opens, so the URL need not carry it. */
    public static function keep(string $notice, string $mode): void
    {
        set_transient(self::key(), [$notice, $mode], 5 * MINUTE_IN_SECONDS);
    }

    /** The kept notice as HTML, which is gone afterwards, or an empty string. */
    public static function takeHtml(): string
    {
        $kept = get_transient(self::key());
        if (!is_array($kept)) {
            return '';
        }
        delete_transient(self::key());

        [$type, $message] = self::read((string) $kept[0], Settings::label((string) $kept[1]));

        return '<div class="notice notice-' . $type . ' inline" role="' . ($type === 'error' ? 'alert' : 'status') . '">'
            . '<p>' . esc_html($message) . '</p></div>';
    }

    /** @return array{'success'|'info'|'warning'|'error', string} */
    private static function read(string $notice, string $mode): array
    {
        switch ($notice) {
            case self::CONNECTED:
                /* translators: %s: Live or Sandbox */
                return ['success', sprintf(__('Connected to OhnPay (%s).', 'ohnpay-for-woocommerce'), $mode)];
            case self::CONNECTED_OLD_KEY_LEFT:
                /* translators: %s: Live or Sandbox */
                return ['warning', sprintf(__('Connected to OhnPay (%s). The key this site used before may still work: revoke it in the OhnPay dashboard if nothing else uses it.', 'ohnpay-for-woocommerce'), $mode)];
            case self::CONNECT_DENIED:
                return ['info', __('Not connected: it was not allowed on the OhnPay dashboard. Nothing changed here.', 'ohnpay-for-woocommerce')];
            case self::CONNECT_STALE:
                return ['error', __('Not connected: you did not start this connection, or it took longer than 15 minutes. Press Connect again.', 'ohnpay-for-woocommerce')];
            case self::NOT_SAVED:
                return ['error', __('OhnPay connected this site, but WordPress could not save the keys. Check the database, then press Connect again.', 'ohnpay-for-woocommerce')];
            case self::DISCONNECTED:
                /* translators: %s: Live or Sandbox */
                return ['success', sprintf(__('Disconnected from OhnPay (%s). This site\'s key no longer works.', 'ohnpay-for-woocommerce'), $mode)];
            case self::KEY_REFUSED:
                return ['warning', __('OhnPay did not accept the key, so it was deleted from this site. It was revoked already, or this site\'s clock is wrong: check in the OhnPay dashboard that this site is no longer connected.', 'ohnpay-for-woocommerce')];
            case self::STILL_CONNECTED:
                return ['error', __('Not disconnected: OhnPay did not confirm it. The key is still saved here. Try again in a moment, or disconnect this site in the OhnPay dashboard.', 'ohnpay-for-woocommerce')];
            case self::COPY_REMOVED:
                return ['success', __('Deleted the copied keys from this site. The site they belong to was not touched.', 'ohnpay-for-woocommerce')];
            case self::KEYS_REMOVED:
                return ['warning', __('Deleted the keys from this site. They still work: revoke the API key in the OhnPay dashboard too.', 'ohnpay-for-woocommerce')];
            default:
                return ['error', __('Not connected: OhnPay did not confirm it. Press Connect again.', 'ohnpay-for-woocommerce')];
        }
    }

    private static function key(): string
    {
        return 'ohnpay_notice_' . get_current_user_id();
    }
}
