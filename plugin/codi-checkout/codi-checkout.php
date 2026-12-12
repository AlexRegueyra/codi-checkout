<?php
/**
 * Plugin Name: CoDi Checkout for WooCommerce
 * Description: Accept CoDi payments (Banco de México QR and push) through the Pey API, with no card fees. Includes split payments.
 * Version: 0.6.3
 * Requires at least: 6.4
 * Requires PHP: 8.0
 * License: MIT
 * Domain Path: /languages
 * Requires Plugins: woocommerce
 * Text Domain: codi-checkout
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CODI_CHECKOUT_URL', plugin_dir_url(__FILE__));
define('CODI_CHECKOUT_VERSION', '0.6.3');

add_action('init', function () {
    // Bundled translations (the plugin is not hosted on WordPress.org, so WordPress won't fetch them).
    // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound
    load_plugin_textdomain('codi-checkout', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

add_action('plugins_loaded', function () {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    require_once __DIR__ . '/includes/class-wc-gateway-codi.php';

    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_CoDi';
        return $gateways;
    });
});

// Block-based checkout (the WooCommerce default since 8.3).
add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType')) {
        return;
    }
    require_once __DIR__ . '/includes/class-codi-blocks.php';
    add_action('woocommerce_blocks_payment_method_type_registration', function ($registry) {
        $registry->register(new CoDi_Blocks_Integration());
    });
});

// Declare compatibility with block checkout and HPOS order storage.
add_action('before_woocommerce_init', function () {
    if (class_exists('Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

/**
 * Exception messages are escaped when thrown (they may carry backend text); this returns the plain
 * text for JSON responses, which the page renders with textContent.
 */
function codi_checkout_error_text(Exception $e): string
{
    return wp_specialchars_decode($e->getMessage(), ENT_QUOTES);
}

/**
 * The store key authorizes charges, so it lives in its own option: WooCommerce prints gateway
 * settings in the settings page and returns them from its REST API to any shop manager.
 */
function codi_checkout_store_key(): string
{
    $key = (string) get_option('codi_checkout_store_key', '');
    if ($key === '') { // saved by a version before 0.6.2 and not moved yet
        $settings = get_option('woocommerce_codi_settings', []);
        $key = (string) ($settings['store_key'] ?? '');
    }
    return $key;
}

// However the settings are saved (form, REST API, WP-CLI), take the key out. Empty means "keep it".
// Late priority: filters that reject the change run first.
// The key belongs to one backend: pointing the store somewhere else forgets it, so it can't be sent to
// another server by changing only the address.
add_filter('pre_update_option_woocommerce_codi_settings', function ($settings, $old = []) {
    if (!is_array($settings)) {
        return $settings;
    }
    $url = fn($s) => untrailingslashit(trim((string) (is_array($s) ? ($s['backend_url'] ?? '') : '')));
    if (!empty($settings['store_key'])) {
        update_option('codi_checkout_store_key', trim((string) $settings['store_key']), false);
        $settings['store_key'] = '';
    } elseif ($url($settings) !== $url($old)) {
        delete_option('codi_checkout_store_key');
    }
    return $settings;
}, 99, 2);

// Upgrade from versions that kept the key inside the settings.
add_action('init', function () {
    $settings = get_option('woocommerce_codi_settings', []);
    if (!empty($settings['store_key'])) {
        update_option('woocommerce_codi_settings', $settings);
    }
});

// Status polling from the thank-you page (works for guests too).
// phpcs:disable WordPress.Security.NonceVerification -- public endpoint for the customer's payment page
// (guests included, and pages that stay open for a long time); access is authorized by the order key, as
// WooCommerce does on its own order-received page.
add_action('wp_ajax_codi_status', 'codi_checkout_ajax_status');
add_action('wp_ajax_nopriv_codi_status', 'codi_checkout_ajax_status');

function codi_checkout_ajax_status()
{
    $order_id = absint($_GET['order_id'] ?? 0);
    $key = sanitize_text_field(wp_unslash($_GET['key'] ?? ''));
    $order = wc_get_order($order_id);
    if (!$order || !hash_equals($order->get_order_key(), $key)) {
        wp_send_json_error(['message' => __('Invalid order.', 'codi-checkout')], 403);
    }
    $gateways = WC()->payment_gateways()->payment_gateways();
    $gateway = $gateways['codi'] ?? null;
    if (!$gateway) {
        wp_send_json_error(['message' => __('Payment method unavailable.', 'codi-checkout')], 500);
    }
    wp_send_json_success($gateway->sync_order($order));
}

// "Pagar entre varios": split the pending order into N parts.
add_action('wp_ajax_codi_split', 'codi_checkout_ajax_split');
add_action('wp_ajax_nopriv_codi_split', 'codi_checkout_ajax_split');

function codi_checkout_ajax_split()
{
    $order_id = absint($_POST['order_id'] ?? 0);
    $key = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
    $order = wc_get_order($order_id);
    if (!$order || !hash_equals($order->get_order_key(), $key)) {
        wp_send_json_error(['message' => __('Invalid order.', 'codi-checkout')], 403);
    }
    $parts = absint($_POST['parts'] ?? 0);
    $phones = array_map(
        fn($p) => preg_replace('/\D/', '', sanitize_text_field($p)),
        (array) wp_unslash($_POST['phones'] ?? []) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each item is sanitized above
    );
    $gateway = WC()->payment_gateways()->payment_gateways()['codi'] ?? null;
    try {
        $gateway->split_order($order, $parts, $phones);
    } catch (Exception $e) {
        wp_send_json_error(['message' => codi_checkout_error_text($e)], 400);
    }
    wp_send_json_success();
}

// Renew an expired QR on the same order.
add_action('wp_ajax_codi_renew', 'codi_checkout_ajax_renew');
add_action('wp_ajax_nopriv_codi_renew', 'codi_checkout_ajax_renew');

function codi_checkout_ajax_renew()
{
    $order_id = absint($_POST['order_id'] ?? 0);
    $key = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
    $order = wc_get_order($order_id);
    if (!$order || !hash_equals($order->get_order_key(), $key)) {
        wp_send_json_error(['message' => __('Invalid order.', 'codi-checkout')], 403);
    }
    $gateway = WC()->payment_gateways()->payment_gateways()['codi'] ?? null;
    try {
        $gateway->renew_charge($order);
    } catch (Exception $e) {
        wp_send_json_error(['message' => codi_checkout_error_text($e)], 400);
    }
    wp_send_json_success();
}
// phpcs:enable WordPress.Security.NonceVerification

// Background sweep: confirms paid orders even if the customer closed the page.
add_filter('cron_schedules', function ($schedules) {
    $schedules['codi_every_2_min'] = ['interval' => 120, 'display' => 'Every 2 minutes (CoDi)'];
    return $schedules;
});

add_action('init', function () {
    if (!wp_next_scheduled('codi_checkout_sweep')) {
        wp_schedule_event(time() + 60, 'codi_every_2_min', 'codi_checkout_sweep');
    }
});

register_deactivation_hook(__FILE__, function () {
    wp_clear_scheduled_hook('codi_checkout_sweep');
});

add_action('codi_checkout_sweep', 'codi_checkout_sweep');

function codi_checkout_sweep()
{
    if (!function_exists('wc_get_orders')) {
        return;
    }
    $gateway = WC()->payment_gateways()->payment_gateways()['codi'] ?? null;
    if (!$gateway) {
        return;
    }
    $orders = wc_get_orders([
        'status' => ['pending', 'on-hold'],
        'payment_method' => 'codi',
        'date_created' => '>' . (time() - DAY_IN_SECONDS),
        'limit' => 25,
    ]);
    // Recently cancelled orders too: a bank can still accept a QR scanned just before cancelling.
    $orders = array_merge($orders, wc_get_orders([
        'status' => ['cancelled'],
        'payment_method' => 'codi',
        'date_modified' => '>' . (time() - 2 * HOUR_IN_SECONDS),
        'limit' => 25,
    ]));
    foreach ($orders as $order) {
        $gateway->sync_order($order);
    }
    // Recently paid orders: an old QR or request can still be paid until it expires (max 1 h);
    // that money must be flagged for refund.
    foreach (wc_get_orders([
        'status' => ['processing', 'completed'],
        'payment_method' => 'codi',
        'date_paid' => '>' . (time() - 2 * HOUR_IN_SECONDS),
        'limit' => 25,
    ]) as $order) {
        $gateway->sync_order($order, true);
    }
}

/** "$1.00 to CLABE 002180000000003699 (Banamex), tracking key …" for a refund record. */
function codi_checkout_refund_line($r)
{
    $banks = [
        '40002' => 'Banamex', '40012' => 'BBVA', '40014' => 'Santander', '40021' => 'HSBC',
        '40030' => 'BanBajío', '40036' => 'Inbursa', '40044' => 'Scotiabank', '40058' => 'Banregio',
        '40072' => 'Banorte', '40127' => 'Banco Azteca', '40137' => 'BanCoppel', '40167' => 'Hey Banco',
        '90638' => 'Nu', '90646' => 'STP', '90722' => 'Mercado Pago',
    ];
    $bank = $banks[$r['bankCode'] ?? ''] ?? ($r['bankCode'] ?? '');
    /* translators: 1: amount, 2: CLABE, 3: bank name */
    $line = sprintf(__('$%1$s MXN to CLABE %2$s (%3$s)', 'codi-checkout'), number_format((float) $r['amount'], 2),
        $r['clabe'] ?: '—', $bank ?: '?');
    if (!empty($r['trackingKey'])) {
        /* translators: %s: SPEI tracking key of the original payment */
        $line .= ' · ' . sprintf(__('original payment tracking key %s', 'codi-checkout'), $r['trackingKey']);
    }
    return $line;
}

// The payment page link (it carries the secret order key) must keep working while the order is
// unpaid: it's what we email to the customer and what friends open to pay their share. WooCommerce
// would otherwise ask for the billing email once the visit isn't in the buyer's session.
// Whoever is not the buyer only gets the payment itself: see codi_checkout_hide_buyer_data().
add_filter('woocommerce_order_email_verification_required', function ($required, $order = null, $context = '') {
    if ($context === 'order-received' && $order instanceof WC_Order
        && $order->get_payment_method() === 'codi' && $order->has_status('pending')) {
        return false;
    }
    return $required;
}, 10, 3);

// WooCommerce shows the full order to anyone with the link for 10 minutes after the purchase. These
// links are meant to be shared, so for other visitors that grace period doesn't apply.
add_filter('woocommerce_order_email_verification_grace_period', function ($seconds, $order = null) {
    return $order instanceof WC_Order && $order->get_payment_method() === 'codi' && !codi_checkout_viewer_is_buyer($order)
        ? 0 : $seconds;
}, 10, 2);

/** The buyer: their account, the browser session that placed the order, or the store's staff. */
function codi_checkout_viewer_is_buyer(WC_Order $order): bool
{
    if (current_user_can('read_private_shop_orders')) {
        return true;
    }
    if ($order->get_customer_id()) {
        return $order->get_customer_id() === get_current_user_id();
    }
    $customer = WC()->session ? WC()->session->get('customer') : null;
    $email = (string) ($customer['email'] ?? '');
    return $email !== '' && strcasecmp($email, $order->get_billing_email('edit')) === 0;
}

// On the payment page of someone else's order, blank the buyer's personal data at the source, so it
// doesn't depend on the theme or on which checkout templates the store uses.
add_action('template_redirect', function () {
    if (!function_exists('is_order_received_page') || !is_order_received_page()) {
        return;
    }
    $order = wc_get_order(absint(get_query_var('order-received')));
    if ($order instanceof WC_Order && $order->get_payment_method() === 'codi' && !codi_checkout_viewer_is_buyer($order)
        && $order->has_status('pending')) {
        codi_checkout_hide_buyer_data($order->get_id());
    }
});

function codi_checkout_hide_buyer_data(int $order_id): void
{
    $blank = fn($value, $order) => $order->get_id() === $order_id ? '' : $value;
    foreach (['billing', 'shipping'] as $type) {
        foreach (['first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country', 'email', 'phone'] as $prop) {
            add_filter("woocommerce_order_get_{$type}_{$prop}", $blank, 99, 2);
        }
        add_filter("woocommerce_order_get_formatted_{$type}_address",
            fn($address, $raw, $order) => $order->get_id() === $order_id ? '' : $address, 99, 3);
    }
    add_filter('woocommerce_order_get_customer_note', $blank, 99, 2);
    add_filter('woocommerce_get_order_address',
        fn($address, $type, $order) => $order->get_id() === $order_id ? array_map(fn() => '', $address) : $address, 99, 3);
    // Their (now empty) sections, and the form to create an account with the buyer's email.
    add_filter('render_block', fn($html, $block) => preg_match(
        '~^woocommerce/order-confirmation-(billing|shipping|additional-fields|create-account)~', (string) ($block['blockName'] ?? '')
    ) ? '' : $html, 99, 2);
}

// "You have a pending payment" bar on every store page, so a customer who left the payment page
// can get back to it. The payment page stores "<order id>.<order key>" in a cookie (codi.js).
// The page itself is the same for everyone (it may be in a page cache): each browser asks for its own
// pending payment, and nothing about the order is written in the HTML.
add_action('wp_ajax_codi_pending', 'codi_checkout_ajax_pending');
add_action('wp_ajax_nopriv_codi_pending', 'codi_checkout_ajax_pending');

function codi_checkout_ajax_pending()
{
    // phpcs:disable WordPress.Security.NonceVerification -- read-only, authorized by the order key; a nonce would expire in cached pages
    $order = wc_get_order(absint($_POST['order_id'] ?? 0));
    $key = sanitize_text_field(wp_unslash($_POST['key'] ?? ''));
    // phpcs:enable WordPress.Security.NonceVerification
    if (!$order instanceof WC_Order || !hash_equals($order->get_order_key(), $key)
        || $order->get_payment_method() !== 'codi' || !$order->has_status('pending')) {
        wp_send_json_error(null, 404);
    }
    wp_send_json_success([
        /* translators: %s: order number */
        'text' => sprintf(__('You have a pending CoDi payment for order #%s', 'codi-checkout'), $order->get_order_number()),
        'url' => $order->get_checkout_order_received_url(),
    ]);
}

add_action('wp_footer', function () {
    if (!function_exists('is_order_received_page') || is_order_received_page()) {
        return;
    }
    ?>
    <div id="codi-pending-bar" role="status" hidden style="position:fixed;left:50%;bottom:16px;transform:translateX(-50%);z-index:99999;gap:12px;align-items:center;max-width:calc(100% - 24px);background:#111;color:#fff;padding:10px 12px 10px 16px;border-radius:999px;box-shadow:0 6px 24px rgba(0,0,0,.25);font-size:15px">
        <span></span>
        <a href="#" style="background:#fff;color:#111;padding:6px 14px;border-radius:999px;font-weight:600;text-decoration:none;white-space:nowrap"><?php esc_html_e('Go to my payment', 'codi-checkout'); ?></a>
    </div>
    <script>
    (function () {
        var m = document.cookie.match(/(?:^|; )codi_pending=(\d+)\.([^;]+)/);
        if (!m) return;
        fetch(<?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>, { method: 'POST', credentials: 'same-origin',
            body: new URLSearchParams({ action: 'codi_pending', order_id: m[1], key: m[2] }) })
            .then(function (r) {
                if (r.status === 404) document.cookie = 'codi_pending=; path=/; max-age=0; SameSite=Lax';
                return r.json();
            })
            .then(function (r) {
                if (!r.success) return;
                var bar = document.getElementById('codi-pending-bar');
                bar.querySelector('span').textContent = '⏳ ' + r.data.text;
                bar.querySelector('a').href = r.data.url;
                bar.hidden = false;
                bar.style.display = 'flex';
            })
            .catch(function () {});
    })();
    </script>
    <?php
});

// Only the buyer can cancel, and never an order that already received part of its payment.
add_filter('woocommerce_valid_order_statuses_for_cancel', function ($statuses, $order = null) {
    if (!$order || $order->get_payment_method() !== 'codi' || !($gateway = codi_checkout_gateway())) {
        return $statuses;
    }
    if (!codi_checkout_viewer_is_buyer($order)) {
        return []; // friends with the shared link can pay, not cancel
    }
    try {
        $charge = $gateway->fetch_charge($order);
    } catch (Exception $e) {
        return []; // can't verify: don't cancel
    }
    return ($charge && ((float) $charge['paidTotal'] > 0 || $charge['status'] !== 'PENDING')) ? [] : $statuses;
}, 10, 2);

// ---------------------------------------------------------------- admin

function codi_checkout_gateway()
{
    if (!function_exists('WC') || !WC()->payment_gateways()) {
        return null;
    }
    return WC()->payment_gateways()->payment_gateways()['codi'] ?? null;
}

function codi_checkout_settings_url()
{
    return admin_url('admin.php?page=wc-settings&tab=checkout&section=codi');
}

// "Settings" link in the plugins list.
add_filter('plugin_action_links_' . plugin_basename(__FILE__), function ($links) {
    array_unshift($links, '<a href="' . esc_url(codi_checkout_settings_url()) . '">' . esc_html__('Settings', 'codi-checkout') . '</a>');
    return $links;
});

// Nudge until the gateway is configured.
add_action('admin_notices', function () {
    if (!current_user_can('manage_woocommerce') || !($gw = codi_checkout_gateway())) {
        return;
    }
    if (sanitize_key(wp_unslash($_GET['section'] ?? '')) === 'codi') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of the current admin screen
        return;
    }
    $missing = !$gw->get_option('backend_url') || codi_checkout_store_key() === '';
    $currency = function_exists('get_woocommerce_currency') && get_woocommerce_currency() !== 'MXN';
    if (!$missing && !$currency) {
        return;
    }
    echo '<div class="notice notice-warning"><p><strong>CoDi Checkout:</strong> ';
    if ($missing) {
        printf(
            /* translators: %s: settings link */
            esc_html__('Almost ready. Add your backend URL and store key in %s to start accepting CoDi.', 'codi-checkout'),
            '<a href="' . esc_url(codi_checkout_settings_url()) . '">' . esc_html__('the settings', 'codi-checkout') . '</a>'
        );
    } else {
        esc_html_e('CoDi only works with the store currency set to Mexican peso (MXN).', 'codi-checkout');
    }
    echo '</p></div>';
});

add_action('wp_ajax_codi_test_connection', function () {
    check_ajax_referer('codi_test');
    if (!current_user_can('manage_woocommerce')) {
        wp_send_json_error(['message' => __('Not allowed.', 'codi-checkout')], 403);
    }
    $gw = codi_checkout_gateway();
    [$ok, $message] = $gw ? $gw->test_connection() : [false, __('Payment method unavailable.', 'codi-checkout')];
    $ok ? wp_send_json_success(['message' => $message]) : wp_send_json_error(['message' => $message]);
});

// CoDi status box on the order edit screen (classic and HPOS).
add_action('add_meta_boxes', function () {
    $screen = class_exists('\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController')
        && wc_get_container()->get(\Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class)->custom_orders_table_usage_is_enabled()
        ? wc_get_page_screen_id('shop-order') : 'shop_order';
    add_meta_box('codi-checkout-status', 'CoDi', 'codi_checkout_order_box', $screen, 'side', 'high');
});

function codi_checkout_order_box($post_or_order)
{
    $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
    if (!$order || $order->get_payment_method() !== 'codi') {
        echo '<p>' . esc_html__('This order was not paid with CoDi.', 'codi-checkout') . '</p>';
        return;
    }
    try {
        $c = codi_checkout_gateway()->fetch_charge($order);
    } catch (Exception $e) {
        echo '<p>' . esc_html(codi_checkout_error_text($e)) . '</p>';
        return;
    }
    if (!$c) {
        echo '<p>' . esc_html__('No CoDi charge yet.', 'codi-checkout') . '</p>';
        return;
    }
    $labels = [
        'PENDING' => __('Waiting for payment', 'codi-checkout'),
        'PARTIAL' => __('Partially paid', 'codi-checkout'),
        'PAID' => __('Paid', 'codi-checkout'),
    ];
    echo '<p><strong>' . esc_html($labels[$c['status']] ?? $c['status']) . '</strong><br>';
    /* translators: 1: amount received, 2: order total (both formatted, e.g. "$1.00"). */
    printf(esc_html__('%1$s of %2$s MXN received', 'codi-checkout'), '$' . esc_html(number_format((float) $c['paidTotal'], 2)), '$' . esc_html(number_format((float) $c['amount'], 2)));
    echo '</p>';
    if (!empty($c['parts'])) {
        echo '<ul>';
        foreach ($c['parts'] as $p) {
            printf('<li>%s — $%s %s</li>',
                /* translators: %d: person number in a split bill. */
                esc_html(sprintf(__('Person %d', 'codi-checkout'), $p['part'])),
                esc_html(number_format((float) $p['amount'], 2)),
                !empty($p['paid']) ? '✓' : '…');
        }
        echo '</ul>';
    }
    if (!empty($c['refunds'])) {
        echo '<div style="background:#fcf0f1;border-left:4px solid #d63638;padding:6px 8px;margin:8px 0">';
        echo '<strong>' . esc_html__('Refund needed', 'codi-checkout') . '</strong>';
        echo '<p style="margin:4px 0">' . esc_html__('This order received more than its total. Send back by SPEI from your bank:', 'codi-checkout') . '</p><ul style="margin:0">';
        foreach ($c['refunds'] as $r) {
            echo '<li>' . esc_html(codi_checkout_refund_line($r)) . '</li>';
        }
        echo '</ul></div>';
    }
    foreach ($c['transactions'] as $t) {
        echo '<p style="font-size:11px;color:#646970">tx ' . esc_html($t['transactionId']) . '</p>';
    }
}
