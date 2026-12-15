<?php

// The tests run inside the development site (dev/test.sh), on its real WordPress,
// WooCommerce and database. Only HTTP to OhnPay is faked (FakeOhnPay).
$_SERVER['HTTP_HOST'] = 'localhost:8099';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';

require dirname(__DIR__, 4) . '/wp-load.php';

if (!class_exists(OhnPay\WooCommerce\Plugin::class)) {
    throw new RuntimeException('Activate the plugin in the development site first');
}
