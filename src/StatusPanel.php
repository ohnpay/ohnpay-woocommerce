<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * The top of the settings page: for each mode, whether this site is connected,
 * whether the store can take money and whether webhooks arrive, with the buttons
 * that change it. Every state is written out, never shown by colour alone.
 */
final class StatusPanel
{
    private const GOOD = 'good';
    private const BAD = 'bad';
    private const UNKNOWN = 'unknown';

    private const ICONS = [
        self::GOOD => 'yes-alt',
        self::BAD => 'warning',
        self::UNKNOWN => 'minus',
    ];

    private const STYLE = 'ohnpay-admin';

    public static function register(): void
    {
        add_action('admin_enqueue_scripts', static function (string $page): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks a stylesheet.
            $section = isset($_GET['section']) ? sanitize_key($_GET['section']) : '';
            if ($page === 'woocommerce_page_wc-settings' && $section === Plugin::GATEWAY_ID) {
                wp_enqueue_style(self::STYLE, Plugin::url('assets/admin.css'), ['dashicons'], Plugin::VERSION);
            }
        });
    }

    /** The panel's HTML. Its forms follow in the footer, as a form cannot be inside WooCommerce's. */
    public static function html(): string
    {
        add_action('admin_footer', [self::class, 'printForms']);

        return '<div class="ohnpay-panel">' . self::mode(Settings::LIVE) . self::mode(Settings::TEST) . '</div>';
    }

    public static function printForms(): void
    {
        foreach ([Settings::LIVE, Settings::TEST] as $mode) {
            foreach ([ConnectionController::CONNECT, ConnectionController::CHECK, ConnectionController::DISCONNECT] as $button) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `form` escapes each value.
                echo ConnectionController::form($button, $mode);
            }
        }
    }

    private static function mode(string $mode): string
    {
        $isUsed = Settings::isEnabled() && Settings::mode() === $mode && Credentials::canCall($mode);
        $titleId = "ohnpay-{$mode}-title";

        if (Credentials::isFromAnotherSite($mode)) {
            $body = self::copy($mode);
        } elseif (Credentials::canCall($mode)) {
            $body = self::ready($mode);
        } else {
            $body = self::empty($mode);
        }

        return '<section class="ohnpay-mode" data-mode="' . esc_attr($mode) . '" aria-labelledby="' . esc_attr($titleId) . '">'
            . '<h3 id="' . esc_attr($titleId) . '">' . esc_html(Settings::label($mode))
            . ($isUsed ? ' <span class="ohnpay-badge">' . esc_html__('In use at checkout', 'ohnpay-for-woocommerce') . '</span>' : '')
            . '</h3>'
            . self::text($mode === Settings::LIVE
                ? __('Real payments from customers.', 'ohnpay-for-woocommerce')
                : __('For trying things out. No real money moves.', 'ohnpay-for-woocommerce'))
            . $body
            . '</section>';
    }

    /** No keys yet, or not all of those to type by hand. */
    private static function empty(string $mode): string
    {
        $how = __('Sign in to OhnPay, pick your store and allow this site. There are no keys to copy. The key this site gets can only open, read and cancel its own payments; it cannot refund.', 'ohnpay-for-woocommerce');

        return self::table(self::row(
            'connection',
            __('Connection', 'ohnpay-for-woocommerce'),
            self::UNKNOWN,
            __('Not connected', 'ohnpay-for-woocommerce'),
            esc_html(Site::connectProblem($mode) ?? $how)
        )) . self::actions(
            self::connectButton($mode, __('Connect to OhnPay', 'ohnpay-for-woocommerce'), true),
            Credentials::has($mode) ? self::deleteTypedKeys($mode) : ''
        );
    }

    /** Keys of another site: this one was copied or has moved. */
    private static function copy(string $mode): string
    {
        $address = Credentials::address($mode);
        $detail = esc_html(sprintf(
            /* translators: %s: address of a site, such as shop.example */
            __('The saved keys belong to %s, so this site does not use them and OhnPay is off here. If you moved the shop, connect again, then disconnect the old address in the OhnPay dashboard. If this is a copy for testing, leave it or delete the copied keys.', 'ohnpay-for-woocommerce'),
            $address
        ));
        // OhnPay keeps one connection per origin.
        if (strtok($address, '/') === strtok(Site::address(), '/')) {
            $detail .= ' ' . esc_html__('Both addresses are on one domain, which can have one connection: connecting here disconnects the other site.', 'ohnpay-for-woocommerce');
        }

        return self::table(self::row(
            'connection',
            __('Connection', 'ohnpay-for-woocommerce'),
            self::BAD,
            __('Connected for another address', 'ohnpay-for-woocommerce'),
            $detail . ' ' . esc_html((string) Site::connectProblem($mode))
        )) . self::actions(
            self::connectButton($mode, __('Connect this site', 'ohnpay-for-woocommerce'), true),
            self::disconnect(
                $mode,
                __('Delete the copied keys', 'ohnpay-for-woocommerce'),
                __('Deletes them from this site only. The other site stays connected.', 'ohnpay-for-woocommerce')
            )
        );
    }

    /** Keys of this site: what OhnPay says about them now. */
    private static function ready(string $mode): string
    {
        $check = Api::check($mode);
        $isConnected = Credentials::isConnected($mode);

        if ($isConnected) {
            $connect = self::connectButton($mode, __('Connect again', 'ohnpay-for-woocommerce'), $check['isRefused']);
            $disconnect = self::disconnect(
                $mode,
                __('Disconnect', 'ohnpay-for-woocommerce'),
                __('This site\'s key stops working at once, and customers can no longer pay with OhnPay here.', 'ohnpay-for-woocommerce')
            );
        } else {
            $connect = self::connectButton($mode, __('Connect to OhnPay instead', 'ohnpay-for-woocommerce'), $check['isRefused']);
            $disconnect = self::deleteTypedKeys($mode);
        }

        return self::table(
            self::connectionRow($mode, $check, $isConnected),
            self::paymentsRow($check),
            self::webhookRow($mode, $isConnected)
        ) . self::actions(
            self::button(ConnectionController::CHECK, $mode, __('Check again', 'ohnpay-for-woocommerce'), 'button'),
            $connect,
            $disconnect
        );
    }

    /** @param array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null} $check */
    private static function connectionRow(string $mode, array $check, bool $isConnected): string
    {
        $title = __('Connection', 'ohnpay-for-woocommerce');
        /* translators: %s: date and time */
        $checked = esc_html(sprintf(__('Checked %s.', 'ohnpay-for-woocommerce'), self::time($check['checkedAt'])));

        if ($check['isRefused']) {
            $fix = $isConnected
                ? __('The key was revoked, or this site\'s clock is more than 5 minutes off. Connect again.', 'ohnpay-for-woocommerce')
                : __('The key was revoked or typed wrong, or this site\'s clock is more than 5 minutes off. Connect to OhnPay, or type the keys again below.', 'ohnpay-for-woocommerce');

            return self::row('connection', $title, self::BAD, __('Key refused', 'ohnpay-for-woocommerce'), esc_html($fix) . ' ' . $checked);
        }
        if ($check['options'] === null) {
            return self::row(
                'connection',
                $title,
                self::UNKNOWN,
                __('Cannot check right now', 'ohnpay-for-woocommerce'),
                esc_html__('OhnPay did not answer. This does not mean the site is disconnected; check again in a moment.', 'ohnpay-for-woocommerce') . ' ' . $checked
            );
        }

        if ($isConnected) {
            /* translators: %s: Live or Sandbox */
            $how = __('This site has its own %s key.', 'ohnpay-for-woocommerce');
        } else {
            /* translators: %s: Live or Sandbox */
            $how = __('Uses the %s keys you typed.', 'ohnpay-for-woocommerce');
        }

        return self::row(
            'connection',
            $title,
            self::GOOD,
            __('Working', 'ohnpay-for-woocommerce'),
            esc_html(sprintf($how, Settings::label($mode))) . ' ' . $checked
        );
    }

    /** @param array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null} $check */
    private static function paymentsRow(array $check): string
    {
        $title = __('Taking payments', 'ohnpay-for-woocommerce');
        $options = $check['options'];

        if ($options === null) {
            return self::row(
                'payments',
                $title,
                self::UNKNOWN,
                __('Not known', 'ohnpay-for-woocommerce'),
                esc_html__('Shown once the connection works.', 'ohnpay-for-woocommerce')
            );
        }
        if (($options['acceptingOrders'] ?? false) !== true) {
            return self::row(
                'payments',
                $title,
                self::BAD,
                __('Store closed', 'ohnpay-for-woocommerce'),
                esc_html__('The store is closed in OhnPay, so customers do not see OhnPay at checkout. Open it in the dashboard.', 'ohnpay-for-woocommerce') . self::dashboardLink()
            );
        }

        $methods = array_map([self::class, 'method'], array_column($options['payOptions'] ?? [], 'option'));
        if ($methods === []) {
            return self::row(
                'payments',
                $title,
                self::BAD,
                __('No way to pay', 'ohnpay-for-woocommerce'),
                esc_html__('The store has no receiving account or payment provider turned on, so customers do not see OhnPay at checkout. Add one in the dashboard.', 'ohnpay-for-woocommerce') . self::dashboardLink()
            );
        }

        return self::row('payments', $title, self::GOOD, __('Open', 'ohnpay-for-woocommerce'), esc_html(sprintf(
            /* translators: 1: list of payment methods, 2: smallest amount, 3: largest amount */
            __('%1$s. From %2$s to %3$s baht per order.', 'ohnpay-for-woocommerce'),
            implode(', ', $methods),
            number_format_i18n((float) $options['limits']['minTotalAmount'], 2),
            number_format_i18n((float) $options['limits']['maxTotalAmount'], 2)
        )));
    }

    private static function webhookRow(string $mode, bool $isConnected): string
    {
        $title = __('Webhook', 'ohnpay-for-woocommerce');
        $instead = esc_html__('Orders are checked with OhnPay every 5 minutes instead.', 'ohnpay-for-woocommerce');

        if (WebhookController::url($mode) === null) {
            return self::row(
                'webhook',
                $title,
                self::UNKNOWN,
                __('Cannot reach this site', 'ohnpay-for-woocommerce'),
                esc_html__('OhnPay sends webhooks only to a public https address.', 'ohnpay-for-woocommerce') . ' ' . $instead
            );
        }
        if (Credentials::get($mode, Credentials::WEBHOOK_SECRET) === '') {
            return self::row(
                'webhook',
                $title,
                self::BAD,
                __('No webhook secret', 'ohnpay-for-woocommerce'),
                $instead . ' ' . esc_html__('Type the webhook secret below to update them at once.', 'ohnpay-for-woocommerce')
            );
        }

        $received = WebhookHistory::lastReceived($mode);
        /* translators: %s: date and time */
        $last = $received === null ? '' : esc_html(sprintf(__('Last received %s.', 'ohnpay-for-woocommerce'), self::time($received)));

        $refusals = WebhookHistory::refusals($mode);
        if ($refusals['count'] > 0) {
            $refused = sprintf(
                /* translators: 1: number of requests, 2: date and time */
                _n(
                    '%1$s request without a valid signature since then, at %2$s.',
                    '%1$s requests without a valid signature since then, the latest at %2$s.',
                    $refusals['count'],
                    'ohnpay-for-woocommerce'
                ),
                number_format_i18n($refusals['count']),
                self::time($refusals['at'])
            );
            $fix = $isConnected
                ? __('If orders are updated late, connect again to renew the webhook secret. Otherwise someone else sent them: they change nothing.', 'ohnpay-for-woocommerce')
                : __('If orders are updated late, check the webhook secret. Otherwise someone else sent them: they change nothing.', 'ohnpay-for-woocommerce');

            return self::row(
                'webhook',
                $title,
                self::BAD,
                __('Signature refused', 'ohnpay-for-woocommerce'),
                ($last === '' ? esc_html__('No webhook received yet.', 'ohnpay-for-woocommerce') : $last) . ' ' . esc_html($refused) . ' ' . esc_html($fix)
            );
        }
        if ($received === null) {
            return self::row(
                'webhook',
                $title,
                self::UNKNOWN,
                __('Not received yet', 'ohnpay-for-woocommerce'),
                esc_html__('The first one arrives when a customer pays.', 'ohnpay-for-woocommerce')
            );
        }

        return self::row('webhook', $title, self::GOOD, __('Working', 'ohnpay-for-woocommerce'), $last);
    }

    /** @param string $detail HTML, already escaped. */
    private static function row(string $id, string $title, string $state, string $label, string $detail): string
    {
        return '<tr class="is-' . esc_attr($state) . '" data-row="' . esc_attr($id) . '">'
            . '<th scope="row">' . esc_html($title) . '</th>'
            . '<td><strong class="ohnpay-state"><span class="dashicons dashicons-' . esc_attr(self::ICONS[$state]) . '" aria-hidden="true"></span>'
            . esc_html($label) . '</strong><p>' . $detail . '</p></td></tr>';
    }

    private static function table(string ...$rows): string
    {
        return '<table class="ohnpay-status"><tbody>' . implode('', $rows) . '</tbody></table>';
    }

    private static function actions(string ...$items): string
    {
        return '<div class="ohnpay-actions">' . implode('', $items) . '</div>';
    }

    /** The connect button, unless OhnPay would refuse this site. */
    private static function connectButton(string $mode, string $label, bool $isMain): string
    {
        return Site::connectProblem($mode) !== null ? '' : self::button(ConnectionController::CONNECT, $mode, $label, $isMain ? 'button button-primary' : 'button');
    }

    /** Ending a connection takes two steps: opening this shows what it does, and then the button. */
    private static function disconnect(string $mode, string $label, string $effect): string
    {
        $waiting = Credentials::canCall($mode) ? Attempts::countWaiting($mode) : 0;
        $warning = $waiting === 0 ? '' : '<p class="ohnpay-warning">' . esc_html(sprintf(
            /* translators: %s: number of orders */
            _n(
                '%s order is waiting for its payment. This site will not learn that the customer paid.',
                '%s orders are waiting for their payment. This site will not learn that the customers paid.',
                $waiting,
                'ohnpay-for-woocommerce'
            ),
            number_format_i18n($waiting)
        )) . '</p>';

        return '<details class="ohnpay-disconnect"><summary>' . esc_html($label) . '…</summary>'
            . self::text($effect) . $warning
            . self::button(ConnectionController::DISCONNECT, $mode, $label . ' (' . Settings::label($mode) . ')', 'button ohnpay-danger')
            . '</details>';
    }

    private static function deleteTypedKeys(string $mode): string
    {
        return self::disconnect(
            $mode,
            __('Delete the keys', 'ohnpay-for-woocommerce'),
            __('Deletes the keys you typed from this site. They keep working until you revoke the API key in the OhnPay dashboard.', 'ohnpay-for-woocommerce')
        );
    }

    private static function button(string $button, string $mode, string $label, string $class): string
    {
        return '<button type="submit" class="' . esc_attr($class) . '" form="' . esc_attr(ConnectionController::formId($button, $mode)) . '">'
            . esc_html($label) . '</button>';
    }

    private static function text(string $text): string
    {
        return '<p>' . esc_html($text) . '</p>';
    }

    private static function dashboardLink(): string
    {
        return ' <a href="' . esc_url(Connection::dashboardUrl()) . '" target="_blank" rel="noopener">'
            . esc_html__('Open the OhnPay dashboard', 'ohnpay-for-woocommerce') . '</a>';
    }

    private static function time(int $time): string
    {
        return (string) wp_date(get_option('date_format') . ' ' . get_option('time_format'), $time);
    }

    /** A Pay option by name. OhnPay adds new ones without notice, and those keep their code. */
    private static function method(string $option): string
    {
        switch ($option) {
            case 'SLIP':
                return __('Bank transfer with a slip', 'ohnpay-for-woocommerce');
            case 'PROMPTPAY_QR':
                return __('PromptPay QR', 'ohnpay-for-woocommerce');
            case 'TRUEMONEY_WALLET':
                return __('TrueMoney Wallet', 'ohnpay-for-woocommerce');
            case 'CARD':
                return __('Card', 'ohnpay-for-woocommerce');
            case 'CARD_INSTALLMENTS':
                return __('Card instalments', 'ohnpay-for-woocommerce');
            case 'E_WALLET':
                return __('E-wallet', 'ohnpay-for-woocommerce');
            case 'MOBILE_BANKING':
                return __('Mobile banking', 'ohnpay-for-woocommerce');
            case 'BUY_NOW_PAY_LATER':
                return __('Buy now, pay later', 'ohnpay-for-woocommerce');
            default:
                return $option;
        }
    }
}
