ARG PHP_VERSION=8.4
FROM public.ecr.aws/docker/library/php:${PHP_VERSION}-apache
RUN apt-get update \
    && apt-get install -y --no-install-recommends libzip-dev curl \
    && docker-php-ext-install pdo_mysql zip \
    && rm -rf /var/lib/apt/lists/* \
    && a2enmod ssl rewrite \
    && a2dissite 000-default
COPY installer-apache.conf /etc/apache2/sites-available/installer-fixture.conf
RUN a2ensite installer-fixture \
    && printf 'ServerName localhost\nListen 8443 https\n' > /etc/apache2/conf-enabled/installer-fixture.conf \
    && printf 'curl.cainfo=/fixture/cert.pem\n' > /usr/local/etc/php/conf.d/installer-fixture.ini
