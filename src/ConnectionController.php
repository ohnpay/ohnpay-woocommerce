<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * The buttons of the status panel, and the admin's way back from OhnPay. Each
 * ends in a redirect to the settings page, whose URL carries nothing.
 */
final class ConnectionController
{
    public const CONNECT = 'connect';
    public const DISCONNECT = 'disconnect';
    public const CHECK = 'check';

    private const RETURN_ACTION = 'ohnpay_connected';

    private const REST_NAMESPACE = 'ohnpay/v1';

    public static function register(): void
    {
        foreach ([self::CONNECT, self::DISCONNECT, self::CHECK] as $button) {
            add_action('admin_post_ohnpay_' . $button, static function () use ($button): void {
                self::press($button);
            });
        }

        add_action('admin_post_' . self::RETURN_ACTION, [self::class, 'finish']);
        // Logged out on the way: sign in again and land on the same URL.
        add_action('admin_post_nopriv_' . self::RETURN_ACTION, static function (): void {
            auth_redirect();
        });

        add_action('rest_api_init', static function (): void {
            register_rest_route(self::REST_NAMESPACE, '/connected/(?P<mode>live|test)', [
                'methods' => 'GET',
                'callback' => [self::class, 'passOn'],
                // It only forwards the browser; `finish` does the checks.
                'permission_callback' => '__return_true',
            ]);
        });
    }

    /**
     * A form for one button, to print outside the settings form. A
     * `<button form="…">` with its ID sends it.
     */
    public static function form(string $button, string $mode): string
    {
        return '<form method="post" id="' . esc_attr(self::formId($button, $mode)) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr('ohnpay_' . $button) . '">'
            . '<input type="hidden" name="mode" value="' . esc_attr($mode) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce('ohnpay_' . $button)) . '">'
            . '</form>';
    }

    public static function formId(string $button, string $mode): string
    {
        return "ohnpay-{$button}-{$mode}";
    }

    /**
     * Where OhnPay sends the admin back, on the origin it connects. When wp-admin
     * is on another one, a public URL of the site passes the answer on.
     */
    public static function returnUrl(string $mode): string
    {
        $adminUrl = self::adminReturnUrl($mode);

        return Site::originOf($adminUrl) === Site::origin()
            ? $adminUrl
            : rest_url(self::REST_NAMESPACE . '/connected/' . $mode);
    }

    private static function press(string $button): void
    {
        check_admin_referer('ohnpay_' . $button);
        self::requirePermission();
        $mode = self::mode(isset($_POST['mode']) ? sanitize_key($_POST['mode']) : '');

        // Whatever the button does, also when its answer is lost, the panel asks OhnPay again.
        Api::forgetCheck($mode);
        if ($button === self::CONNECT && Site::connectProblem($mode) === null) {
            self::leaveFor(Connection::start($mode));
        }
        if ($button === self::DISCONNECT) {
            Notice::keep(Connection::disconnect($mode), $mode);
        }

        self::backToSettings();
    }

    /** The admin is back from OhnPay. The SDK's `state`, kept for this user only, stands in for a nonce. */
    public static function finish(): void
    {
        self::requirePermission();

        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- See above.
        $mode = self::mode(isset($_GET['mode']) ? sanitize_key($_GET['mode']) : '');
        Notice::keep(Connection::finish($mode, wp_unslash($_GET)), $mode);
        Api::forgetCheck($mode);
        // phpcs:enable

        self::backToSettings();
    }

    /** @param \WP_REST_Request<array<string, mixed>> $request */
    public static function passOn(\WP_REST_Request $request): \WP_REST_Response
    {
        $answer = array_intersect_key($request->get_query_params(), array_flip(['code', 'state', 'error']));
        $answer = array_map('rawurlencode', array_filter($answer, 'is_string'));
        $url = add_query_arg($answer, self::adminReturnUrl((string) $request->get_url_params()['mode']));

        return new \WP_REST_Response(null, 302, [
            'Location' => $url,
            'Cache-Control' => 'no-store',
        ]);
    }

    /** With the scheme of the site, or the code would cross the network once over http behind some proxies. */
    private static function adminReturnUrl(string $mode): string
    {
        return add_query_arg([
            'action' => self::RETURN_ACTION,
            'mode' => $mode,
        ], admin_url('admin-post.php', (string) wp_parse_url(Site::origin(), PHP_URL_SCHEME)));
    }

    private static function mode(string $mode): string
    {
        if (!in_array($mode, [Settings::LIVE, Settings::TEST], true)) {
            wp_die(esc_html__('Unknown mode.', 'ohnpay-for-woocommerce'), '', ['response' => 400]);
        }

        return $mode;
    }

    private static function requirePermission(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You may not change the payment settings of this shop.', 'ohnpay-for-woocommerce'), '', ['response' => 403]);
        }
    }

    /** @return never */
    private static function backToSettings(): void
    {
        wp_safe_redirect(Settings::url());
        exit;
    }

    /** @return never */
    private static function leaveFor(string $dashboardUrl): void
    {
        add_filter('allowed_redirect_hosts', static function (array $hosts) use ($dashboardUrl): array {
            $hosts[] = (string) wp_parse_url($dashboardUrl, PHP_URL_HOST);

            return $hosts;
        });
        wp_safe_redirect($dashboardUrl);
        exit;
    }
}
