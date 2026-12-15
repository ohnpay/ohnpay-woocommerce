<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\ApiException;

/** WooCommerce > Status > Logs, source `ohnpay`. Never a key, a secret or a customer's details. */
final class Log
{
    public static function failure(string $what, \Throwable $error): void
    {
        $reason = get_class($error) . ': ' . $error->getMessage();
        if ($error instanceof ApiException) {
            $reason = sprintf(
                'HTTP %d %s (request %s)%s',
                $error->getStatus(),
                $error->getErrorCode(),
                $error->getRequestId() ?? '-',
                $error->getErrorCode() === 'VALIDATION_ERROR' ? ' ' . wp_json_encode($error->getDetails()) : ''
            );
        }

        wc_get_logger()->error("{$what}: {$reason}", ['source' => 'ohnpay']);
    }

    public static function warning(string $message): void
    {
        wc_get_logger()->warning($message, ['source' => 'ohnpay']);
    }
}
