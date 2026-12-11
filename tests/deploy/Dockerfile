# Reproduces the shape of the media-01 server for deployment tests:
# Debian 13, PHP 8.4 FPM, MariaDB 11.8, Nginx on 127.0.0.1:8088 behind Caddy.
FROM debian:trixie

RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
        ca-certificates curl procps util-linux nginx caddy mariadb-server mariadb-client \
        php8.4-cli php8.4-fpm php8.4-mysql php8.4-sqlite3 php8.4-mbstring php8.4-xml php8.4-curl \
    && rm -rf /var/lib/apt/lists/*
