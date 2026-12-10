<?php
$gw = WC()->payment_gateways()->payment_gateways()['codi'];
$order = wc_create_order(); $order->add_product(wc_get_product(13), 1);
$order->set_payment_method($gw); $order->calculate_totals(); $order->save();
$gw->process_payment($order->get_id());
$order = wc_get_order($order->get_id());
$first = $order->get_meta('_codi_charge_id');
try { $gw->renew_charge($order); echo "BUG: renewed a live QR\n"; } catch (Exception $e) { echo "vigente -> rechazado: ", $e->getMessage(), "\n"; }
$order->update_meta_data('_codi_expires_at', time() - 5); $order->save();
$gw->renew_charge($order);
$order = wc_get_order($order->get_id());
echo "renovado: ", ($order->get_meta('_codi_charge_id') !== $first ? "sí, nuevo cobro" : "NO"), "\n";
echo "ORDER=", $order->get_id(), " CHARGE=", $order->get_meta('_codi_charge_id'), "\n";
