<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

/**
 * OhnPay's API as WordPress reaches it: answers `wp_remote_request` from memory,
 * with the rules of the real one that matter here (idempotent `orderId`, which
 * statuses may be cancelled). Everything above HTTP is the real code.
 */
final class FakeOhnPay
{
    /** @var array<string, array<string, mixed>> By Transaction ID. */
    public array $orders = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>}> */
    public array $requests = [];

    /** @var array<string, mixed> */
    public array $payOptions = [
        'acceptingOrders' => true,
        'limits' => ['minTotalAmount' => '1.00', 'maxTotalAmount' => '49999.99'],
        'payOptions' => [['option' => 'SLIP', 'requires' => []], ['option' => 'CARD', 'requires' => []]],
    ];

    public bool $isDown = false;

    public bool $refusesKeys = false;

    /** Make the next Order but lose the answer on the way. */
    public bool $losesNextCreate = false;

    private int $count = 0;

    /**
     * @param mixed $preempt
     * @param array<string, mixed> $args
     *
     * @return mixed
     */
    public function answer($preempt, array $args, string $url)
    {
        if (strpos($url, 'ohnpay.com/v1') === false) {
            return $preempt;
        }

        $path = (string) wp_parse_url($url, PHP_URL_PATH);
        $query = (string) wp_parse_url($url, PHP_URL_QUERY);
        $body = json_decode((string) ($args['body'] ?? ''), true) ?: [];
        $this->requests[] = [
            'method' => $args['method'],
            'path' => substr($path, 3),
            'body' => $body,
        ];

        if ($this->isDown) {
            return new \WP_Error('http_request_failed', 'down');
        }
        if ($this->refusesKeys) {
            return self::error(401, 'INVALID_SIGNATURE');
        }

        return $this->route($args['method'], substr($path, 3), $query, $body);
    }

    /** Change an Order as a customer, the shop or time would. */
    public function set(string $transactionId, string $status): void
    {
        $this->orders[$transactionId]['status'] = $status;
    }

    public function countOf(string $method, string $path): int
    {
        return count(array_filter($this->requests, static function (array $request) use ($method, $path): bool {
            return $request['method'] === $method && $request['path'] === $path;
        }));
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return mixed
     */
    private function route(string $method, string $path, string $query, array $body)
    {
        if ($path === '/pay-options') {
            return self::ok($this->payOptions);
        }
        if ($path === '/orders' && $method === 'POST') {
            return $this->create($body);
        }
        if ($path === '/orders') {
            parse_str($query, $parameters);
            foreach ($this->orders as $order) {
                if ($order['orderId'] === $parameters['orderId']) {
                    return self::ok($order);
                }
            }

            return self::error(404, 'ORDER_NOT_FOUND');
        }

        $parts = explode('/', $path);
        $order = $this->orders[$parts[2]] ?? null;
        if ($order === null) {
            return self::error(404, 'ORDER_NOT_FOUND');
        }
        if (($parts[3] ?? '') === 'cancel') {
            if (!in_array($order['status'], ['PENDING', 'REVIEW'], true)) {
                return self::error(409, 'INVALID_STATE');
            }
            $this->set($parts[2], 'CANCELLED');
        }

        return self::ok($this->orders[$parts[2]]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return mixed
     */
    private function create(array $body)
    {
        $order = null;
        foreach ($this->orders as $existing) {
            if ($existing['orderId'] === $body['orderId']) {
                if ($existing['request'] !== $body) {
                    return self::error(409, 'ORDER_ID_CONFLICT');
                }
                $order = $existing;
            }
        }

        if ($order === null) {
            $id = 'txn_' . ++$this->count . '_' . wp_generate_password(6, false);
            $order = [
                'transactionId' => $id,
                'orderId' => $body['orderId'],
                'status' => 'PENDING',
                'totalAmount' => $body['amount'],
                'currency' => 'THB',
                'refundedAmount' => '0.00',
                'expiresAt' => gmdate('c', time() + $body['expiresIn']),
                'paymentUrl' => 'https://sandbox-checkout.ohnpay.com/p/' . $id,
                'request' => $body,
            ];
            $this->orders[$id] = $order;
        }

        if ($this->losesNextCreate) {
            $this->losesNextCreate = false;
            $this->isDown = true;

            return new \WP_Error('http_request_failed', 'timed out');
        }

        return self::ok($order, 201);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function ok(array $data, int $status = 200): array
    {
        return self::response($status, ['success' => true, 'data' => $data]);
    }

    /** @return array<string, mixed> */
    private static function error(int $status, string $code): array
    {
        return self::response($status, [
            'success' => false,
            'error' => ['code' => $code, 'message' => $code, 'requestId' => 'req_fake'],
        ]);
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private static function response(int $status, array $body): array
    {
        return [
            'headers' => [],
            'body' => wp_json_encode($body),
            'response' => ['code' => $status, 'message' => ''],
            'cookies' => [],
            'filename' => null,
        ];
    }
}
