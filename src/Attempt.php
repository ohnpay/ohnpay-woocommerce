<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/**
 * One OhnPay Order made for a WooCommerce order. A customer who comes back after
 * one expired gets another, so an order has a list of them (`Attempts`).
 */
final class Attempt
{
    /** Not known to exist at OhnPay yet: saved before the request, so a lost answer is not lost money. */
    public const UNSENT = 'UNSENT';

    /** The keys changed since, and the ones saved now cannot read it. */
    public const OUT_OF_REACH = 'OUT_OF_REACH';

    private const FINAL_STATUSES = ['PAID', 'EXPIRED', 'CANCELLED', self::OUT_OF_REACH];

    public int $number;

    public string $mode;

    public string $orderId;

    public string $amount;

    public string $status = self::UNSENT;

    public ?string $transactionId = null;

    public ?string $paymentUrl = null;

    /** Unix time of the Transfer deadline. OhnPay may still answer `PAID` for 10 minutes after it. */
    public int $expiresAt = 0;

    /** What OhnPay last said was refunded, so a refund is noted once. */
    public string $refunded = '0.00';

    public function __construct(int $number, string $mode, string $orderId, string $amount)
    {
        $this->number = $number;
        $this->mode = $mode;
        $this->orderId = $orderId;
        $this->amount = $amount;
    }

    /** Whether OhnPay may still change it. */
    public function isOpen(): bool
    {
        return $this->transactionId !== null && !in_array($this->status, self::FINAL_STATUSES, true);
    }

    /** @param array<string, mixed> $created What `orders->create` answered. */
    public function accept(array $created): void
    {
        $this->transactionId = (string) $created['transactionId'];
        $this->paymentUrl = (string) $created['paymentUrl'];
        $this->expiresAt = (int) strtotime((string) $created['expiresAt']);
        $this->status = (string) $created['status'];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /** @param array<string, mixed> $saved */
    public static function fromArray(array $saved): self
    {
        $attempt = new self(
            (int) $saved['number'],
            (string) $saved['mode'],
            (string) $saved['orderId'],
            (string) $saved['amount']
        );
        $attempt->status = (string) $saved['status'];
        $attempt->transactionId = isset($saved['transactionId']) ? (string) $saved['transactionId'] : null;
        $attempt->paymentUrl = isset($saved['paymentUrl']) ? (string) $saved['paymentUrl'] : null;
        $attempt->expiresAt = (int) ($saved['expiresAt'] ?? 0);
        $attempt->refunded = (string) ($saved['refunded'] ?? '0.00');

        return $attempt;
    }
}
