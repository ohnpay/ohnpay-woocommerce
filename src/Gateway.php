<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** The payment method in WooCommerce's checkout and its settings page. */
final class Gateway extends \WC_Payment_Gateway
{
    /** Settings kept in `Credentials`: mode, name there, API key prefix it must start with. */
    private const SECRET_FIELDS = [
        'live_api_key' => [Settings::LIVE, Credentials::API_KEY, 'live_'],
        'live_secret_key' => [Settings::LIVE, Credentials::SECRET_KEY, ''],
        'live_webhook_secret' => [Settings::LIVE, Credentials::WEBHOOK_SECRET, ''],
        'test_api_key' => [Settings::TEST, Credentials::API_KEY, 'test_'],
        'test_secret_key' => [Settings::TEST, Credentials::SECRET_KEY, ''],
        'test_webhook_secret' => [Settings::TEST, Credentials::WEBHOOK_SECRET, ''],
    ];

    public function __construct()
    {
        $this->id = Plugin::GATEWAY_ID;
        $this->method_title = 'OhnPay';
        $this->method_description = __('Customers pay on OhnPay\'s page by bank transfer or the other ways you turned on in the OhnPay dashboard. The money goes straight to your own account; OhnPay only verifies it.', 'ohnpay-for-woocommerce');
        $this->has_fields = false;
        $this->supports = ['products'];

        $this->init_form_fields();
        $this->init_settings();

        $this->title = (string) $this->get_option('title');
        $this->description = (string) $this->get_option('description');
        $this->enabled = (string) $this->get_option('enabled');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, function (): void {
            $this->process_admin_options();
        });
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable', 'ohnpay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Show OhnPay at checkout', 'ohnpay-for-woocommerce'),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'ohnpay-for-woocommerce'),
                'type' => 'text',
                'description' => __('What the customer sees at checkout.', 'ohnpay-for-woocommerce'),
                'default' => __('Bank transfer / PromptPay', 'ohnpay-for-woocommerce'),
            ],
            'description' => [
                'title' => __('Description', 'ohnpay-for-woocommerce'),
                'type' => 'textarea',
                'default' => __('Pay on the next page and we confirm your order as soon as the payment is verified.', 'ohnpay-for-woocommerce'),
            ],
            'payment_minutes' => [
                'title' => __('Time to pay (minutes)', 'ohnpay-for-woocommerce'),
                'type' => 'number',
                'description' => __('Between 5 and 1440. After it ends the order fails, and the customer can start again.', 'ohnpay-for-woocommerce'),
                'default' => '15',
                'custom_attributes' => ['min' => '5', 'max' => '1440', 'step' => '1'],
            ],
            'testmode' => [
                'title' => __('Test mode', 'ohnpay-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Use Sandbox: no real money moves', 'ohnpay-for-woocommerce'),
                'default' => 'yes',
            ],
            'live' => [
                'title' => __('Live keys', 'ohnpay-for-woocommerce'),
                'type' => 'title',
                'description' => self::keysHelp(),
            ],
            'live_api_key' => $this->secretField(__('API key', 'ohnpay-for-woocommerce')),
            'live_secret_key' => $this->secretField(__('Secret key', 'ohnpay-for-woocommerce')),
            'live_webhook_secret' => $this->secretField(__('Webhook secret', 'ohnpay-for-woocommerce')),
            'live_forget' => $this->forgetField(),
            'test' => [
                'title' => __('Sandbox keys', 'ohnpay-for-woocommerce'),
                'type' => 'title',
                'description' => self::keysHelp(),
            ],
            'test_api_key' => $this->secretField(__('API key', 'ohnpay-for-woocommerce')),
            'test_secret_key' => $this->secretField(__('Secret key', 'ohnpay-for-woocommerce')),
            'test_webhook_secret' => $this->secretField(__('Webhook secret', 'ohnpay-for-woocommerce')),
            'test_forget' => $this->forgetField(),
        ];
    }

    /**
     * Shown only when a payment can really start: keys for the mode, baht, and an
     * amount the store takes. When OhnPay cannot be asked it stays, because the
     * reason may be over by the time the customer pays.
     */
    public function is_available(): bool
    {
        $mode = Settings::mode();
        if (!parent::is_available() || !Credentials::canCall($mode) || get_woocommerce_currency() !== 'THB') {
            return false;
        }

        $options = Api::payOptions($mode);
        if ($options === null) {
            return true;
        }

        $total = (float) $this->get_order_total();

        return ($options['acceptingOrders'] ?? false) === true
            && ($options['payOptions'] ?? []) !== []
            && $total >= (float) $options['limits']['minTotalAmount']
            && $total <= (float) $options['limits']['maxTotalAmount'];
    }

    /**
     * @param int $order_id
     *
     * @return array<string, string>
     */
    public function process_payment($order_id): array
    {
        try {
            return [
                'result' => 'success',
                'redirect' => Checkout::start((int) $order_id),
            ];
        } catch (PaymentException $error) {
            // Both checkouts show the message of an exception thrown here.
            throw new \Exception(esc_html($error->getMessage()));
        }
    }

    /** Says why the method does not show, instead of leaving the shop to guess. */
    public function admin_options(): void
    {
        $mode = Settings::mode();
        $problem = null;

        if (get_woocommerce_currency() !== 'THB') {
            $problem = __('OhnPay takes Thai baht only. Change the shop\'s currency to THB to use it.', 'ohnpay-for-woocommerce');
        } elseif (!Credentials::canCall($mode)) {
            $problem = __('Add the API key and secret key of the mode you use to show OhnPay at checkout.', 'ohnpay-for-woocommerce');
        } elseif (Credentials::get($mode, Credentials::WEBHOOK_SECRET) === '') {
            $problem = __('Without the webhook secret, orders are updated a few minutes late instead of at once.', 'ohnpay-for-woocommerce');
        }

        if ($problem !== null) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($problem) . '</p></div>';
        }

        parent::admin_options();
    }

    public function process_admin_options(): bool
    {
        $saved = parent::process_admin_options();

        foreach ([Settings::LIVE, Settings::TEST] as $mode) {
            if ($this->get_option($mode . '_forget') === 'yes') {
                Credentials::forget($mode);
                $this->update_option($mode . '_forget', 'no');
            }
            Api::forgetPayOptions($mode);
        }

        $this->display_errors();

        return $saved;
    }

    /**
     * A key's field: says whether one is saved, and never prints it.
     *
     * @param string $key
     * @param array<string, mixed> $data
     */
    public function generate_ohnpay_secret_html($key, $data): string
    {
        [$mode, $name] = self::SECRET_FIELDS[$key];
        $fieldKey = $this->get_field_key($key);
        $isSaved = Credentials::get($mode, $name) !== '';
        $placeholder = $isSaved ? __('Saved. Type a new one to replace it.', 'ohnpay-for-woocommerce') : '';

        return '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr($fieldKey) . '">'
            . esc_html((string) $data['title']) . '</label></th><td class="forminp">'
            . '<input class="input-text regular-input" type="password" autocomplete="new-password" spellcheck="false" value=""'
            . ' name="' . esc_attr($fieldKey) . '" id="' . esc_attr($fieldKey) . '" placeholder="' . esc_attr($placeholder) . '">'
            . '</td></tr>';
    }

    /**
     * Keep a typed key in `Credentials`; an empty field keeps the saved one. What
     * is returned goes into the gateway's own settings, so it is always empty.
     *
     * @param string $key
     * @param string|null $value
     */
    public function validate_ohnpay_secret_field($key, $value): string
    {
        [$mode, $name, $prefix] = self::SECRET_FIELDS[$key];
        $value = trim((string) wp_unslash($value));
        if ($value === '') {
            return '';
        }

        $isValid = preg_match('/^[\x21-\x7e]{1,255}$/D', $value) === 1
            && ($prefix === '' || strpos($value, $prefix) === 0);
        if (!$isValid) {
            $this->add_error(sprintf(
                /* translators: 1: field name, 2: live_ or test_ */
                __('%1$s was not saved: it does not look like a key of this mode (%2$s).', 'ohnpay-for-woocommerce'),
                $this->form_fields[$key]['title'],
                $mode === Settings::LIVE ? 'live_…' : 'test_…'
            ));

            return '';
        }

        Credentials::set($mode, $name, $value);

        return '';
    }

    /** @return array<string, string> */
    private function secretField(string $title): array
    {
        return [
            'title' => $title,
            'type' => 'ohnpay_secret',
            'default' => '',
        ];
    }

    /** @return array<string, string> */
    private function forgetField(): array
    {
        return [
            'title' => __('Remove keys', 'ohnpay-for-woocommerce'),
            'type' => 'checkbox',
            'label' => __('Delete the saved keys of this mode when I save', 'ohnpay-for-woocommerce'),
            'default' => 'no',
        ];
    }

    private static function keysHelp(): string
    {
        return __('From the OhnPay dashboard, under API keys. The webhook secret is the one on that same page, not the secret of a webhook endpoint.', 'ohnpay-for-woocommerce');
    }
}
