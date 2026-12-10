<?php
$gw = WC()->payment_gateways()->payment_gateways()['codi'];
$o = wc_create_order(); $o->add_product(wc_get_product(14), 1);
$o->set_billing_email('comprador@example.com'); $o->set_billing_first_name('Ana');
$o->set_payment_method($gw); $o->calculate_totals(); $o->save();
$gw->process_payment($o->get_id());
echo "ORDER=", $o->get_id(), " CHARGE=", wc_get_order($o->get_id())->get_meta('_codi_charge_id'), "\n";
