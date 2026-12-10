<?php
/**
 * Demo store only (not part of the plugin): the jury signs in as a shop manager and can look
 * at everything, but nothing that would break the demo for the next person can be changed:
 * store settings (payment gateway, currency…) and the products. Administrators are not affected.
 */

function codi_demo_locked(): bool
{
    return is_user_logged_in() && !current_user_can('manage_options');
}

// Settings that would stop the demo from charging: keep the stored value whatever the source
// (settings page, gateway on/off toggle, REST API).
foreach (['woocommerce_codi_settings', 'woocommerce_currency'] as $option) {
    add_filter("pre_update_option_{$option}", function ($value, $old) {
        return codi_demo_locked() ? $old : $value;
    }, 10, 2);
}

// WooCommerce → Ajustes: read-only for the jury.
add_action('admin_init', function () {
    if (codi_demo_locked() && ($_GET['page'] ?? '') === 'wc-settings' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        wp_safe_redirect(add_query_arg('codi_demo_locked', 1, wp_unslash($_SERVER['REQUEST_URI'])));
        exit;
    }
});
add_action('admin_notices', function () {
    if (!codi_demo_locked() || ($_GET['page'] ?? '') !== 'wc-settings') {
        return;
    }
    $saved = !empty($_GET['codi_demo_locked']);
    printf(
        '<div class="notice notice-%s"><p><strong>%s</strong> %s</p></div>',
        $saved ? 'warning' : 'info',
        esc_html__('Demo del hackatón:', 'codi-checkout'),
        esc_html($saved
            ? 'no se guardaron los cambios. Los ajustes son de solo lectura para que la demo siga funcionando para todo el jurado. "Probar conexión" sí funciona.'
            : 'puedes ver todos los ajustes y usar "Probar conexión", pero no se pueden guardar cambios, para que la demo siga funcionando para todo el jurado.')
    );
});
add_filter('woocommerce_settings_api_form_fields_codi', function ($fields) {
    if (!codi_demo_locked()) {
        return $fields;
    }
    foreach ($fields as $key => $field) {
        if (($field['type'] ?? '') !== 'title' && $key !== 'test_connection') {
            $fields[$key]['disabled'] = true;
        }
    }
    return $fields;
});

// Products: the jury sees the list, but can't edit, trash or delete them (the WordPress way:
// the capability is denied, so the screens hide those actions).
add_filter('map_meta_cap', function ($caps, $cap, $user_id, $args) {
    if (in_array($cap, ['edit_post', 'delete_post'], true) && !empty($args[0])
        && get_post_type($args[0]) === 'product' && !user_can($user_id, 'manage_options')) {
        return ['do_not_allow'];
    }
    return $caps;
}, 10, 4);

// The demo's mailbox (/correos/) is public so the jury can see the emails: say so at checkout.
$codi_demo_mail_notice = function () {
    return '<div class="wc-block-components-notice-banner is-info" role="note" style="margin-bottom:1.5em">'
        . '<div class="wc-block-components-notice-banner__content"><strong>Demo pública:</strong> '
        . 'usa un correo inventado (por ejemplo, ana@ejemplo.com). Los correos de esta tienda se pueden ver en '
        . '<a href="' . esc_url(home_url('/correos/')) . '" target="_blank" rel="noopener">/correos/</a>.</div></div>';
};
add_filter('render_block_woocommerce/checkout', function ($html) use ($codi_demo_mail_notice) {
    return $codi_demo_mail_notice() . $html;
});
add_action('woocommerce_before_checkout_form', function () use ($codi_demo_mail_notice) {
    echo $codi_demo_mail_notice(); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup, URL escaped
}, 5);

// Basic hardening for a public site: no XML-RPC (password guessing), and visitors can't list
// the site's users (REST API, ?author=N, sitemap).
add_filter('xmlrpc_enabled', '__return_false');
add_filter('rest_endpoints', function ($endpoints) {
    if (!is_user_logged_in()) {
        foreach (array_keys($endpoints) as $route) {
            if (str_starts_with($route, '/wp/v2/users')) {
                unset($endpoints[$route]);
            }
        }
    }
    return $endpoints;
});
add_action('template_redirect', function () {
    if (is_author() && !is_user_logged_in()) {
        wp_safe_redirect(home_url('/'), 301);
        exit;
    }
});
add_filter('wp_sitemaps_add_provider', fn($provider, $name) => $name === 'users' ? false : $provider, 10, 2);
