FROM php:8.3-cli

# Tor install kora
RUN apt-get update \
    && apt-get install -y --no-install-recommends tor ca-certificates \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app

# Project files copy kora
COPY index.php /app/index.php
COPY torrc /etc/tor/torrc
COPY start.sh /start.sh

RUN chmod +x /start.sh

EXPOSE 8080

CMD ["/start.sh"]
