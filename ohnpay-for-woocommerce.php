<?php
/**
 * Plugin Name: OhnPay for WooCommerce
 * Plugin URI: https://docs.ohnpay.com
 * Description: Take bank transfers and other Thai payments, verified by OhnPay. The money goes straight to your own account.
 * Version: 0.1.0
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 8.2
 * WC tested up to: 11.3
 * Author: OhnPay
 * Author URI: https://ohnpay.com
 * License: GPL-2.0-or-later
 * Text Domain: ohnpay-for-woocommerce
 * Domain Path: /languages
 */

declare(strict_types=1);

defined('ABSPATH') || exit;

// A checkout without `composer install` has no SDK: do nothing rather than break the site.
if (!is_readable(__DIR__ . '/vendor/autoload.php')) {
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

OhnPay\WooCommerce\Plugin::boot(__FILE__);
