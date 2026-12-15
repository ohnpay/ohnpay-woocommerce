<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Client;
use OhnPay\Exception\AuthenticationException;
use OhnPay\Exception\OhnPayException;

/** Makes SDK clients, and remembers for a few minutes what the store can take. */
final class Api
{
    private const ANSWER_SECONDS = 5 * MINUTE_IN_SECONDS;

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
     * What the store takes now, asked at most every few minutes. `options` is null
     * when OhnPay gave none, which is not the same as taking nothing; `isRefused`
     * says that it was the key.
     *
     * @return array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null}
     */
    public static function check(string $mode): array
    {
        /** @var array{checkedAt: int, isRefused: bool, options: array<string, mixed>|null}|false $cached */
        $cached = get_transient(self::checkKey($mode));
        if ($cached !== false) {
            return $cached;
        }

        $options = null;
        $isRefused = false;
        try {
            $options = self::quickClient($mode)->payOptions->list();
        } catch (OhnPayException $error) {
            $isRefused = $error instanceof AuthenticationException;
            Log::failure('Could not read the pay options', $error);
        }

        $check = [
            'checkedAt' => time(),
            'isRefused' => $isRefused,
            'options' => $options,
        ];
        set_transient(self::checkKey($mode), $check, $options !== null ? self::ANSWER_SECONDS : self::FAILURE_SECONDS);

        return $check;
    }

    public static function forgetCheck(string $mode): void
    {
        delete_transient(self::checkKey($mode));
    }

    private static function checkKey(string $mode): string
    {
        return 'ohnpay_check_' . $mode;
    }
}
