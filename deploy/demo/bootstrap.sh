#!/usr/bin/env bash
# Runs once on the demo EC2 instance (Amazon Linux 2023), from user data.
# Needs: SITE_HOST, API_URL, AWS_REGION, REPO_URL. Writes credentials to SSM, never to logs.
set -euo pipefail
exec > /var/log/codi-demo-bootstrap.log 2>&1
# Progress without secrets, readable with `aws ec2 get-console-output`.
status() { echo "CODI-DEMO $*"; echo "CODI-DEMO $*" > /dev/console || true; }
trap 'status "FAILED at line $LINENO"' ERR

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
  DB_PASSWORD=$(rand); DB_ROOT_PASSWORD=$(rand)
  # A replacement server keeps the logins people already have.
  # Only a missing parameter means "first install"; any other error stops here instead of changing them.
  if ! SAVED=$(aws ssm get-parameter --region "$AWS_REGION" --name /codi-checkout/demo-credentials --with-decryption --query Parameter.Value --output text 2>/tmp/ssm-error); then
    grep -q ParameterNotFound /tmp/ssm-error || { status "FAILED reading saved logins"; exit 1; }
    SAVED='{}'
  fi
  saved() { python3 -c 'import json,sys; print(json.load(sys.stdin).get(sys.argv[1], ""))' "$1" <<<"$SAVED"; }
  ADMIN_PASS=$(saved admin); ADMIN_PASS=${ADMIN_PASS:-$(rand)}
  JURY_PASS=$(saved jurado); JURY_PASS=${JURY_PASS:-$(rand)}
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
  SERVICES="db wordpress mailpit" ./scripts/setup-store.sh

wp() { docker compose run --rm --entrypoint php cli -d memory_limit=1G /usr/local/bin/wp "$@"; }
STORE_KEY=$(aws ssm get-parameter --region "$AWS_REGION" --name /codi-checkout/store-key --with-decryption --query Parameter.Value --output text)
wp option update woocommerce_codi_settings "{\"enabled\":\"yes\",\"backend_url\":\"$API_URL\",\"store_key\":\"$STORE_KEY\",\"expiration_minutes\":\"15\",\"max_parts\":\"10\"}" --format=json
wp user update admin --user_pass="$ADMIN_PASS" --skip-email >/dev/null
wp user get jurado >/dev/null 2>&1 && wp user update jurado --user_pass="$JURY_PASS" --skip-email >/dev/null || wp user create jurado jurado@example.com --role=shop_manager --user_pass="$JURY_PASS" --display_name="Jurado Hackatón"
wp option update blogdescription "Demo pública · Paga con CoDi desde tu banco, sin comisiones"

aws ssm put-parameter --region "$AWS_REGION" --overwrite --type SecureString --name /codi-checkout/demo-credentials \
  --value "{\"url\":\"https://$SITE_HOST\",\"admin\":\"$ADMIN_PASS\",\"jurado\":\"$JURY_PASS\"}" >/dev/null

VERSION=$(wp eval 'echo CODI_CHECKOUT_VERSION, " key-in-settings=", empty(get_option("woocommerce_codi_settings")["store_key"]) ? "no" : "yes", " key-saved=", codi_checkout_store_key() !== "" ? "yes" : "no";' 2>/dev/null)
HTTP=$(docker compose exec -T wordpress curl -s -o /dev/null -w '%{http_code}' -H "Host: $SITE_HOST" -H 'X-Forwarded-Proto: https' http://localhost/)
status "READY plugin=$VERSION http=$HTTP"

# HTTPS starts once this server has the public IP in SITE_HOST: asking for the certificate earlier
# (a replacement server, before the IP is moved) would fail and make Caddy wait longer and longer.
public_ip() {
  local token
  token=$(curl -fsS -m 5 -X PUT -H 'X-aws-ec2-metadata-token-ttl-seconds: 60' http://169.254.169.254/latest/api/token) || return 0
  curl -fsS -m 5 -H "X-aws-ec2-metadata-token: $token" http://169.254.169.254/latest/meta-data/public-ipv4 || true
}
for _ in $(seq 1 1440); do
  case "$SITE_HOST" in *"-$(public_ip | tr . -).sslip.io") break ;; esac
  sleep 5
done
docker compose up -d caddy
SITE_HOST="$SITE_HOST" ./deploy/demo/install-watchdog.sh
status "LIVE https://$SITE_HOST"
