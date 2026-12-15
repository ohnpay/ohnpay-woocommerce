<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use OhnPay\Exception\ConnectionException;
use OhnPay\Http\HttpResponse;
use OhnPay\Http\Transport;

/** Sends the SDK's requests through WordPress, so a site's proxy and certificate settings apply. */
final class WordPressTransport implements Transport
{
    public function send(string $method, string $url, array $headers, string $body, int $timeoutMs): HttpResponse
    {
        $userAgent = $headers['User-Agent'] ?? '';
        unset($headers['User-Agent']);

        $response = wp_remote_request($url, [
            'method' => $method,
            'headers' => $headers,
            'user-agent' => trim($userAgent . ' ohnpay-woocommerce/' . Plugin::VERSION),
            'body' => $body === '' ? null : $body,
            'timeout' => $timeoutMs / 1000,
            // Signed headers never go to another address.
            'redirection' => 0,
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Goes to the log, never to a page.
            throw new ConnectionException('Could not reach OhnPay: ' . $response->get_error_message());
        }

        $responseHeaders = [];
        foreach (wp_remote_retrieve_headers($response) as $name => $value) {
            $responseHeaders[(string) $name] = is_array($value) ? (string) end($value) : (string) $value;
        }

        return new HttpResponse(
            (int) wp_remote_retrieve_response_code($response),
            $responseHeaders,
            wp_remote_retrieve_body($response)
        );
    }
}
