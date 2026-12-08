#!/usr/bin/env bash
set -e

# Tor hidden service directory permission fix
mkdir -p /var/lib/tor/hidden_service
chown -R debian-tor:debian-tor /var/lib/tor/hidden_service
chmod 700 /var/lib/tor/hidden_service

# Tor background-e start kora
su -s /bin/bash debian-tor -c "tor -f /etc/tor/torrc" &

# .onion hostname toiri howar jonno ektu wait kora
for i in $(seq 1 30); do
  if [ -f /var/lib/tor/hidden_service/hostname ]; then
    echo "=========================================="
    echo "YOUR ONION ADDRESS:"
    cat /var/lib/tor/hidden_service/hostname
    echo "=========================================="
    break
  fi
  sleep 1
done

# PHP built-in server port 8080-e start kora
exec php -S 0.0.0.0:8080 -t /app
