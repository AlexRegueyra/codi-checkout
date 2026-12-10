#!/usr/bin/env bash
# Configura (o cambia) las llaves del backend en AWS SSM, sin tocar código ni redesplegar.
# Las llaves se escriben sin mostrarse en pantalla y nunca se guardan en archivos.
#   ./scripts/configurar.sh                 # menú
#   AWS_REGION=us-east-2 ./scripts/configurar.sh
set -euo pipefail
export AWS_REGION="${AWS_REGION:-us-east-2}"
P=/codi-checkout
command -v aws >/dev/null || PATH="$HOME/.local/bin:$PATH"

put() { aws ssm put-parameter --overwrite --type "$3" --name "$P/$1" --value "$2" >/dev/null && echo "  ✓ $P/$1"; }
ask_secret() { local v; read -rsp "  $1: " v; echo; v="${v//[[:space:]]/}"; [ -n "$v" ] || { echo "  (vacío, no se cambió)"; return 1; }; printf '%s' "$v"; }
current_provider() { aws ssm get-parameter --name "$P/provider" --query Parameter.Value --output text 2>/dev/null || echo pey; }
api_url() { aws cloudformation describe-stacks --stack-name CodiCheckout --query "Stacks[0].Outputs[?OutputKey=='ApiUrl'].OutputValue" --output text 2>/dev/null; }

echo "CoDi Checkout · configuración (región $AWS_REGION, proveedor actual: $(current_provider))"
echo "  1) Llave de API del proveedor"
echo "  2) Secreto de firma de webhooks del proveedor"
echo "  3) Generar una nueva llave de tienda (la usa el plugin de WordPress)"
echo "  4) Cambiar de proveedor"
echo "  5) Ver datos para pegar en WordPress y en el proveedor"
read -rp "Opción: " op
prov=$(current_provider)
case "$op" in
  1) v=$(ask_secret "Llave de API de $prov") && put "$prov-api-key" "$v" SecureString ;;
  2) v=$(ask_secret "Secreto de webhooks de $prov (whsec_...)") && put "$prov-webhook-secret" "$v" SecureString ;;
  3) put store-key "$(openssl rand -hex 24)" SecureString
     echo "  Pega la nueva llave en WooCommerce → Ajustes → Pagos → CoDi (opción 5 para verla)." ;;
  4) read -rp "  Proveedor (disponibles: pey): " np; [ -n "$np" ] && put provider "$np" String
     echo "  Configura también sus llaves (opciones 1 y 2) y registra su webhook (opción 5)." ;;
  5) url=$(api_url)
     echo "  URL del backend (WordPress): $url"
     echo "  Webhook para el proveedor:   $url/webhooks/$prov"
     read -rp "  ¿Mostrar la llave de tienda en pantalla? [s/N] " yn
     [[ "$yn" =~ ^[sS]$ ]] && aws ssm get-parameter --with-decryption --name "$P/store-key" --query Parameter.Value --output text ;;
  *) echo "Opción no válida"; exit 1 ;;
esac
echo "Los cambios aplican en máximo 5 minutos, sin redesplegar."
