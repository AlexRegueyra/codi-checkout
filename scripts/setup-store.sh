#!/usr/bin/env bash
# Creates a demo WooCommerce store. Defaults: http://localhost:8080 (admin / admin).
# Public demo: SITE_URL=https://… ADMIN_PASS=… DB_PASSWORD=… COMPOSE_FILE=deploy/demo/compose.yml
set -euo pipefail
cd "$(dirname "$0")/.."
SITE_URL="${SITE_URL:-http://localhost:8080}"
ADMIN_PASS="${ADMIN_PASS:-admin}"
DB_PASSWORD="${DB_PASSWORD:-wp}"
SERVICES="${SERVICES:-db wordpress mailpit}"

docker compose up -d $SERVICES
wp() { docker compose run --rm --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp "$@"; }

echo "Esperando a WordPress..."
until docker compose exec -T db mariadb-admin ping -uwp -p"$DB_PASSWORD" --silent >/dev/null 2>&1 && docker compose exec -T wordpress test -f wp-config.php; do sleep 3; done

wp core is-installed 2>/dev/null || wp core install \
  --url="$SITE_URL" --title="Tienda Demo CoDi" \
  --admin_user=admin --admin_password="$ADMIN_PASS" --admin_email=admin@example.com --skip-email

wp language core install es_MX --activate || true
wp plugin install woocommerce --activate
# The first WP-CLI run after installing WooCommerce can end without doing anything (seen with 11.3.2,
# exit code 0), so check the result instead of trusting the command.
for try in 1 2 3 4 5; do
  wp plugin activate codi-checkout || true
  wp plugin is-active codi-checkout && break
  [ "$try" -lt 5 ] || { echo "codi-checkout could not be activated" >&2; exit 1; }
  sleep 3
done
wp language plugin install woocommerce es_MX || true
wp language theme install --all es_MX || true

wp option update woocommerce_currency MXN
wp option update woocommerce_default_country "MX:DF"
wp option update woocommerce_onboarding_profile '{"skipped":true}' --format=json
wp option update woocommerce_coming_soon no

# Block checkout (WooCommerce default); the plugin ships a Blocks integration.
CHECKOUT_ID=$(wp option get woocommerce_checkout_page_id)
wp post update "$CHECKOUT_ID" --post_content='<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"></div><!-- /wp:woocommerce/checkout -->'
CART_ID=$(wp option get woocommerce_cart_page_id)
wp post update "$CART_ID" --post_content='<!-- wp:woocommerce/cart --><div class="wp-block-woocommerce-cart alignwide is-loading"></div><!-- /wp:woocommerce/cart -->'

# Demo catalog with images (idempotent).
docker compose run --rm -v "$PWD/scripts:/scripts" -v "$PWD/dev/product-images:/demo-images" \
  --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp eval-file /scripts/seed-products.php

# Demo polish: shop as homepage, store name, PDF for the digital product.
docker compose cp dev/guia-cobra-sin-comisiones.pdf wordpress:/tmp/guia.pdf
docker compose exec -T -u www-data wordpress sh -c 'mkdir -p wp-content/uploads/woocommerce_uploads && cp /tmp/guia.pdf wp-content/uploads/woocommerce_uploads/guia-cobra-sin-comisiones.pdf'
wp eval '
$ids = wc_get_products(["limit" => -1, "downloadable" => true, "return" => "ids"]);  // after seeding
foreach ($ids as $id) { $p = wc_get_product($id); if (!$p->get_downloads()) {
  $d = new WC_Product_Download(); $d->set_name("Guía PDF");
  $d->set_file(WP_CONTENT_DIR . "/uploads/woocommerce_uploads/guia-cobra-sin-comisiones.pdf");
  $p->set_downloads([$d]); $p->save(); } }
update_option("show_on_front", "page"); update_option("page_on_front", wc_get_page_id("shop"));
update_option("blogdescription", "Paga con CoDi desde tu banco, sin comisiones");
foreach (["shop" => "Tienda", "cart" => "Carrito", "checkout" => "Pagar", "myaccount" => "Mi cuenta"] as $k => $t)
  wp_update_post(["ID" => wc_get_page_id($k), "post_title" => $t]);
foreach ([["sample-page", "page"], ["hello-world", "post"]] as [$slug, $type])
  if ($p = get_page_by_path($slug, OBJECT, $type)) wp_delete_post($p->ID, true);'

echo "Correos de la tienda: ${MAIL_URL:-http://localhost:8025}"
echo "Listo: $SITE_URL  (admin: $SITE_URL/wp-admin)"
