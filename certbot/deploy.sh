#!/bin/sh
set -eu

DEPLOY_DIR="/var/lib/certbot"

mkdir -p "$DEPLOY_DIR"
chmod 750 "$DEPLOY_DIR"

CERT_DIR="${RENEWED_LINEAGE:?Missing RENEWED_LINEAGE}"
DOMAIN="$(basename "$CERT_DIR")"

LOCK_FILE="$DEPLOY_DIR/${DOMAIN}.lock"

# Acquire exclusive per-domain lock
exec 9>"$LOCK_FILE"
flock -x 9

# Temporary staging files
TMP_PEM="$DEPLOY_DIR/${DOMAIN}.pem.tmp.$$"
TMP_KEY="$DEPLOY_DIR/${DOMAIN}.key.tmp.$$"
TMP_COMBINED="$DEPLOY_DIR/${DOMAIN}-combined.pem.tmp.$$"

cleanup() {
    rm -f "$TMP_PEM" "$TMP_KEY" "$TMP_COMBINED"
}

trap cleanup EXIT

# Stage certificate files
cp "$CERT_DIR/fullchain.pem" "$TMP_PEM"
cp "$CERT_DIR/privkey.pem" "$TMP_KEY"

# Generate combined certificate and private key
cat "$TMP_PEM" "$TMP_KEY" > "$TMP_COMBINED"

# Set permissions
chmod 644 "$TMP_PEM"
chmod 600 "$TMP_KEY" "$TMP_COMBINED"

# Publish completed files
mv -f "$TMP_PEM" "$DEPLOY_DIR/${DOMAIN}.pem"
mv -f "$TMP_KEY" "$DEPLOY_DIR/${DOMAIN}.key"
mv -f "$TMP_COMBINED" "$DEPLOY_DIR/${DOMAIN}-combined.pem"

echo "Deployed certificate: ${DOMAIN}"
