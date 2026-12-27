# DataDeer web application image.
#
# Build context must be the repository root:
#   docker build -f deploy/Dockerfile -t datadeer:latest .
#
# The legacy code hard-codes absolute paths (require "/var/www/php/...") and the
# web root at /var/www/html, so the image preserves that layout exactly.
FROM php:8.2-apache

# --- System libraries for the PHP extensions the app uses -------------------
RUN apt-get update && apt-get install -y --no-install-recommends \
        libpq-dev \
        libzip-dev \
        libicu-dev \
        libxml2-dev \
        libonig-dev \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        fortune-mod \
        fortunes \
        cowsay \
        imagemagick \
    && rm -rf /var/lib/apt/lists/*

# --- PHP extensions ---------------------------------------------------------
# pdo_pgsql + pgsql replace the old mysql/mysqli driver (Postgres backend).
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        pgsql \
        gd \
        intl \
        zip \
        soap \
        xml

# --- Apache configuration ---------------------------------------------------
RUN a2enmod rewrite headers \
    && sed -ri 's/ServerTokens OS/ServerTokens Prod/' /etc/apache2/conf-available/security.conf \
    && sed -ri 's/ServerSignature On/ServerSignature Off/' /etc/apache2/conf-available/security.conf \
    # Listen on an unprivileged port so the container can run as non-root
    # (required by Kubernetes "restricted" PodSecurity).
    && sed -ri 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf
COPY deploy/docker/datadeer.apache.conf /etc/apache2/sites-available/000-default.conf
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/zz-datadeer.ini

# --- Application code --------------------------------------------------------
# html/ is the Apache document root; php/ holds the shared includes referenced
# by absolute path as /var/www/php/*.
COPY html/ /var/www/html/
COPY php/  /var/www/php/

# Legal/security logs are written to /var/log/legal (see php/lib.php).
RUN mkdir -p /var/log/legal \
    && chown -R www-data:www-data /var/www /var/log/legal

USER www-data
EXPOSE 8080
