#!/usr/bin/env bash
# Builds dist/codi-checkout.zip, installable from WordPress → Plugins → Add New → Upload.
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p dist
rm -f dist/codi-checkout.zip
(cd plugin && zip -qr ../dist/codi-checkout.zip codi-checkout -x '*/.*')
unzip -l dist/codi-checkout.zip | tail -1
