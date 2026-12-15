<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce\Tests;

/** Thrown where a request would end: the message is the redirect's URL, or what `wp_die` says. */
final class Stopped extends \RuntimeException
{
}
