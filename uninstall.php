<?php

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

// Orders keep their OhnPay references, which the store may still need for its books.
delete_option('ohnpay_credentials');
delete_option('woocommerce_ohnpay_settings');
