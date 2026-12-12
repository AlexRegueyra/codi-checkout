<?php
// E2E against the local backend: split with a phone + a QR, the phone pays, codes expire,
// "new QR codes for who hasn't paid" → only person 2 gets a new QR → paying it completes the order.
$opt = 'woocommerce_codi_settings';
$saved = get_option($opt);
$saved_key = get_option('codi_checkout_store_key');
update_option($opt, array_merge($saved, ['backend_url' => 'http://host.docker.internal:8787', 'store_key' => 'dev-store-key']));
WC()->payment_gateways()->init();
$g = WC()->payment_gateways()->payment_gateways()['codi'];
$sim = fn($q) => json_decode(wp_remote_retrieve_body(wp_remote_post('http://host.docker.internal:8787/simulate/' . $q)), true);
$ok = fn($label, $cond) => print(($cond ? "✓ " : "✗ ") . "$label\n");
try {
    $o = wc_create_order();
    $o->add_product(wc_get_product(wc_get_product_id_by_sku('demo-pizza')), 1);
    $o->set_billing_email('renew@ejemplo.com'); $o->set_payment_method('codi'); $o->calculate_totals(); $o->save();
    $g->process_payment($o->get_id());
    $o = wc_get_order($o->get_id()); $cid = $o->get_meta('_codi_charge_id');
    $parts = $g->split_order($o, 2, ['5512345678', '']);
    $sim("pay/$cid?part=1");
    try { $g->renew_charge(wc_get_order($o->get_id())); $ok('no renueva si sigue vigente', false); }
    catch (Exception $e) { $ok('no renueva si sigue vigente', true); }
    $sim("expire/$cid");
    $o = wc_get_order($o->get_id()); $o->update_meta_data('_codi_expires_at', time() - 1); $o->save();
    $g->renew_charge($o);
    $o = wc_get_order($o->get_id()); $new = $o->get_meta('_codi_parts');
    $ok('persona 1 (ya pagó) intacta', $new[0]['kind'] === 'push' && $new[0]['pushRef'] === $parts[0]['pushRef']);
    $ok('persona 2 con QR nuevo', $new[1]['qrRef'] !== $parts[1]['qrRef']);
    $ok('vigencia renovada', (int) $o->get_meta('_codi_expires_at') > time());
    $sim("pay/$cid?part=2");
    $g->sync_order(wc_get_order($o->get_id()));
    $o = wc_get_order($o->get_id());
    $ok("pedido pagado ({$o->get_status()}) sin sobrepago", $o->is_paid() && (float) $g->fetch_charge($o)['overpaid'] === 0.0);
} finally {
    update_option($opt, $saved);
    update_option('codi_checkout_store_key', $saved_key, false);
}
