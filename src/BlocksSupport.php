<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** The payment method in the Checkout block. Whether it shows is still `Gateway::is_available`. */
final class BlocksSupport extends AbstractPaymentMethodType
{
    private const SCRIPT = 'ohnpay-blocks';

    /** @var string */
    protected $name = Plugin::GATEWAY_ID;

    public function initialize(): void
    {
        $this->settings = get_option('woocommerce_' . $this->name . '_settings', []);
    }

    public function is_active(): bool
    {
        return Settings::isEnabled();
    }

    /** @return list<string> */
    public function get_payment_method_script_handles(): array
    {
        wp_register_script(
            self::SCRIPT,
            Plugin::url('assets/blocks.js'),
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities'],
            Plugin::VERSION,
            true
        );

        return [self::SCRIPT];
    }

    /** @return array<string, mixed> */
    public function get_payment_method_data(): array
    {
        $gateway = WC()->payment_gateways()->payment_gateways()[$this->name] ?? null;

        return [
            'title' => $gateway === null ? 'OhnPay' : $gateway->get_title(),
            'description' => $gateway === null ? '' : $gateway->get_description(),
            'supports' => ['products'],
        ];
    }
}
