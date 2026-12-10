<?php
// E2E against the local backend: order -> charge -> split -> (payments simulated outside) -> sync.
$step = $args[0] ?? 'create';
$gw = WC()->payment_gateways()->payment_gateways()['codi'];

if ($step === 'create') {
    $product = wc_get_product(13);
    $product->set_regular_price('100'); $product->set_price('100'); $product->save();
    $order = wc_create_order();
    $order->add_product($product, 1);
    $order->set_payment_method($gw);
    $order->calculate_totals();
    $order->save();
    $r = $gw->process_payment($order->get_id());
    $order = wc_get_order($order->get_id());
    $parts = $gw->split_order($order, 3, ['5512345678', '', '']);
    echo json_encode([
        'order' => $order->get_id(), 'result' => $r['result'],
        'charge' => $order->get_meta('_codi_charge_id'),
        'parts' => array_map(fn($p) => [$p['part'], $p['kind'], $p['amount']], $parts),
        'thankyou' => $order->get_checkout_order_received_url(),
    ]);
} else {
    $order = wc_get_order((int) $step);
    echo json_encode(['sync' => $gw->sync_order($order), 'order_status' => wc_get_order((int) $step)->get_status()]);
}
