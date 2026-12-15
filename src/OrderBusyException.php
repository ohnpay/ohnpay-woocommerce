<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** Another request is working on the order; try again in a moment. */
final class OrderBusyException extends \RuntimeException
{
}
