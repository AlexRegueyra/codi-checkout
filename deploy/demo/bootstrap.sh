#!/usr/bin/env bash
# Runs once on the demo EC2 instance (Amazon Linux 2023), from user data.
# Needs: SITE_HOST, API_URL, AWS_REGION, REPO_URL. Writes credentials to SSM, never to logs.
set -euo pipefail
exec > /var/log/codi-demo-bootstrap.log 2>&1

# 2 GB swap: WordPress + MariaDB on a small instance
if [ ! -f /swapfile ]; then
  dd if=/dev/zero of=/swapfile bs=1M count=2048 && chmod 600 /swapfile && mkswap /swapfile && swapon /swapfile
  echo '/swapfile none swap sw 0 0' >> /etc/fstab
fi

dnf install -y docker git
systemctl enable --now docker
mkdir -p /usr/libexec/docker/cli-plugins
curl -fsSL "https://github.com/docker/compose/releases/download/v2.39.2/docker-compose-linux-x86_64" \
  -o /usr/libexec/docker/cli-plugins/docker-compose
chmod +x /usr/libexec/docker/cli-plugins/docker-compose

[ -d /opt/codi-checkout ] || git clone --depth 1 "$REPO_URL" /opt/codi-checkout
cd /opt/codi-checkout
git pull --ff-only || true

rand() { openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 20; }
# Idempotent: re-running keeps the same passwords (the DB volume depends on them).
if [ -f deploy/demo/.env ]; then
  set -a; . deploy/demo/.env; set +a
  for v in ADMIN_PASS JURY_PASS; do
    if [ -z "${!v:-}" ]; then printf -v "$v" '%s' "$(rand)"; echo "$v=${!v}" >> deploy/demo/.env; fi
  done
  grep -q '^API_URL=' deploy/demo/.env || echo "API_URL=$API_URL" >> deploy/demo/.env
else
  DB_PASSWORD=$(rand); DB_ROOT_PASSWORD=$(rand); ADMIN_PASS=$(rand); JURY_PASS=$(rand)
  cat > deploy/demo/.env <<ENV
DB_PASSWORD=$DB_PASSWORD
DB_ROOT_PASSWORD=$DB_ROOT_PASSWORD
SITE_HOST=$SITE_HOST
ADMIN_PASS=$ADMIN_PASS
JURY_PASS=$JURY_PASS
API_URL=$API_URL
ENV
  chmod 600 deploy/demo/.env
fi

export COMPOSE_FILE=deploy/demo/compose.yml DB_PASSWORD DB_ROOT_PASSWORD SITE_HOST
SITE_URL="https://$SITE_HOST" ADMIN_PASS="$ADMIN_PASS" MAIL_URL="https://$SITE_HOST/correos/" \
  SERVICES="db wordpress mailpit caddy" ./scripts/setup-store.sh

wp() { docker compose run --rm --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp "$@"; }
STORE_KEY=$(aws ssm get-parameter --region "$AWS_REGION" --name /codi-checkout/store-key --with-decryption --query Parameter.Value --output text)
wp option update woocommerce_codi_settings "{\"enabled\":\"yes\",\"backend_url\":\"$API_URL\",\"store_key\":\"$STORE_KEY\",\"expiration_minutes\":\"15\",\"max_parts\":\"10\"}" --format=json
wp user update admin --user_pass="$ADMIN_PASS" --skip-email >/dev/null
wp user get jurado >/dev/null 2>&1 && wp user update jurado --user_pass="$JURY_PASS" --skip-email >/dev/null || wp user create jurado jurado@example.com --role=shop_manager --user_pass="$JURY_PASS" --display_name="Jurado Hackatón"
wp option update blogdescription "Demo pública · Paga con CoDi desde tu banco, sin comisiones"

aws ssm put-parameter --region "$AWS_REGION" --overwrite --type SecureString --name /codi-checkout/demo-credentials \
  --value "{\"url\":\"https://$SITE_HOST\",\"admin\":\"$ADMIN_PASS\",\"jurado\":\"$JURY_PASS\"}" >/dev/null
SITE_HOST="$SITE_HOST" ./deploy/demo/install-watchdog.sh
echo "DEMO LISTA: https://$SITE_HOST"
