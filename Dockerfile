ARG PHP_VERSION=8.4
ARG IMAGE_REGISTRY=docker.io/library
FROM ${IMAGE_REGISTRY}/node:22-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY assets ./assets
RUN npm run build

FROM ${IMAGE_REGISTRY}/composer:2 AS composer_binary
FROM ${IMAGE_REGISTRY}/php:${PHP_VERSION}-apache
WORKDIR /var/www/fonitas
RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip libpq-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install pdo_mysql pdo_pgsql zip \
    && a2enmod rewrite headers \
    && printf 'ServerName localhost\n' > /etc/apache2/conf-available/fonitas-name.conf \
    && a2enconf fonitas-name
COPY --from=composer_binary /usr/bin/composer /usr/local/bin/composer
COPY . .
RUN composer install --no-dev --no-interaction --no-scripts --no-plugins --optimize-autoloader \
    && composer check-platform-reqs --no-dev
COPY --from=assets /app/public/assets/build ./public/assets/build
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/fonitas.ini
RUN mkdir -p var && chmod 0755 var && apache2ctl configtest
