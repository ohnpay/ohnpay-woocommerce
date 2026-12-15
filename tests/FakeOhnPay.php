<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

use PHPUnit\Framework\Assert;

/**
 * OhnPay's API as WordPress reaches it: answers `wp_remote_request` from memory,
 * with the rules of the real one that matter here (idempotent `orderId`, which
 * statuses may be cancelled, what a connected site's key may do). Everything
 * above HTTP is the real code.
 */
final class FakeOhnPay
{
    /** @var array<string, array<string, mixed>> By Transaction ID. */
    public array $orders = [];

    /** @var list<array{method: string, path: string, body: array<string, mixed>, key: string}> */
    public array $requests = [];

    /** @var array<string, mixed> */
    public array $payOptions = [
        'acceptingOrders' => true,
        'limits' => ['minTotalAmount' => '1.00', 'maxTotalAmount' => '49999.99'],
        'payOptions' => [['option' => 'SLIP', 'requires' => []], ['option' => 'CARD', 'requires' => []]],
    ];

    public bool $isDown = false;

    public bool $refusesKeys = false;

    /** Answer every request with this HTTP status. */
    public ?int $failsWith = null;

    /** Exchange the next code but lose the answer on the way. */
    public bool $losesNextExchange = false;

    /** Which store the Owner picks on the consent page. */
    public string $store = 'mer_1';

    /**
     * Keys of connected sites, by API key. Any other key is the store's own.
     *
     * @var array<string, array{secret: string, origin: string, connection: string, isRevoked: bool}>
     */
    public array $siteKeys = [];

    /** @var array<string, array{mode: string, origin: string, returnUrl: string, challenge: string, store: string, key: string|null}> */
    private array $codes = [];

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
            'key' => (string) ($args['headers']['X-Api-Key'] ?? ''),
        ];

        if ($this->isDown) {
            return new \WP_Error('http_request_failed', 'down');
        }
        if ($this->failsWith !== null) {
            return self::error($this->failsWith, 'INTERNAL_ERROR');
        }
        if ($path === '/v1/site-connections/exchange') {
            return $this->exchange($body);
        }
        if ($this->refusesKeys || !$this->isSigned($args, $path, $query)) {
            return self::error(401, 'INVALID_SIGNATURE');
        }

        return $this->route($args['method'], substr($path, 3), $query, $body, (string) $args['headers']['X-Api-Key']);
    }

    /**
     * The Owner allows the site on the dashboard: checks the URL as the consent
     * page does, and returns where the browser goes next.
     */
    public function allow(string $dashboardUrl): string
    {
        $query = $this->readConnectUrl($dashboardUrl);
        $code = wp_generate_password(43, false);
        $this->codes[$code] = [
            'mode' => $query['mode'],
            'origin' => self::origin($query['siteUrl']),
            'returnUrl' => $query['returnUrl'],
            'challenge' => $query['codeChallenge'],
            'store' => $this->store,
            'key' => null,
        ];

        return self::answerUrl($query, ['code' => $code]);
    }

    /** The Owner does not allow it. */
    public function refuse(string $dashboardUrl): string
    {
        $query = $this->readConnectUrl($dashboardUrl);

        return self::answerUrl($query, ['error' => 'access_denied']);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $answer
     */
    private static function answerUrl(array $query, array $answer): string
    {
        return $query['returnUrl'] . (strpos($query['returnUrl'], '?') === false ? '?' : '&')
            . http_build_query($answer + ['state' => $query['state']]);
    }

    /** @return array<string, string> */
    private function readConnectUrl(string $url): array
    {
        Assert::assertStringStartsWith('https://dashboard.ohnpay.com/connect/site?', $url);
        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);

        Assert::assertSame('woocommerce', $query['platform']);
        Assert::assertContains($query['mode'], ['live', 'test']);
        Assert::assertMatchesRegularExpression('/^[A-Za-z][\x21-\x7e]{15,255}$/D', $query['state']);
        Assert::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $query['codeChallenge']);
        Assert::assertSame('S256', $query['codeChallengeMethod']);
        Assert::assertMatchesRegularExpression('/^[\x21-\x7e]{1,2048}$/D', $query['returnUrl']);
        Assert::assertSame(self::origin($query['siteUrl']), self::origin($query['returnUrl']));
        parse_str((string) wp_parse_url($query['returnUrl'], PHP_URL_QUERY), $own);
        Assert::assertSame([], array_intersect(['code', 'state', 'error'], array_keys($own)));

        return $query;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>|\WP_Error
     */
    private function exchange(array $body)
    {
        $code = $this->codes[$body['code']] ?? null;
        $challenge = rtrim(strtr(base64_encode(hash('sha256', (string) $body['codeVerifier'], true)), '+/', '-_'), '=');
        if ($code === null || $challenge !== $code['challenge'] || $body['returnUrl'] !== $code['returnUrl']) {
            return self::error(400, 'INVALID_CODE');
        }
        if ($code['key'] !== null) {
            $this->siteKeys[$code['key']]['isRevoked'] = true;

            return self::error(400, 'INVALID_CODE');
        }

        $connection = 'sic_' . substr(md5($code['store'] . $code['mode'] . $code['origin']), 0, 8);
        foreach ($this->siteKeys as $key => $site) {
            if ($site['connection'] === $connection) {
                $this->siteKeys[$key]['isRevoked'] = true;
            }
        }

        $key = $code['mode'] . '_site' . wp_generate_password(16, false);
        $this->codes[$body['code']]['key'] = $key;
        $this->siteKeys[$key] = [
            'secret' => 'sk-' . wp_generate_password(24, false),
            'origin' => $code['origin'],
            'connection' => $connection,
            'isRevoked' => false,
        ];

        if ($this->losesNextExchange) {
            $this->losesNextExchange = false;

            return new \WP_Error('http_request_failed', 'timed out');
        }

        return self::ok([
            'apiKey' => $key,
            'secretKey' => $this->siteKeys[$key]['secret'],
            'webhookSecret' => 'whsec-' . wp_generate_password(24, false),
            'siteConnectionId' => $connection,
            'merchantId' => $code['store'],
            'mode' => $code['mode'],
        ], 201);
    }

    /**
     * Whether a connected site's request is signed with its own secret. The
     * store's own keys are made up by the tests and always pass.
     *
     * @param array<string, mixed> $args
     */
    private function isSigned(array $args, string $path, string $query): bool
    {
        $site = $this->siteKeys[$args['headers']['X-Api-Key']] ?? null;
        if ($site === null) {
            return true;
        }

        $signed = $args['headers']['X-Timestamp'] . ".{$args['method']}.{$path}" . ($query === '' ? '' : "?{$query}") . ".{$args['body']}";

        return !$site['isRevoked'] && hash_hmac('sha256', $signed, $site['secret']) === $args['headers']['X-Signature'];
    }

    /** As the URL class of the real API writes it, for the ASCII URLs the plugin sends. */
    private static function origin(string $url): string
    {
        Assert::assertMatchesRegularExpression('/^[\x21-\x7e]+$/D', $url);
        $parts = wp_parse_url(strtolower($url));
        $port = $parts['port'] ?? null;

        return $parts['scheme'] . '://' . $parts['host'] . ($port === null || $port === 443 ? '' : ":{$port}");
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
    private function route(string $method, string $path, string $query, array $body, string $key)
    {
        $site = $this->siteKeys[$key] ?? null;
        if ($path === '/site-connections/disconnect') {
            if ($site === null) {
                return self::error(403, 'FORBIDDEN');
            }
            $this->siteKeys[$key]['isRevoked'] = true;

            return self::ok(['disconnected' => true]);
        }
        if ($path === '/pay-options') {
            return self::ok($this->payOptions);
        }
        if ($path === '/orders' && $method === 'POST') {
            foreach (['redirectUrl', 'webhookUrl'] as $field) {
                if ($site !== null && isset($body[$field]) && self::origin($body[$field]) !== $site['origin']) {
                    return self::error(400, 'VALIDATION_ERROR');
                }
            }

            return $this->create($body, $site['connection'] ?? null);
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
        if ($order === null || ($site !== null && $order['connection'] !== $site['connection'])) {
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
    private function create(array $body, ?string $connection)
    {
        $order = null;
        foreach ($this->orders as $existing) {
            if ($existing['orderId'] === $body['orderId'] && $existing['connection'] === $connection) {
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
                'connection' => $connection,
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
