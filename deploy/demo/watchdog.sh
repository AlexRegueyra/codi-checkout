#!/usr/bin/env bash
# Demo store watchdog (systemd timer, every 2 minutes). If the store's home page fails 3 checks in a
# row, bring the containers back up and restart the web tier. Instance-level failures are handled
# by the CloudWatch alarms in backend/demo_stack.py.
set -u
cd /opt/codi-checkout
SITE_HOST=$(grep -m1 '^SITE_HOST=' deploy/demo/.env | cut -d= -f2-)
STATE=/var/lib/codi-watchdog.failures
export COMPOSE_FILE=deploy/demo/compose.yml

if curl -fsS -o /dev/null -m 20 --resolve "$SITE_HOST:443:127.0.0.1" "https://$SITE_HOST/"; then
  echo 0 > "$STATE"; exit 0
fi
n=$(( $(cat "$STATE" 2>/dev/null || echo 0) + 1 )); echo "$n" > "$STATE"
echo "store check failed ($n in a row)"
if [ "$n" -ge 3 ]; then
  echo "restarting the store"
  docker compose --env-file deploy/demo/.env up -d && docker compose --env-file deploy/demo/.env restart wordpress caddy
  echo 0 > "$STATE"
fi
