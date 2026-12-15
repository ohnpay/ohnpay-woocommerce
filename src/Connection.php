<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Client;
use OhnPay\Exception\AuthenticationException;
use OhnPay\Exception\OhnPayException;
use OhnPay\Exception\SiteConnectException;
use OhnPay\SiteConnect;

/**
 * Connects this site to an OhnPay store, one mode at a time, and ends that
 * again. Each step answers with the `Notice` the admin should read.
 */
final class Connection
{
    /** The SDK gives the admin 15 minutes on the dashboard. */
    private const PENDING_SECONDS = 15 * MINUTE_IN_SECONDS;

    /**
     * Begin: the URL of OhnPay's consent page. What proves the answer is ours
     * stays on this server, for the user who pressed the button.
     */
    public static function start(string $mode): string
    {
        $pending = self::siteConnect($mode)->start([
            'platform' => 'woocommerce',
            'siteUrl' => Site::origin(),
            'returnUrl' => Site::asciiUrl(ConnectionController::returnUrl($mode)),
        ]);
        set_transient(self::pendingKey($mode), $pending, self::PENDING_SECONDS);

        return $pending['url'];
    }

    /**
     * The admin is back from OhnPay: exchange the code for this site's keys.
     * Runs once per press of the button, whatever comes of it.
     *
     * @param array<mixed> $query
     *
     * @return string A `Notice` constant.
     */
    public static function finish(string $mode, array $query): string
    {
        $pending = self::takePending($mode);

        try {
            $credentials = self::siteConnect($mode)->finish($query, $pending);
        } catch (SiteConnectException $error) {
            return self::refusal($error);
        } catch (OhnPayException $error) {
            Log::failure("Could not connect the site in {$mode} mode", $error);

            return Notice::CONNECT_FAILED;
        }

        // Read before the new keys take their place.
        $hadKeys = Credentials::canCall($mode);
        $wasConnected = Credentials::isConnected($mode);
        $isSameConnection = Credentials::get($mode, Credentials::SITE_CONNECTION_ID) === $credentials['siteConnectionId'];
        $earlier = $hadKeys ? Api::client($mode) : null;

        // `returnUrl` is on the origin the Owner allowed, or OhnPay would not have answered to it.
        if (!Credentials::connect($mode, $credentials, Site::originOf((string) $pending['returnUrl']))) {
            return Notice::NOT_SAVED;
        }

        // OhnPay ended the earlier key of this same connection by itself.
        if ($earlier === null || $isSameConnection) {
            return Notice::CONNECTED;
        }
        // Connected to another store before: give that key up, as nobody here holds it any more.
        if ($wasConnected && self::endAtOhnPay($earlier) !== Notice::STILL_CONNECTED) {
            return Notice::CONNECTED;
        }

        return Notice::CONNECTED_OLD_KEY_LEFT;
    }

    /**
     * End this site's connection of a mode. Its keys are deleted here only once
     * they are known to be of no more use at OhnPay.
     *
     * @return string A `Notice` constant.
     */
    public static function disconnect(string $mode): string
    {
        // The real shop still works with these: OhnPay must not hear about it from a copy.
        if (Credentials::isFromAnotherSite($mode)) {
            Credentials::forget($mode);

            return Notice::COPY_REMOVED;
        }

        if (!Credentials::isConnected($mode)) {
            Credentials::forget($mode);

            return Notice::KEYS_REMOVED;
        }

        $outcome = self::endAtOhnPay(Api::client($mode));
        if ($outcome !== Notice::STILL_CONNECTED) {
            Credentials::forget($mode);
        }

        return $outcome;
    }

    private static function endAtOhnPay(Client $client): string
    {
        try {
            $client->siteConnection->disconnect();
        } catch (AuthenticationException $error) {
            Log::failure('The key to disconnect was refused', $error);

            return Notice::KEY_REFUSED;
        } catch (OhnPayException $error) {
            Log::failure('Could not disconnect the site', $error);

            return Notice::STILL_CONNECTED;
        }

        return Notice::DISCONNECTED;
    }

    /**
     * What `start` kept for this user, which is gone afterwards. Of two requests
     * at once only the one that deleted it gets it: a code sent twice ends the
     * connection it made.
     *
     * @return array<mixed>
     */
    private static function takePending(string $mode): array
    {
        $pending = get_transient(self::pendingKey($mode));

        return is_array($pending) && delete_transient(self::pendingKey($mode)) ? $pending : [];
    }

    private static function refusal(SiteConnectException $error): string
    {
        switch ($error->getReason()) {
            case SiteConnectException::ACCESS_DENIED:
                return Notice::CONNECT_DENIED;
            case SiteConnectException::STATE_MISMATCH:
            case SiteConnectException::EXPIRED:
                return Notice::CONNECT_STALE;
            default:
                Log::failure('OhnPay\'s answer did not connect the site', $error);

                return Notice::CONNECT_FAILED;
        }
    }

    /** OhnPay's dashboard, where the store is run and this site can be disconnected too. */
    public static function dashboardUrl(): string
    {
        return defined('OHNPAY_DASHBOARD_URL') ? (string) constant('OHNPAY_DASHBOARD_URL') : 'https://dashboard.ohnpay.com';
    }

    private static function siteConnect(string $mode): SiteConnect
    {
        $options = [
            'transport' => new WordPressTransport(),
            'dashboardUrl' => self::dashboardUrl(),
        ];
        // For development against a local merchant-api, with its dashboard in OHNPAY_DASHBOARD_URL.
        if (defined('OHNPAY_BASE_URL')) {
            $options['baseUrl'] = (string) constant('OHNPAY_BASE_URL');
        }

        return new SiteConnect($mode, $options);
    }

    private static function pendingKey(string $mode): string
    {
        return 'ohnpay_connect_' . $mode . '_' . get_current_user_id();
    }
}
