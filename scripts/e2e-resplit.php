<?php
// E2E against the local backend (backend/local_server.py on :8787):
// split, split again, an OLD QR gets paid, then the current shares → order paid + refund flagged.
// Run: docker compose run --rm -v "$PWD/scripts:/scripts" --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp eval-file /scripts/e2e-resplit.php
$opt = 'woocommerce_codi_settings';
$saved = get_option($opt);
$saved_key = get_option('codi_checkout_store_key');
update_option($opt, array_merge($saved, ['backend_url' => 'http://host.docker.internal:8787', 'store_key' => 'dev-store-key']));
WC()->payment_gateways()->init();
$g = WC()->payment_gateways()->payment_gateways()['codi'];
$sim = fn($q) => json_decode(wp_remote_retrieve_body(wp_remote_post('http://host.docker.internal:8787/simulate/pay/' . $q)), true);
$ok = fn($label, $cond) => print(($cond ? "✓ " : "✗ ") . "$label\n");
try {
    $o = wc_create_order();
    $o->add_product(wc_get_product(wc_get_product_id_by_sku('demo-pizza')), 1);
    $o->set_billing_email('resplit@ejemplo.com'); $o->set_payment_method('codi'); $o->calculate_totals(); $o->save();
    $g->process_payment($o->get_id());
    $o = wc_get_order($o->get_id()); $cid = $o->get_meta('_codi_charge_id');

    $old = $g->split_order($o, 2, []);
    $new = $g->split_order(wc_get_order($o->get_id()), 2, []);
    $ok('rehacer el reparto mientras nadie paga', $old[0]['qrRef'] !== $new[0]['qrRef']);
    ob_start(); $g->thankyou_page($o->get_id()); $html = ob_get_clean();
    $ok('la página ofrece "Rehacer el reparto"', str_contains($html, 'codi-resplit-warning'));

    $sim("$cid?ref=" . $old[0]['qrRef'] . "&amount=1");        // someone pays the OLD QR
    try { $g->split_order(wc_get_order($o->get_id()), 3, []); $ok('ya no se puede rehacer tras un pago', false); }
    catch (Exception $e) { $ok('ya no se puede rehacer tras un pago: "' . $e->getMessage() . '"', true); }

    $sim("$cid?part=1"); $sim("$cid?part=2");                   // both current shares paid
    $g->sync_order(wc_get_order($o->get_id()));
    $o = wc_get_order($o->get_id());
    $c = $g->fetch_charge($o);
    $ok("pedido pagado ({$o->get_status()})", $o->is_paid());
    $ok("sobrepago detectado: \${$c['overpaid']}", (float) $c['overpaid'] === 1.0);
    $notes = implode("\n", array_map(fn($n) => $n->content, wc_get_order_notes(['order_id' => $o->get_id()])));
    $ok('nota de devolución en el pedido', str_contains($notes, 'CLABE 002180000000000000 (Banamex)'));
    ob_start(); codi_checkout_order_box($o); $box = ob_get_clean();
    $ok('recuadro CoDi muestra la devolución', str_contains($box, 'CLABE 002180000000000000'));
    $g->sync_order($o, true);
    $ok('la nota no se repite', substr_count(implode("\n", array_map(fn($n) => $n->content, wc_get_order_notes(['order_id' => $o->get_id()]))), 'CLABE') === 1);
    echo "pedido #{$o->get_id()}\n";
} finally {
    update_option($opt, $saved);
    update_option('codi_checkout_store_key', $saved_key, false);
}
