<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** The payment attempts of one WooCommerce order, kept in its meta, oldest first. */
final class Attempts
{
    private const META_KEY = '_ohnpay_attempts';

    private \WC_Order $order;

    /** @var list<Attempt> */
    private array $attempts = [];

    private function __construct(\WC_Order $order)
    {
        $this->order = $order;

        $saved = $order->get_meta(self::META_KEY);
        foreach (is_array($saved) ? $saved : [] as $attempt) {
            $this->attempts[] = Attempt::fromArray($attempt);
        }
    }

    public static function of(\WC_Order $order): self
    {
        return new self($order);
    }

    /** How many orders wait for a payment made in this mode, up to 200 recent ones. */
    public static function countWaiting(string $mode): int
    {
        $orders = wc_get_orders([
            'type' => 'shop_order',
            'payment_method' => Plugin::GATEWAY_ID,
            'status' => ['pending', 'on-hold'],
            'date_created' => '>' . (time() - 30 * DAY_IN_SECONDS),
            'limit' => 200,
        ]);

        return count(array_filter(is_array($orders) ? $orders : [], static function (\WC_Order $order) use ($mode): bool {
            return self::of($order)->hasOpen($mode);
        }));
    }

    /** @return list<Attempt> */
    public function all(): array
    {
        return $this->attempts;
    }

    public function latest(): ?Attempt
    {
        return $this->attempts === [] ? null : $this->attempts[count($this->attempts) - 1];
    }

    public function isLatest(Attempt $attempt): bool
    {
        return $this->latest() === $attempt;
    }

    public function findByOrderId(string $orderId): ?Attempt
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->orderId === $orderId) {
                return $attempt;
            }
        }

        return null;
    }

    public function add(string $mode, string $amount): Attempt
    {
        $latest = $this->latest();
        $number = $latest === null ? 1 : $latest->number + 1;

        $attempt = new Attempt($number, $mode, OrderId::make($this->order->get_id(), $number), $amount);
        $this->attempts[] = $attempt;

        return $attempt;
    }

    /** @param string|null $mode Only payments of this mode. */
    public function hasOpen(?string $mode = null): bool
    {
        foreach ($this->attempts as $attempt) {
            if ($attempt->isOpen() && ($mode === null || $attempt->mode === $mode)) {
                return true;
            }
        }

        return false;
    }

    public function save(): void
    {
        $saved = array_map(static function (Attempt $attempt): array {
            return $attempt->toArray();
        }, $this->attempts);

        $this->order->update_meta_data(self::META_KEY, $saved);
        $this->order->save_meta_data();
    }
}
