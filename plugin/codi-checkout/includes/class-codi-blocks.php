<?php

if (!defined('ABSPATH')) {
    exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/** Makes the CoDi gateway available in the block-based (default) WooCommerce checkout. */
final class CoDi_Blocks_Integration extends AbstractPaymentMethodType
{
    protected $name = 'codi';

    public function initialize()
    {
        $this->settings = get_option('woocommerce_codi_settings', []);
    }

    public function is_active()
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways['codi']) && $gateways['codi']->is_available();
    }

    public function get_payment_method_script_handles()
    {
        wp_register_script(
            'codi-checkout-blocks',
            CODI_CHECKOUT_URL . 'assets/codi-blocks.js',
            ['wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities', 'wp-i18n'],
            CODI_CHECKOUT_VERSION,
            true
        );
        wp_set_script_translations('codi-checkout-blocks', 'codi-checkout', plugin_dir_path(__DIR__) . 'languages');
        return ['codi-checkout-blocks'];
    }

    public function get_payment_method_data()
    {
        return [
            'title' => $this->settings['title'] ?? __('Pay with CoDi', 'codi-checkout'),
            'description' => $this->settings['description'] ?? '',
            'supports' => ['products'],
        ];
    }
}
