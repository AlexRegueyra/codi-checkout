<?php
/**
 * Demo store only (not part of the plugin): a short checkout — email and name — since the
 * demo sells digital goods and pickup items. Real stores keep their own address settings.
 */
add_filter('woocommerce_get_country_locale', function ($locale) {
    foreach (['address_1', 'address_2', 'city', 'state', 'postcode', 'company'] as $field) {
        $locale['MX'][$field] = ['required' => false, 'hidden' => true];
    }
    return $locale;
});
add_filter('woocommerce_billing_fields', function ($fields) {
    foreach (['billing_address_1', 'billing_address_2', 'billing_city', 'billing_state', 'billing_postcode', 'billing_company'] as $f) {
        unset($fields[$f]);
    }
    return $fields;
});
