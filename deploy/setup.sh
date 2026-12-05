#!/usr/bin/env bash
# Árfigyelő telepítése / frissítése a meglévő Docker + Caddy szerverre (a Teremfoglalóval azonos módon).
# Futtatás root-ként a klónozott tárolóból:  bash deploy/setup.sh
set -euo pipefail
DOMAIN="arfigyelo.mpszotar.hu"
SRC="$(cd "$(dirname "$0")/.." && pwd)"
DEST="/opt/arfigyelo"
CADDYFILE="/opt/azbeszt-hirek/Caddyfile"
CADDY="azbeszt-caddy-1"

[ -f "$CADDYFILE" ] || { echo "Nem találom a Caddyfile-t: $CADDYFILE"; exit 1; }
mkdir -p "$DEST/www" "$DEST/data"
cp "$SRC/deploy/Dockerfile" "$SRC/deploy/docker-compose.yml" "$DEST/"
rm -rf "$DEST/www.new" && mkdir -p "$DEST/www.new"
tar -C "$SRC/www" -cf - . | tar -C "$DEST/www.new" -xf -
rm -rf "$DEST/www.old" && mv "$DEST/www" "$DEST/www.old" && mv "$DEST/www.new" "$DEST/www" && rm -rf "$DEST/www.old"
chown -R 33:33 "$DEST/data"
chmod 770 "$DEST/data"

cd "$DEST" && docker compose up -d --build --force-recreate

if ! grep -q "$DOMAIN" "$CADDYFILE"; then
  cp "$CADDYFILE" "$CADDYFILE.bak-$(date +%Y%m%d%H%M%S)"
  printf "\n%s {\n\tencode zstd gzip\n\treverse_proxy arfigyelo-web-1:80\n}\n" "$DOMAIN" >> "$CADDYFILE"
fi
docker exec "$CADDY" caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile

echo
echo "KÉSZ: https://$DOMAIN  – első megnyitáskor jelszót kell választani."
