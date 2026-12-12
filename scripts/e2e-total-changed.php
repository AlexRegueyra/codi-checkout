<?php
// E2E against the local backend (backend/local_server.py on :8787):
// the store edits an order after its QR was created, who can cancel, and the key when the backend URL changes.
// Run: docker compose run --rm -v "$PWD/scripts:/scripts" --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp eval-file /scripts/e2e-total-changed.php
$opt = 'woocommerce_codi_settings';
$saved = get_option($opt);
$saved_key = get_option('codi_checkout_store_key');
$local = array_merge($saved, ['backend_url' => 'http://host.docker.internal:8787', 'store_key' => 'dev-store-key']);
update_option($opt, $local);
WC()->payment_gateways()->init();
$g = WC()->payment_gateways()->payment_gateways()['codi'];
$sim = fn($q) => wp_remote_post('http://host.docker.internal:8787/simulate/pay/' . $q);
$ok = fn($label, $cond) => print(($cond ? "✓ " : "✗ ") . "$label\n");
$orders = [];
$new = function () use (&$orders, $g) {
    $o = wc_create_order();
    $o->add_product(wc_get_product(wc_get_product_id_by_sku('demo-pizza')), 1);
    $o->set_billing_email('total@ejemplo.com'); $o->set_payment_method('codi'); $o->calculate_totals(); $o->save();
    $g->process_payment($o->get_id());
    $orders[] = $o->get_id();
    return wc_get_order($o->get_id());
};
$edit = function ($o, $total) { $o->set_total($total); $o->save(); return wc_get_order($o->get_id()); };
$page = function ($o) use ($g) { ob_start(); $g->thankyou_page($o->get_id()); return ob_get_clean(); };
try {
    $o = $new();
    $ok('pedido sin cambios: se ve el QR', str_contains($page($o), 'codi-qr'));
    $paid_total = (float) $o->get_total();
    $o = $edit($o, 500);
    $ok('total cambiado: ya no se ofrece el QR viejo', !str_contains($page($o), 'codi-qr'));
    $sim($o->get_meta('_codi_charge_id'));
    $ok('pagó el monto viejo: estado de revisión', $g->sync_order($o)['status'] === 'REVIEW');
    $o = wc_get_order($o->get_id());
    $ok('queda en espera, no pagado', $o->has_status('on-hold') && !$o->is_paid());
    $notes = count(wc_get_order_notes(['order_id' => $o->get_id()]));
    $g->sync_order($o);
    $ok('el aviso no se repite', count(wc_get_order_notes(['order_id' => $o->get_id()])) === $notes);
    $ok('el cliente ve la explicación', str_contains($page($o), 'codi-status') && !str_contains($page($o), 'codi-qr'));
    $o = $edit($o, $paid_total);
    $g->sync_order($o);
    $ok('la tienda ajusta el total: se completa solo', wc_get_order($o->get_id())->is_paid());

    $o = $edit($new(), 1);
    $sim($o->get_meta('_codi_charge_id')); $g->sync_order($o);
    $ok('total rebajado: se completa', wc_get_order($o->get_id())->is_paid());

    $o = $new();
    $can = fn($o) => $o->has_status(apply_filters('woocommerce_valid_order_statuses_for_cancel', ['pending', 'failed'], $o));
    $ok('otra persona no puede cancelar', !$can($o) && !str_contains($page($o), 'codi-cancel'));
    wp_set_current_user(1);
    $ok('la tienda sí puede', $can($o) && str_contains($page($o), 'codi-cancel'));
    wp_set_current_user(0);

    $same = get_option($opt);
    update_option($opt, array_merge($same, ['title' => 'Otro título', 'store_key' => '']));
    $ok('guardar otros ajustes conserva la llave', codi_checkout_store_key() === 'dev-store-key');
    update_option($opt, array_merge($same, ['backend_url' => 'http://otro-servidor.invalid', 'store_key' => '']));
    $ok('cambiar la dirección del backend borra la llave', codi_checkout_store_key() === '');
} finally {
    foreach ($orders as $id) { wc_get_order($id)->delete(true); }
    update_option($opt, $saved);
    update_option('codi_checkout_store_key', $saved_key, false);
}
