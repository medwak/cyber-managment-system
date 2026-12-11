#!/bin/sh
# Usage: sudo sh make-cert.sh 10.0.10.2      (the server's LAN address)
# Makes a self-signed certificate for the dashboard and prints the thumbprint the PC agents need.
set -e
IP=${1:?give the server IP}
mkdir -p /etc/cybercafe
openssl req -x509 -newkey rsa:2048 -nodes -days 3650 -keyout /etc/cybercafe/server.key -out /etc/cybercafe/server.crt \
    -subj "/CN=$IP" -addext "subjectAltName=IP:$IP"
chmod 640 /etc/cybercafe/server.key
chgrp www-data /etc/cybercafe/server.key 2>/dev/null || true
echo "Thumbprint for install.ps1 -Thumbprint:"
openssl x509 -in /etc/cybercafe/server.crt -noout -fingerprint -sha1 | sed 's/.*=//; s/://g'
