<?php

declare(strict_types=1);

namespace OhnPay\WooCommerce;

/** The payment method in WooCommerce's checkout and its settings page. */
final class Gateway extends \WC_Payment_Gateway
{
    /** The fields of keys typed by hand, by mode. */
    private const KEY_FIELDS = [
        'live_keys' => Settings::LIVE,
        'test_keys' => Settings::TEST,
    ];

    /** Where the OhnPay dashboard makes the webhook secret that signs a plugin's own payments. */
    private const WEBHOOK_SECRET_HEADING = 'Secret ของ webhookUrl ใน Order';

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
            'status' => [
                'type' => 'ohnpay_status',
            ],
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
            'checkout_style' => [
                'title' => __('Payment page', 'ohnpay-for-woocommerce'),
                'type' => 'select',
                'options' => [
                    Settings::REDIRECT => __('Redirect: the customer goes to the OhnPay page and comes back', 'ohnpay-for-woocommerce'),
                    Settings::MODAL => __('Modal: it opens over your shop', 'ohnpay-for-woocommerce'),
                    Settings::INLINE => __('Inline: it opens inside your shop\'s page', 'ohnpay-for-woocommerce'),
                ],
                'description' => __('Modal and Inline work on a connected site. With keys typed by hand, add this site to Allowed origins in the OhnPay dashboard first. Where they cannot open, the customer goes to the OhnPay page.', 'ohnpay-for-woocommerce'),
                'default' => Settings::REDIRECT,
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
                'description' => __('Customers do not see OhnPay in test mode, only people who manage this shop. Turn it off to take real payments.', 'ohnpay-for-woocommerce'),
                'default' => 'yes',
            ],
            'live_keys' => [
                'type' => 'ohnpay_keys',
            ],
            'test_keys' => [
                'type' => 'ohnpay_keys',
            ],
        ];
    }

    /**
     * Shown only when a payment can really start: keys of this site, baht, and an
     * amount the store takes; in test mode only to those who run the shop. When OhnPay cannot be asked it stays, because the
     * reason may be over by the time the customer pays.
     */
    public function is_available(): bool
    {
        $mode = Settings::mode();
        if (!parent::is_available() || !Settings::isOpenToVisitor() || !Credentials::canCall($mode) || get_woocommerce_currency() !== 'THB') {
            return false;
        }

        $check = Api::check($mode);
        $options = $check['options'];
        if ($options === null) {
            return !$check['isRefused'];
        }

        $total = (float) $this->get_order_total();

        return ($options['acceptingOrders'] ?? false) === true
            && ($options['payOptions'] ?? []) !== []
            && $total >= (float) $options['limits']['minTotalAmount']
            && $total <= (float) $options['limits']['maxTotalAmount'];
    }

    /** In test mode, tells the shop's own staff what they are looking at: nobody else sees it. */
    public function get_description(): string
    {
        $description = (string) parent::get_description();
        if (Settings::mode() === Settings::LIVE) {
            return $description;
        }

        return trim($description . ' ' . __('Test mode: no real money moves, and only people who manage this shop see this payment method.', 'ohnpay-for-woocommerce'));
    }

    /**
     * @param int $order_id
     *
     * @return array<string, string>
     */
    public function process_payment($order_id): array
    {
        try {
            $url = Checkout::start((int) $order_id);
        } catch (PaymentException $error) {
            // Both checkouts show the message of an exception thrown here.
            throw new \Exception(esc_html($error->getMessage()));
        }

        // A payment that is open is shown on the order's own payment page; a paid order is not paid there again.
        $order = wc_get_order($order_id);
        $isEmbedded = Settings::checkoutStyle() !== Settings::REDIRECT;
        if ($isEmbedded && $order instanceof \WC_Order && $url !== $order->get_checkout_order_received_url()) {
            $url = $order->get_checkout_payment_url(true);
        }

        return [
            'result' => 'success',
            'redirect' => $url,
        ];
    }

    /** Makes "Enable" in the list of payment methods open the settings until the mode in use has keys. */
    public function needs_setup(): bool
    {
        return !Credentials::canCall(Settings::mode());
    }

    /** Says why the method does not show, instead of leaving the shop to guess. */
    public function admin_options(): void
    {
        $mode = Settings::mode();
        $problem = null;

        if (get_woocommerce_currency() !== 'THB') {
            $problem = __('OhnPay takes Thai baht only. Change the shop\'s currency to THB to use it.', 'ohnpay-for-woocommerce');
        } elseif (!Credentials::canCall($mode)) {
            $problem = sprintf(
                /* translators: %s: Live or Sandbox */
                __('OhnPay does not show at checkout: "Test mode" below sets it to %s, which is not connected.', 'ohnpay-for-woocommerce'),
                Settings::label($mode)
            );
        } elseif (!Settings::isEnabled()) {
            $problem = __('OhnPay does not show at checkout yet. Tick "Show OhnPay at checkout" below and save.', 'ohnpay-for-woocommerce');
        }

        if ($problem !== null) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html($problem) . '</p></div>';
        }

        parent::admin_options();
    }

    public function process_admin_options(): bool
    {
        $saved = parent::process_admin_options();

        Api::forgetCheck(Settings::LIVE);
        Api::forgetCheck(Settings::TEST);

        $this->display_errors();

        return $saved;
    }

    /** The status panel, between the page's heading and its first field. */
    public function generate_ohnpay_status_html(): string
    {
        return '</table>' . Notice::takeHtml() . StatusPanel::html() . '<table class="form-table">';
    }

    /**
     * The fields for keys typed by hand, closed unless they are in use. They say
     * whether a key is saved, and never print it. A connected mode has none.
     *
     * @param string $key
     */
    public function generate_ohnpay_keys_html($key): string
    {
        $mode = self::KEY_FIELDS[$key];
        if (Credentials::isConnected($mode)) {
            return '';
        }

        $rows = '';
        foreach (self::keyTitles() as $name => $title) {
            $fieldKey = $this->get_field_key($mode . '_' . $name);
            $placeholder = Credentials::get($mode, $name) === '' ? '' : __('Saved. Type a new one to replace it.', 'ohnpay-for-woocommerce');
            $rows .= '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr($fieldKey) . '">' . esc_html($title) . '</label></th>'
                . '<td class="forminp"><input class="input-text regular-input" type="password" autocomplete="new-password" spellcheck="false" value=""'
                . ' name="' . esc_attr($fieldKey) . '" id="' . esc_attr($fieldKey) . '" placeholder="' . esc_attr($placeholder) . '"></td></tr>';
        }

        /* translators: %s: Live or Sandbox */
        $summary = sprintf(__('Set up %s by hand', 'ohnpay-for-woocommerce'), Settings::label($mode));
        $about = sprintf(
            /* translators: %s: a heading in the OhnPay dashboard, which is in Thai */
            __('Only if you cannot use the connect button. Copy the API key and secret key from the OhnPay dashboard, on its API key page. Create the webhook secret on its Webhook page, under "%s". It is not the secret of a webhook endpoint.', 'ohnpay-for-woocommerce'),
            self::WEBHOOK_SECRET_HEADING
        );

        return '</table><details class="ohnpay-manual"' . (Credentials::has($mode) ? ' open' : '') . '><summary>' . esc_html($summary) . '</summary>'
            . '<p>' . esc_html($about) . '</p>'
            . '<table class="form-table">' . $rows . '</table></details><table class="form-table">';
    }

    /**
     * Keep typed keys in `Credentials`; an empty field keeps the saved one. What
     * is returned goes into the gateway's own settings, so it is always empty.
     *
     * @param string $key
     */
    public function validate_ohnpay_keys_field($key): string
    {
        $mode = self::KEY_FIELDS[$key];
        if (Credentials::isConnected($mode)) {
            return '';
        }

        $posted = $this->get_post_data();
        $values = [];
        foreach (self::keyTitles() as $name => $title) {
            $value = $posted[$this->get_field_key($mode . '_' . $name)] ?? '';
            $value = is_string($value) ? trim(wp_unslash($value)) : '';
            if ($value === '') {
                continue;
            }

            $isValid = preg_match('/^[\x21-\x7e]{1,255}$/D', $value) === 1
                && ($name !== Credentials::API_KEY || strpos($value, $mode . '_') === 0);
            if ($isValid) {
                $values[$name] = $value;
                continue;
            }

            $this->add_error(sprintf(
                /* translators: 1: field name, 2: live_ or test_ */
                __('%1$s was not saved: it does not look like a key of this mode (%2$s).', 'ohnpay-for-woocommerce'),
                $title,
                $mode . '_…'
            ));
        }

        if ($values !== []) {
            Credentials::paste($mode, $values);
        }

        return '';
    }

    /** @return array<string, string> Field titles, by name in `Credentials`. */
    private static function keyTitles(): array
    {
        return [
            Credentials::API_KEY => __('API key', 'ohnpay-for-woocommerce'),
            Credentials::SECRET_KEY => __('Secret key', 'ohnpay-for-woocommerce'),
            Credentials::WEBHOOK_SECRET => __('Webhook secret', 'ohnpay-for-woocommerce'),
        ];
    }
}
