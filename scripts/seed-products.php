<?php
// Demo catalog: realistic prices; two items on "launch price" so the video can use real money.
$catalog = [
  ['Taza Hackatón México', 'taza', '149', '', false, 'Taza de cerámica de 350 ml. Edición Hackatón México 2026.'],
  ['Playera CoDi sin comisiones', 'playera', '299', '', false, 'Playera 100% algodón. Porque cobrar no debería costar.'],
  ['Stickers para devs', 'stickers', '49', '', false, 'Paquete de 10 stickers de vinil para tu laptop.'],
  ['Guía PDF: Cobra sin comisiones', 'guia', '99', '0.01', true, 'Producto digital: te llega por correo en cuanto se confirma tu pago con CoDi.'],
  ['Pizza para compartir', 'pizza', '320', '0.02', false, 'Pizza familiar. Ideal para probar "¿Pagan entre varios?": divide la cuenta y que cada quien pague su parte.'],
];
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/image.php';
foreach ($catalog as [$name, $slug, $regular, $sale, $digital, $desc]) {
    $found = wc_get_products(['limit' => 1, 'sku' => "demo-$slug", 'return' => 'ids']);
    $p = $found ? wc_get_product($found[0]) : new WC_Product_Simple();
    $p->set_name($name); $p->set_sku("demo-$slug"); $p->set_status('publish');
    $p->set_regular_price($regular); $p->set_sale_price($sale);
    $p->set_description($desc); $p->set_short_description($desc);
    $p->set_virtual($digital); $p->set_downloadable($digital);
    if (!$p->get_image_id()) {
        $tmp = wp_tempnam("$slug.png"); copy("/demo-images/$slug.png", $tmp);
        $id = media_handle_sideload(['name' => "$slug.png", 'tmp_name' => $tmp], 0, $name);
        if (!is_wp_error($id)) $p->set_image_id($id);
    }
    $p->save();
    echo $p->get_id(), "  ", $name, "  $", $p->get_price(), "\n";
}
