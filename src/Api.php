<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Client;
use OhnPay\Exception\ApiException;
use OhnPay\Exception\OhnPayException;

/** Makes SDK clients, and remembers for a few minutes what the store can take. */
final class Api
{
    private const PAY_OPTIONS_SECONDS = 5 * MINUTE_IN_SECONDS;

    /** A checkout page must not wait on every view while OhnPay cannot be reached. */
    private const FAILURE_SECONDS = MINUTE_IN_SECONDS;

    /**
     * A client of one mode.
     *
     * @param array{timeoutMs?: int, maxRetries?: int} $options
     */
    public static function client(string $mode, array $options = []): Client
    {
        $options['transport'] = new WordPressTransport();

        // For development against another server, such as a local merchant-api.
        if (defined('OHNPAY_BASE_URL')) {
            $options['baseUrl'] = (string) constant('OHNPAY_BASE_URL');
        }

        return new Client(
            Credentials::get($mode, Credentials::API_KEY),
            Credentials::get($mode, Credentials::SECRET_KEY),
            $options
        );
    }

    /** A client for work a visitor or OhnPay's webhook waits on: one short attempt. */
    public static function quickClient(string $mode): Client
    {
        return self::client($mode, [
            'timeoutMs' => 4000,
            'maxRetries' => 0,
        ]);
    }

    /**
     * What the store takes now, for showing the payment method. Null when OhnPay
     * could not be asked, which is not the same as taking nothing.
     *
     * @return array<string, mixed>|null
     */
    public static function payOptions(string $mode): ?array
    {
        $cached = get_transient(self::payOptionsKey($mode));
        if (is_array($cached)) {
            return $cached['options'];
        }

        try {
            $options = self::quickClient($mode)->payOptions->list();
        } catch (ApiException $error) {
            // A refused key cannot take a payment; anything else may be over in a minute.
            $options = $error->getStatus() === 401 ? ['acceptingOrders' => false] : null;
            Log::failure('Could not read the pay options', $error);
        } catch (OhnPayException $error) {
            $options = null;
            Log::failure('Could not read the pay options', $error);
        }

        $isAnswer = $options !== null && isset($options['limits']);
        set_transient(
            self::payOptionsKey($mode),
            ['options' => $options],
            $isAnswer ? self::PAY_OPTIONS_SECONDS : self::FAILURE_SECONDS
        );

        return $options;
    }

    public static function forgetPayOptions(string $mode): void
    {
        delete_transient(self::payOptionsKey($mode));
    }

    private static function payOptionsKey(string $mode): string
    {
        return 'ohnpay_pay_options_' . $mode;
    }
}
