#!/bin/bash
# Mailserver für die Browser-Tests im CI (Ubuntu): Dovecot (IMAP, Port 143) und SMTP-Empfänger (Port 2525).
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
sudo apt-get update -qq
sudo DEBIAN_FRONTEND=noninteractive apt-get install -y -qq dovecot-imapd >/dev/null
id vmail >/dev/null 2>&1 || sudo useradd --system --home /var/vmail --shell /usr/sbin/nologin vmail
sudo mkdir -p /var/vmail && sudo chown vmail:vmail /var/vmail
sudo cp "$here/dovecot.conf" /etc/dovecot/dovecot.conf
echo "${E2E_MAIL_USER:-e2e@test.example}:{PLAIN}${E2E_MAIL_PASS:-e2e-pass}" | sudo tee /etc/dovecot/e2e-users >/dev/null
sudo systemctl restart dovecot || sudo dovecot
nohup python3 "$here/smtpsink.py" /tmp/smtp-out 2525 >/tmp/smtpsink.log 2>&1 &
for i in $(seq 1 20); do
  if (exec 3<>/dev/tcp/127.0.0.1/143) 2>/dev/null && (exec 3<>/dev/tcp/127.0.0.1/2525) 2>/dev/null; then echo "Mailserver bereit"; exit 0; fi
  sleep 1
done
echo "Mailserver startet nicht"; sudo cat /tmp/dovecot.log || true; exit 1
