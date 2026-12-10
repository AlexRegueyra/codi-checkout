#!/usr/bin/env bash
# Simula que alguien paga con CoDi (solo con el backend local).
#   ./scripts/simular-pago.sh <numero_de_pedido> [parte]
set -euo pipefail
cd "$(dirname "$0")/.."
ORDER=${1:?Uso: simular-pago.sh <pedido> [parte]}
CHARGE=$(docker compose run --rm --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp \
  eval "echo wc_get_order($ORDER)->get_meta('_codi_charge_id');" 2>/dev/null | tail -1)
URL="http://localhost:8787/simulate/pay/$CHARGE"
[ -n "${2:-}" ] && URL="$URL?part=$2"
curl -s -X POST "$URL"; echo
