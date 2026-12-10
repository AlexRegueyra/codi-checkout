#!/usr/bin/env bash
# Installs the watchdog as a systemd timer (idempotent). Called by bootstrap.sh; can be re-run by hand.
set -eu
grep -q '^SITE_HOST=' /opt/codi-checkout/deploy/demo/.env || echo "SITE_HOST=$SITE_HOST" >> /opt/codi-checkout/deploy/demo/.env
cat > /etc/systemd/system/codi-watchdog.service <<'UNIT'
[Unit]
Description=Demo store watchdog
After=docker.service
[Service]
Type=oneshot
ExecStart=/opt/codi-checkout/deploy/demo/watchdog.sh
UNIT
cat > /etc/systemd/system/codi-watchdog.timer <<'UNIT'
[Unit]
Description=Check the demo store every 2 minutes
[Timer]
OnBootSec=5min
OnUnitActiveSec=2min
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now codi-watchdog.timer
