<?php
// Runs when the plugin is deleted (not when it is deactivated): remove the settings and the store key.
// Orders keep their CoDi notes, they are part of the store's records.

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function codi_checkout_uninstall_site()
{
    delete_option('codi_checkout_store_key');
    delete_option('woocommerce_codi_settings');
    wp_clear_scheduled_hook('codi_checkout_sweep');
}

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $codi_checkout_site) {
        switch_to_blog($codi_checkout_site);
        codi_checkout_uninstall_site();
        restore_current_blog();
    }
} else {
    codi_checkout_uninstall_site();
}
