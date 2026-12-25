#!/usr/bin/env bash
# Watches DNS and enables Let's Encrypt HTTPS as soon as the records resolve.
set -uo pipefail

LOG=/var/log/lifeos-tls.log
SERVER_IP=2.31.52.216
exec >>"$LOG" 2>&1
echo "[$(date -Is)] TLS activation check"

LIFEOS_OK=0
PORTAL_OK=0

[ -f /etc/letsencrypt/live/lifeos.veyradev.uk/fullchain.pem ] && LIFEOS_OK=1
[ -f /etc/letsencrypt/live/veyradev.uk/fullchain.pem ] && PORTAL_OK=1

if [ "$LIFEOS_OK" -eq 1 ] && [ "$PORTAL_OK" -eq 1 ]; then
  echo "[$(date -Is)] Certificates already installed; disabling timer"
  systemctl disable --now lifeos-tls.timer || true
  exit 0
fi

resolves_to_server() {
  local host="$1"
  local ips
  ips=$(getent ahostsv4 "$host" | awk '{print $1}' | sort -u | tr '\n' ' ' | sed 's/ $//')
  [ "$ips" = "$SERVER_IP" ]
}

email_args=(--register-unsafely-without-email)
if [ -n "${CERTBOT_EMAIL:-}" ]; then
  email_args=(--email "$CERTBOT_EMAIL")
fi

if [ "$PORTAL_OK" -eq 0 ]; then
  if resolves_to_server veyradev.uk && resolves_to_server www.veyradev.uk; then
    if certbot --nginx --non-interactive --agree-tos "${email_args[@]}" --redirect \
        -d veyradev.uk -d www.veyradev.uk --keep-until-expiring; then
      PORTAL_OK=1
      echo "[$(date -Is)] Portal certificate installed"
    else
      echo "[$(date -Is)] Portal certificate failed"
    fi
  else
    echo "[$(date -Is)] Waiting for veyradev.uk and www.veyradev.uk DNS -> $SERVER_IP"
  fi
fi

if [ "$LIFEOS_OK" -eq 0 ]; then
  if resolves_to_server lifeos.veyradev.uk; then
    if certbot --nginx --non-interactive --agree-tos "${email_args[@]}" --redirect \
        -d lifeos.veyradev.uk --keep-until-expiring; then
      LIFEOS_OK=1
      echo "[$(date -Is)] LifeOS certificate installed"
    else
      echo "[$(date -Is)] LifeOS certificate failed"
    fi
  else
    echo "[$(date -Is)] Waiting for lifeos.veyradev.uk DNS -> $SERVER_IP"
  fi
fi

if [ "$LIFEOS_OK" -eq 1 ] && [ "$PORTAL_OK" -eq 1 ]; then
  nginx -t && systemctl reload nginx
  echo "[$(date -Is)] All certificates installed; disabling timer"
  systemctl disable --now lifeos-tls.timer || true
fi
